<?php

namespace App\Support;

use App\Models\Agendamento;
use App\Models\Ciclo;
use App\Models\Lead;
use App\Models\LeadHistory;
use App\Models\LeadStatus;
use App\Models\Serie;
use App\Models\Turno;
use App\Models\Unidade;
use App\Models\Vendedor;
use App\Models\Visita;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * @phpstan-type SheetRow array{linha: int, data_contato: string|null, data_visita: string|null, vendedor_id: int|null, contato: string|null, aluno: string|null, status: string|null}
 */
class LegacyLeadImportService
{
    /** @var array<string, array<string, bool|string>> */
    private array $statusFlagsCache = [];

    /** Sheet column names shown when the database refuses a value (by table column). */
    private const COLUMN_LABELS = [
        'aluno' => '"Nome do Aluno"',
        'responsavel' => '"Nome Responsável"',
        'telefone' => '"Celular 1 Responsável (Mãe)"',
        'telefone_secundario' => '"Celular 2 Responsável (Pai)"',
        'email' => '"E-Mail Responsável"',
        'canal_contato' => '"Canal Contato"',
        'canal_mkt' => '"Canal MKT"',
        'desconto' => '"Desconto (%)"',
        'idade' => '"Idade"',
    ];

    public const SOURCE_MANUAL = 'Importação histórica';

    public const SOURCE_SHEET = 'Planilha Google';

    public const SHEET_REASON = 'Importação automática da planilha do colégio';

    /**
     * @var array<string, string>
     */
    private const HEADERS = [
        'STATUS' => 'status',
        'Data' => 'data',
        'Atendente' => 'seller',
        'Canal MKT' => 'canal_mkt',
        'Canal Contato' => 'canal_contato',
        'Nome Responsável' => 'responsavel',
        'Celular 1 Responsável (Mãe)' => 'telefone',
        'E-Mail Responsável' => 'email',
        'Nome do Aluno' => 'aluno',
        'Data Nascimento' => 'nascimento',
        'Idade' => 'idade',
        'Ciclo' => 'ciclo',
        'Turma' => 'serie',
        'Turno' => 'turno',
        'Data Agendamento' => 'appointment_date',
        'Hora Agendada' => 'appointment_time',
        'Data Visita' => 'visit_date',
        'Hora Visita' => 'visit_time',
        'Data Retorno' => 'return_date',
        'Desconto (%)' => 'desconto',
        'Celular 2 Responsável (Pai)' => 'telefone_secundario',
        'Data Matricula' => 'data_matricula',
        'Comentário' => 'comment',
    ];

    /**
     * @return array{
     *     created: int,
     *     updated: int,
     *     sellers_created: int,
     *     sellers_changed: int,
     *     appointments_created: int,
     *     appointments_updated: int,
     *     visits_created: int,
     *     visits_updated: int,
     *     imported_without_date: int,
     *     imported_without_contact: int,
     *     other_unit: int,
     *     failed_rows: list<string>,
     *     failed_details: list<array{linha: int, motivo: string, responsavel: string|null, aluno: string|null, telefone: string|null, status: string|null}>,
     *     raw_value_warnings: list<string>,
     *     unmatched_series: array<string, int>,
     *     sheet_enrollments: list<string|null>,
     *     sheet_rows: list<SheetRow>
     * }
     */
    public function import(UploadedFile $file, int $unitId, ?int $userId = null): array
    {
        $path = $file->getRealPath();

        if ($path === false) {
            throw ValidationException::withMessages([
                'arquivo' => 'Não foi possível ler o arquivo enviado.',
            ]);
        }

        return $this->importFile($path, $unitId, $userId);
    }

    /**
     * $fillOnly is the daily Google spreadsheet import (D-042): new leads are
     * created, but existing ones only get empty fields filled and comments
     * appended, so what was changed in the system is never overwritten.
     * $dryRun runs everything and rolls the transaction back.
     *
     * @return array{
     *     created: int,
     *     updated: int,
     *     sellers_created: int,
     *     sellers_changed: int,
     *     appointments_created: int,
     *     appointments_updated: int,
     *     visits_created: int,
     *     visits_updated: int,
     *     imported_without_date: int,
     *     imported_without_contact: int,
     *     other_unit: int,
     *     failed_rows: list<string>,
     *     failed_details: list<array{linha: int, motivo: string, responsavel: string|null, aluno: string|null, telefone: string|null, status: string|null}>,
     *     raw_value_warnings: list<string>,
     *     unmatched_series: array<string, int>,
     *     sheet_enrollments: list<string|null>,
     *     sheet_rows: list<SheetRow>
     * }
     */
    public function importFile(
        string $path,
        int $unitId,
        ?int $userId = null,
        bool $fillOnly = false,
        bool $dryRun = false,
    ): array {
        $source = $fillOnly ? self::SOURCE_SHEET : self::SOURCE_MANUAL;

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
        } catch (ReaderException $exception) {
            throw ValidationException::withMessages([
                'arquivo' => 'O arquivo não é uma planilha Excel válida.',
            ]);
        }

        [$worksheet, $headerIndexes] = $this->worksheetWithHeaders($spreadsheet);
        $catalogs = $this->catalogs();
        $rows = [];
        $failedRows = [];
        // Same failures with who the row is about, shown to the sales team (pendências da planilha).
        $failedDetails = [];
        $rawValueWarnings = [];
        $unmatchedSeries = [];

        for ($rowNumber = 2; $rowNumber <= $worksheet->getHighestDataRow(); $rowNumber++) {
            $cells = [];
            $hasData = false;

            foreach ($headerIndexes as $key => $columnIndex) {
                $cell = $worksheet->getCell([$columnIndex + 1, $rowNumber]);
                $value = $cell->getValue();
                $display = trim((string) $cell->getFormattedValue());
                $cells[$key] = ['value' => $value, 'display' => $display];
                $hasData = $hasData || ! $this->isBlank($value);
            }

            if (! $hasData) {
                continue;
            }

            $phone = $this->cellString($cells['telefone']);
            $secondaryPhone = $this->cellString($cells['telefone_secundario']);
            $email = $this->cellString($cells['email']);
            $phones = [];
            foreach ([
                $this->normalizePhone($phone),
                $this->normalizePhone($secondaryPhone),
            ] as $normalizedPhone) {
                if ($normalizedPhone !== null && ! in_array($normalizedPhone, $phones, true)) {
                    $phones[] = $normalizedPhone;
                }
            }

            try {
                $rowUnmatchedSeries = [];
                $rowWarnings = [];
                $rows[] = $this->parseRow(
                    $cells,
                    $rowNumber,
                    $phone,
                    $secondaryPhone,
                    $email,
                    $phones,
                    $catalogs,
                    $rowUnmatchedSeries,
                    $rowWarnings,
                );
                foreach ($rowUnmatchedSeries as $seriesName => $count) {
                    $unmatchedSeries[$seriesName] = ($unmatchedSeries[$seriesName] ?? 0) + $count;
                }
                foreach ($rowWarnings as $warning) {
                    $rawValueWarnings[] = "Linha {$rowNumber}: {$warning}";
                }
            } catch (InvalidArgumentException $exception) {
                $failedRows[] = "Linha {$rowNumber}: {$exception->getMessage()}";
                $failedDetails[] = $this->failureDetail($rowNumber, $exception->getMessage(), [
                    'responsavel' => $this->cellString($cells['responsavel']),
                    'aluno' => $this->cellString($cells['aluno']),
                    'telefone' => $phone,
                ], $this->cellString($cells['status']));
            }
        }

        $sheetEnrollments = $this->sheetEnrollments($rows, $unitId, $catalogs, $fillOnly);

        $run = function () use (
            $catalogs,
            $sheetEnrollments,
            $rows,
            $unitId,
            $userId,
            $failedRows,
            $failedDetails,
            $rawValueWarnings,
            $unmatchedSeries,
            $fillOnly,
            $source,
        ): array {
            $unit = Unidade::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();

            $enrolledStatus = $catalogs['statuses'][$this->normalizeLabel('Matriculado')] ?? null;
            $sellers = $this->sellerIndex($unitId);
            $leads = Lead::query()->where('unidade_id', $unitId)->get();
            $leadsById = $leads->keyBy('id');
            $phoneIndex = [];
            $emailIndex = [];
            $phoneContactIndex = [];
            $emailContactIndex = [];

            foreach ($leads as $lead) {
                $this->addLeadToIndexes(
                    $lead,
                    $phoneIndex,
                    $emailIndex,
                    $phoneContactIndex,
                    $emailContactIndex,
                );
            }

            $result = [
                'created' => 0,
                'updated' => 0,
                'sellers_created' => 0,
                'sellers_changed' => 0,
                'appointments_created' => 0,
                'appointments_updated' => 0,
                'visits_created' => 0,
                'visits_updated' => 0,
                'imported_without_date' => 0,
                'imported_without_contact' => 0,
                'other_unit' => 0,
                'failed_rows' => $failedRows,
                'failed_details' => $failedDetails,
                'raw_value_warnings' => $rawValueWarnings,
                'unmatched_series' => $unmatchedSeries,
                'sheet_enrollments' => $sheetEnrollments,
                'sheet_rows' => [],
            ];

            // Colégios que dividem a planilha só importam os próprios ciclos (D-052).
            $unitCycles = $fillOnly ? SheetCycles::of($unit) : [];
            $cycles = $unitCycles === [] ? null : new SheetCycles;
            $sibling = $cycles === null ? null : $this->siblingLeads($unit);

            // Appointments already matched to a row of this sheet are not moved by another.
            $claimedAppointments = [];

            foreach ($rows as $row) {
                if ($cycles !== null) {
                    $cycleId = $row['fields']['ciclo_id'] ?? $cycles->fromSeries($row['serie_name']);

                    if ($cycleId === null) {
                        // Ciclo e Turma só são exigidos com STATUS "Em Negociação"; nos demais
                        // a linha não entra, mas também não vira pendência.
                        if (! $this->isStatus($row, 'Em Negociação')) {
                            continue;
                        }

                        $motivo = 'sem Ciclo e sem Turma reconhecida; preencha na planilha para definir de qual colégio é a lead.';
                        $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                        $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);

                        continue;
                    }

                    if (! in_array($cycleId, $unitCycles, true)) {
                        $result['other_unit']++;

                        // Cópia antiga sem ciclo: com ele preenchido, a
                        // redistribuição consegue reconhecê-la (D-052). Sem o
                        // nome do aluno, o contato pode ser de um irmão.
                        $several = false;
                        $copy = $row['student_key'] === '' ? null : $this->findLead(
                            $row,
                            $leadsById,
                            $phoneIndex,
                            $emailIndex,
                            $phoneContactIndex,
                            $emailContactIndex,
                            $several,
                        );

                        if ($copy !== null && $copy->getAttribute('ciclo_id') === null) {
                            $copy->forceFill(['ciclo_id' => $cycleId])->save();
                        }

                        continue;
                    }
                }

                // A row without phone or e-mail can never be matched again, so
                // a daily run would create it once more every day (D-042).
                if ($fillOnly && $row['phones'] === [] && $row['email_key'] === '') {
                    $motivo = 'sem telefone e sem e-mail; não importada na rotina diária para evitar leads duplicadas.';
                    $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                    $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);

                    continue;
                }

                $ambiguous = false;
                $lead = $this->findLead(
                    $row,
                    $leadsById,
                    $phoneIndex,
                    $emailIndex,
                    $phoneContactIndex,
                    $emailContactIndex,
                    $ambiguous,
                );
                if ($ambiguous) {
                    $motivo = 'o contato corresponde a mais de uma lead; a linha precisa de revisão manual.';
                    $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                    $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);

                    continue;
                }

                if ($lead === null && $sibling !== null) {
                    $elsewhere = false;
                    $found = $this->findLead($row, $sibling['leads'], $sibling['phone'], $sibling['email'], $sibling['phoneContact'], $sibling['emailContact'], $elsewhere);

                    if ($found !== null || $elsewhere) {
                        $motivo = 'esta lead já está no outro colégio que usa a planilha; revise antes para não duplicar.';
                        $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                        $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);

                        continue;
                    }
                }

                // Each row is written in its own savepoint: a value the database
                // refuses (e.g. text longer than a column) only skips that row.
                $snapshot = [$result, $sellers, $phoneIndex, $emailIndex, $phoneContactIndex, $emailContactIndex];
                $leadsSnapshot = $leadsById->all();
                $isNew = true;
                DB::beginTransaction();

                try {

                    $isNew = $lead === null;
                    $historicalDate = $row['data']?->format('Y-m-d H:i:s');
                    $original = [];

                    if ($lead === null) {
                        $lead = new Lead;
                        $lead->unidade()->associate($unit);
                        $lead->origem = $source;
                        $lead->data = $historicalDate;
                        if ($historicalDate !== null) {
                            $lead->setCreatedAt($historicalDate);
                        }

                        $defaults = array_fill_keys([
                            'vendedor_id',
                            'responsavel',
                            'telefone',
                            'telefone_secundario',
                            'email',
                            'aluno',
                            'idade',
                            'nascimento',
                            'serie_id',
                            'ciclo_id',
                            'turno_id',
                            'canal_contato',
                            'canal_mkt',
                            'status_id',
                            'tipo_matricula',
                            'motivo_perda',
                            'retorno_data',
                            'observacoes',
                            'data_matricula',
                            'desconto',
                        ], null);
                        $lead->fill(array_replace($defaults, $row['fields']));
                    } else {
                        $original = $lead->getRawOriginal();
                        $this->removeLeadFromIndexes(
                            $lead,
                            $phoneIndex,
                            $emailIndex,
                            $phoneContactIndex,
                            $emailContactIndex,
                        );
                        if ($historicalDate !== null && (! $fillOnly || $lead->data === null)) {
                            $lead->data = $historicalDate;
                        }
                        $fields = $fillOnly
                            ? $this->onlyEmptyFields($lead, $row['fields'])
                            : $row['fields'];
                        // A data de matrícula da planilha vale a cada sincronização (D-058):
                        // corrigi-la na planilha corrige o sistema e o placar dos Desafios.
                        if ($fillOnly && isset($row['fields']['data_matricula'])) {
                            $fields['data_matricula'] = $row['fields']['data_matricula'];
                        }
                        // STATUS "Matriculado" da planilha promove a lead, sem rebaixar (D-059).
                        // Lead com matrícula no sistema fica como está.
                        if ($fillOnly
                            && $enrolledStatus !== null
                            && ($row['fields']['status_id'] ?? null) === $enrolledStatus
                            && $lead->status_id !== $enrolledStatus
                            && ! $lead->matriculas()->exists()) {
                            $fields['status_id'] = $enrolledStatus;
                        }
                        if (isset($fields['observacoes']) && $lead->observacoes !== null) {
                            $fields['observacoes'] = implode("\n", array_values(array_unique(array_filter([
                                ...explode("\n", $lead->observacoes),
                                ...explode("\n", $fields['observacoes']),
                            ]))));
                        }
                        $lead->fill($fields);
                    }

                    // O atendente da planilha manda (D-056), até a lead chegar à matrícula.
                    // Célula vazia não tira o vendedor atual.
                    $previousSeller = $lead->vendedor_id;
                    $sellerLocked = ! $isNew && $previousSeller !== null && $this->reachedEnrollment($lead);
                    if ($row['seller_name'] !== '' && ! $sellerLocked) {
                        $seller = $this->resolveSeller(
                            $row['seller_name'],
                            $unitId,
                            $sellers,
                            $result['sellers_created'],
                        );
                        $lead->vendedor_id = $seller->id;
                    }

                    $lead->save();

                    if (! $isNew && $previousSeller !== null && $lead->vendedor_id !== $previousSeller) {
                        $this->passSeller($lead, $previousSeller);
                        $result['sellers_changed']++;
                    }

                    if ($isNew) {
                        $result['created']++;
                    } elseif (! $fillOnly || $lead->wasChanged()) {
                        $result['updated']++;
                    }

                    $leadsById->put($lead->id, $lead);
                    $this->addLeadToIndexes(
                        $lead,
                        $phoneIndex,
                        $emailIndex,
                        $phoneContactIndex,
                        $emailContactIndex,
                    );

                    if (! $isNew && $lead->wasChanged()) {
                        $this->recordImportedLeadChanges(
                            $lead,
                            $original,
                            $userId,
                            $fillOnly ? self::SHEET_REASON : null,
                        );
                    }

                    $result['imported_without_date'] += $row['data'] === null ? 1 : 0;
                    $result['imported_without_contact'] += $row['phones'] === [] && $row['email_key'] === '' ? 1 : 0;

                    foreach ($this->syncSchedule($lead, $row, $unitId, $source, $claimedAppointments) as $counter) {
                        $result[$counter]++;
                    }
                    DB::commit();

                    // A linha entrou, mas falta o que a equipe precisa preencher na planilha.
                    foreach ($this->missingData($row) as $motivo) {
                        $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                        $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);
                    }
                } catch (QueryException $exception) {
                    DB::rollBack();
                    [$result, $sellers, $phoneIndex, $emailIndex, $phoneContactIndex, $emailContactIndex] = $snapshot;
                    $leadsById = new Collection($leadsSnapshot);

                    if (! $isNew && $lead->exists) {
                        $lead->refresh();
                    }

                    $motivo = $this->databaseFailure($exception);
                    $result['failed_rows'][] = "Linha {$row['row_number']}: {$motivo}";
                    $result['failed_details'][] = $this->failureDetail($row['row_number'], $motivo, $row['fields'], $row['status_name']);
                }
            }

            // Linhas com STATUS "Sem Interesse" não geram pendência, qualquer que seja o motivo.
            $ignored = [];
            $result['failed_details'] = array_values(array_filter(
                $result['failed_details'],
                function (array $detail) use (&$ignored): bool {
                    if ($this->normalizeLabel((string) ($detail['status'] ?? '')) !== $this->normalizeLabel('Sem Interesse')) {
                        return true;
                    }

                    $ignored[] = "Linha {$detail['linha']}: ";

                    return false;
                },
            ));
            $result['failed_rows'] = array_values(array_filter(
                $result['failed_rows'],
                fn (string $text): bool => ! collect($ignored)->contains(fn (string $prefix): bool => str_starts_with($text, $prefix)),
            ));

            // Retrato de todas as linhas lidas, inclusive as barradas (D-069).
            $result['sheet_rows'] = $this->sheetRows($rows, $unitId, $unitCycles);

            return $result;
        };

        DB::beginTransaction();

        try {
            $result = $run();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $result;
    }

    /**
     * Uma entrada por linha lida da planilha, com o que a contagem de visitas
     * pela "Data Visita" precisa (D-069). Linhas barradas na importação também
     * entram, porque estão na planilha. Colégios que dividem a planilha ficam
     * só com os próprios ciclos (D-052). A atendente é a da própria linha.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $unitCycles
     * @return list<SheetRow>
     */
    private function sheetRows(array $rows, int $unitId, array $unitCycles): array
    {
        $cycles = new SheetCycles;
        $sellers = $this->sellerIndex($unitId);
        $text = fn (?string $value, int $length): ?string => $value === null || trim($value) === '' ? null : mb_substr(trim($value), 0, $length);
        $snapshot = [];

        foreach ($rows as $row) {
            if ($unitCycles !== []) {
                $cycleId = $row['fields']['ciclo_id'] ?? $cycles->fromSeries($row['serie_name']);

                if (! in_array($cycleId, $unitCycles, true)) {
                    continue;
                }
            }

            $contact = $row['phones'][0] ?? ($row['email_key'] !== '' ? $row['email_key'] : null);
            $sellerKey = $this->normalizeIdentity((string) $row['seller_name']);

            $snapshot[] = [
                'linha' => (int) $row['row_number'],
                'data_contato' => $row['data']?->toDateString(),
                'data_visita' => $row['visit_date']?->toDateString(),
                'vendedor_id' => $sellerKey !== '' && isset($sellers[$sellerKey]) ? (int) $sellers[$sellerKey]->id : null,
                'contato' => $text($contact, 191),
                'aluno' => $text($row['student_name'], 255),
                'status' => $text($row['status_name'], 100),
            ];
        }

        return $snapshot;
    }

    /**
     * Matrículas como a planilha mostra: uma por aluno com STATUS "Matriculado",
     * inclusive as linhas que a importação barra. Serve para comparar com o
     * Sponte, então não depende do que já existe no sistema.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{statuses: array<string, int>}  $catalogs
     * @return list<string|null> a data de cada matrícula (sem "Data Matricula", a do contato)
     */
    private function sheetEnrollments(array $rows, int $unitId, array $catalogs, bool $fillOnly): array
    {
        $enrolled = $catalogs['statuses'][$this->normalizeLabel('Matriculado')] ?? null;

        if ($enrolled === null) {
            return [];
        }

        // Colégios que dividem a planilha contam só os próprios ciclos (D-052).
        $unitCycles = $fillOnly ? SheetCycles::of(Unidade::query()->findOrFail($unitId)) : [];
        $cycles = new SheetCycles;
        $students = [];

        foreach ($rows as $row) {
            // Rematrícula e "Aluno" não são matrícula nova (D-066).
            if (($row['fields']['status_id'] ?? null) !== $enrolled || isset($row['fields']['tipo_matricula'])) {
                continue;
            }

            if ($unitCycles !== []) {
                $cycleId = $row['fields']['ciclo_id'] ?? $cycles->fromSeries($row['serie_name']);

                if (! in_array($cycleId, $unitCycles, true)) {
                    continue;
                }
            }

            $contact = $row['phones'][0] ?? $row['email_key'];
            $key = $row['student_key'] === '' && $contact === ''
                ? 'linha'.$row['row_number']
                : $row['student_key'].'|'.$contact;
            $date = $row['fields']['data_matricula'] ?? $row['data'];
            $students[$key] ??= $date?->toDateString();
        }

        return array_values($students);
    }

    /**
     * Mirrors the sheet row in the lead's appointment and visit (D-054): the
     * sheet is the latest information, so the existing records are moved or
     * updated instead of creating others. A new appointment is only opened for
     * a date after a visit already made.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, true>  $claimed
     * @return list<'appointments_created'|'appointments_updated'|'visits_created'|'visits_updated'> counters to add
     */
    private function syncSchedule(Lead $lead, array $row, int $unitId, string $source, array &$claimed): array
    {
        $today = CarbonImmutable::now('America/Sao_Paulo')->toDateString();
        $appointmentDate = $row['appointment_date']?->toDateString();
        $visitDate = $row['visit_date']?->toDateString();
        // A visit dated ahead has not happened yet.
        $visited = $visitDate !== null && $visitDate <= $today;
        // A date ahead of the last visit is a return still to happen.
        $attended = $visited
            && ! ($appointmentDate !== null && $appointmentDate > $visitDate && $appointmentDate >= $today);
        [$appointment, $appointmentCounter] = $appointmentDate === null
            ? [null, null]
            : $this->syncAppointment($lead, $row, $unitId, $source, $attended, $claimed);
        $visitCounter = $visited
            ? $this->syncVisit($lead, $row, $unitId, $source, $attended ? $appointment : null)
            : null;

        return array_values(array_filter([$appointmentCounter, $visitCounter]));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, true>  $claimed
     * @return array{0: Agendamento, 1: 'appointments_created'|'appointments_updated'|null}
     */
    private function syncAppointment(Lead $lead, array $row, int $unitId, string $source, bool $attended, array &$claimed): array
    {
        $date = $row['appointment_date']->toDateString();
        $day = fn (mixed $value): string => CarbonImmutable::parse($value)->toDateString();
        $imported = [self::SOURCE_SHEET, self::SOURCE_MANUAL];
        $free = $lead->agendamentos()->get()
            ->reject(fn (Agendamento $item): bool => isset($claimed[$item->id]));
        $appointment = $free->first(fn (Agendamento $item): bool => $day($item->data) === $date);

        if ($appointment === null) {
            $done = fn (Agendamento $item): bool => $item->visita_id !== null || $item->status === 'Compareceu';
            // Imported before manual ones, open before attended.
            $appointment = $free->sortBy(fn (Agendamento $item): string => (in_array($item->fonte, $imported, true) ? '0' : '1')
                .($done($item) ? '1' : '0'))->first();

            if ($appointment !== null && $done($appointment) && ! $attended) {
                $visitedOn = Visita::query()->whereKey($appointment->visita_id)->value('data') ?? $appointment->data;

                if ($date > $day($visitedOn)) {
                    $appointment = null;
                }
            }
        }

        $isNew = $appointment === null;

        if ($isNew) {
            $appointment = new Agendamento([
                'unidade_id' => $unitId,
                'lead_id' => $lead->id,
                'vendedor_id' => $lead->vendedor_id,
                'data' => $date,
                'horario' => $row['appointment_time'] ?? '12:00:00',
                'responsavel' => $lead->responsavel ?: 'Responsável não informado',
                'telefone' => $this->fitPhone($lead->telefone),
                'aluno' => $lead->aluno,
                'observacoes' => $row['observations'],
                'status' => $attended ? 'Compareceu' : 'Agendado',
                'fonte' => $source,
            ]);
        } else {
            $moved = $day($appointment->data) !== $date;

            if ($moved) {
                $appointment->data = $date;
            }

            if ($row['appointment_time_informed']) {
                $appointment->horario = $row['appointment_time'];
            }

            if ($attended) {
                $appointment->status = 'Compareceu';
            } elseif ($moved && $appointment->visita_id === null) {
                $appointment->status = 'Agendado';
            }

            $appointment->observacoes ??= $row['observations'];
        }

        $changed = $appointment->isDirty();
        $appointment->save();
        $claimed[$appointment->id] = true;

        return [$appointment, match (true) {
            $isNew => 'appointments_created',
            $changed => 'appointments_updated',
            default => null,
        }];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return 'visits_created'|'visits_updated'|null
     */
    private function syncVisit(Lead $lead, array $row, int $unitId, string $source, ?Agendamento $appointment): ?string
    {
        $date = $row['visit_date']->toDateString();
        $visits = Visita::query()->where('lead_id', $lead->id)->withCount('matriculas')->get();
        $visit = $visits->first(fn (Visita $item): bool => CarbonImmutable::parse($item->data)->toDateString() === $date);
        $sameDay = $visit !== null;

        if ($visit === null) {
            // The date was corrected in the sheet: move the visit, unless it
            // already has an enrollment.
            $movable = $visits->where('matriculas_count', 0);
            $visit = ($appointment?->visita_id === null ? null : $movable->firstWhere('id', $appointment->visita_id))
                ?? $movable->first(fn (Visita $item): bool => in_array($item->fonte, [self::SOURCE_SHEET, self::SOURCE_MANUAL], true)
                    && ($item->agendamento_id === null || $item->agendamento_id === $appointment?->id));
        }

        $isNew = $visit === null;

        if ($isNew) {
            $status = $this->visitStatus($row['status_name']);
            $visit = new Visita;
            $visit->fill([
                'unidade_id' => $unitId,
                'lead_id' => $lead->id,
                'vendedor_id' => $lead->vendedor_id,
                'data' => $row['visit_date'],
                'horario' => $row['visit_time'],
                'responsavel' => $lead->responsavel ?: 'Responsável não informado',
                'telefone' => $this->fitPhone($lead->telefone),
                'telefone2' => $this->fitPhone($lead->telefone_secundario),
                'aluno' => $lead->aluno,
                'idade' => $lead->idade,
                'serie' => $row['serie_name'],
                'situacao' => $status,
                'fonte' => $source,
                'status' => $status,
                'observacoes' => $row['observations'],
                'retorno_data' => $row['return_date'],
            ]);
        } elseif (! $sameDay) {
            $visit->setAttribute('data', $row['visit_date']);
            $visit->setAttribute('horario', $row['visit_time'] ?? $visit->getAttribute('horario'));
        }

        $link = $appointment !== null && $appointment->visita_id === null && $visit->agendamento_id === null;

        if ($link) {
            $visit->agendamento_id = $appointment->id;
        }

        $changed = $visit->isDirty();
        // The count is only a query helper, not a column.
        $visit->offsetUnset('matriculas_count');
        $visit->save();

        if ($link) {
            $appointment->visita_id = $visit->id;
            $appointment->save();
        }

        return match (true) {
            $isNew => 'visits_created',
            $changed => 'visits_updated',
            default => null,
        };
    }

    /**
     * Leads das outras unidades que usam a mesma planilha, já indexadas.
     *
     * @return array{leads: Collection<int, Lead>, phone: array<string, list<int>>, email: array<string, list<int>>, phoneContact: array<string, list<int>>, emailContact: array<string, list<int>>}|null
     */
    private function siblingLeads(Unidade $unit): ?array
    {
        if ($unit->planilha_google_id === null) {
            return null;
        }

        $leads = Lead::query()
            ->whereIn('unidade_id', Unidade::query()
                ->where('planilha_google_id', $unit->planilha_google_id)
                ->whereKeyNot($unit->id)
                ->select('id'))
            ->get();
        $phone = [];
        $email = [];
        $phoneContact = [];
        $emailContact = [];

        foreach ($leads as $lead) {
            $this->addLeadToIndexes($lead, $phone, $email, $phoneContact, $emailContact);
        }

        return [
            'leads' => $leads->keyBy('id'),
            'phone' => $phone,
            'email' => $email,
            'phoneContact' => $phoneContact,
            'emailContact' => $emailContact,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isStatus(array $row, string $status): bool
    {
        return $this->normalizeLabel((string) ($row['status_name'] ?? '')) === $this->normalizeLabel($status);
    }

    /**
     * Pendências de preenchimento da linha: Nome do Aluno, Ciclo e Turma só são
     * obrigatórios com STATUS "Em Negociação"; "Agendado" exige Data Agendamento.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function missingData(array $row): array
    {
        $missing = [];

        if ($this->isStatus($row, 'Em Negociação')) {
            if (($row['student_name'] ?? '') === '') {
                $missing[] = 'status Em Negociação sem Nome do Aluno; preencha na planilha.';
            }

            if (! isset($row['fields']['ciclo_id'])) {
                $missing[] = 'status Em Negociação sem Ciclo; preencha na planilha.';
            }

            if (! isset($row['fields']['serie_id'])) {
                $missing[] = 'status Em Negociação sem Turma reconhecida; preencha na planilha.';
            }
        }

        if ($this->isStatus($row, 'Agendado') && $row['appointment_date'] === null) {
            $missing[] = 'status Agendado sem Data Agendamento; preencha na planilha.';
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{linha: int, motivo: string, responsavel: string|null, aluno: string|null, telefone: string|null, status: string|null}
     */
    private function failureDetail(int $rowNumber, string $motivo, array $fields, ?string $status): array
    {
        $text = function (string $key) use ($fields): ?string {
            $value = trim((string) (is_scalar($fields[$key] ?? null) ? $fields[$key] : ''));

            return $value !== '' ? mb_substr($value, 0, 120) : null;
        };

        return [
            'linha' => $rowNumber,
            'motivo' => rtrim(ucfirst($motivo), '.'),
            'responsavel' => $text('responsavel'),
            'aluno' => $text('aluno'),
            'telefone' => $text('telefone'),
            'status' => $status !== null && trim($status) !== '' ? mb_substr(trim($status), 0, 60) : null,
        ];
    }

    /**
     * Appointments and visits keep phones in 40-character columns; the lead
     * keeps the full value.
     */
    private function fitPhone(?string $phone): ?string
    {
        return $phone === null ? null : mb_substr($phone, 0, 40);
    }

    /**
     * Describes a refused row without the values, which may be personal data.
     */
    private function databaseFailure(QueryException $exception): string
    {
        // A log that cannot be written (e.g. laravel.log owned by root) must not
        // abort the whole import: the row is still skipped and listed.
        try {
            report($exception);
        } catch (Throwable) {
            // Ignored on purpose.
        }

        $column = preg_match("/for column '([a-z_]+)'/i", $exception->getMessage(), $match) === 1
            ? (self::COLUMN_LABELS[strtolower($match[1])] ?? null)
            : null;

        return match ((string) $exception->getCode()) {
            '22001' => $column !== null
                ? "o campo {$column} está maior do que o permitido (texto longo demais, talvez um comentário na coluna errada); a linha precisa de revisão."
                : 'um dos valores é maior do que o campo permite (ex.: texto ou telefone longo demais); a linha precisa de revisão.',
            '22007', '22008' => 'uma data ou horário foi recusado pelo banco; a linha precisa de revisão.',
            '22003' => 'um número está fora do intervalo aceito (ex.: idade ou desconto); a linha precisa de revisão.',
            default => 'o banco recusou um dos valores (SQLSTATE '.$exception->getCode().'); a linha precisa de revisão.',
        };
    }

    /**
     * Keeps only the fields the lead has empty, plus comments merged with the
     * existing ones (D-042).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function onlyEmptyFields(Lead $lead, array $fields): array
    {
        $kept = [];

        foreach ($fields as $field => $value) {
            if ($field === 'observacoes') {
                $kept[$field] = $value;

                continue;
            }

            $current = $lead->getAttribute($field);

            if ($current === null || $current === '') {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }

    /**
     * The manual importer reads the active sheet. An exported Google file may
     * open on another tab, so the first sheet with every column is used.
     *
     * @return array{0: Worksheet, 1: array<string, int>}
     */
    private function worksheetWithHeaders(Spreadsheet $spreadsheet): array
    {
        $active = $spreadsheet->getActiveSheet();

        try {
            return [$active, $this->headerIndexes($active, $this->columnIndexes($active->getHighestDataColumn()))];
        } catch (ValidationException $missingColumn) {
            foreach ($spreadsheet->getWorksheetIterator() as $worksheet) {
                if ($worksheet === $active) {
                    continue;
                }

                try {
                    return [$worksheet, $this->headerIndexes($worksheet, $this->columnIndexes($worksheet->getHighestDataColumn()))];
                } catch (ValidationException) {
                    continue;
                }
            }

            throw $missingColumn;
        }
    }

    /**
     * @return list<int>
     */
    private function columnIndexes(string $highestColumn): array
    {
        $lastColumn = Coordinate::columnIndexFromString($highestColumn);

        return range(0, $lastColumn - 1);
    }

    /**
     * @param  list<int>  $columns
     * @return array<string, int>
     */
    private function headerIndexes(Worksheet $worksheet, array $columns): array
    {
        $headers = [];

        foreach ($columns as $columnIndex) {
            $value = (string) $worksheet->getCell([$columnIndex + 1, 1])->getFormattedValue();

            if ($value !== '') {
                $headers[$this->normalizeLabel($value)] = $columnIndex;
            }
        }

        $indexes = [];

        foreach (self::HEADERS as $header => $key) {
            $normalized = $this->normalizeLabel($header);

            if (! array_key_exists($normalized, $headers)) {
                throw ValidationException::withMessages([
                    'arquivo' => "A planilha não contém a coluna obrigatória \"{$header}\".",
                ]);
            }

            $indexes[$key] = $headers[$normalized];
        }

        return $indexes;
    }

    /**
     * @return array{
     *     statuses: array<string, int>,
     *     cycles: array<string, int>,
     *     series: array<string, array{id: int, name: string}>,
     *     turns: array<string, int>
     * }
     */
    private function catalogs(): array
    {
        $statuses = [];
        $active = LeadStatus::query()->where('ativo', true)->get(['id', 'nome']);
        foreach ($active as $status) {
            $statuses[$this->normalizeLabel($status->nome)] = $status->id;
        }
        // D-066: a coluna STATUS da planilha segue com os nomes antigos, que
        // apontam para a situação nova (as marcações vêm de statusFlags).
        foreach (LeadStatuses::LEGACY as $old => [$new]) {
            $key = $this->normalizeLabel($old);
            $target = $statuses[$this->normalizeLabel($new)] ?? null;
            if (! isset($statuses[$key]) && $target !== null) {
                $statuses[$key] = $target;
            }
        }

        $cycles = [];
        foreach (Ciclo::query()->get(['id', 'nome']) as $cycle) {
            $cycles[$this->normalizeLabel($cycle->nome)] = $cycle->id;
        }

        $series = [];
        foreach (Serie::query()->get(['id', 'nome']) as $serie) {
            $series[$this->normalizeLabel($serie->nome)] = [
                'id' => $serie->id,
                'name' => $serie->nome,
            ];
        }

        $turns = [];
        foreach (Turno::query()->get(['id', 'nome']) as $turn) {
            $turns[$this->normalizeLabel($turn->nome)] = $turn->id;
        }

        return [
            'statuses' => $statuses,
            'cycles' => $cycles,
            'series' => $series,
            'turns' => $turns,
        ];
    }

    /**
     * @param  array<string, array{value: mixed, display: string}>  $cells
     * @param  array{
     *     statuses: array<string, int>,
     *     cycles: array<string, int>,
     *     series: array<string, array{id: int, name: string}>,
     *     turns: array<string, int>
     * }  $catalogs
     * @param  array<string, int>  $unmatchedSeries
     * @param  list<string>  $phones
     * @param  list<string>  $rowWarnings
     * @return array{
     *     row_number: int,
     *     data: CarbonImmutable|null,
     *     fields: array<string, mixed>,
     *     phones: list<string>,
     *     student_key: string,
     *     student_name: string,
     *     email_key: string,
     *     seller_name: string,
     *     appointment_date: CarbonImmutable|null,
     *     appointment_time: string|null,
     *     appointment_time_informed: bool,
     *     visit_date: CarbonImmutable|null,
     *     visit_time: string|null,
     *     return_date: CarbonImmutable|null,
     *     observations: string|null,
     *     status_name: string,
     *     serie_name: string|null
     * }
     */
    private function parseRow(
        array $cells,
        int $rowNumber,
        string $phone,
        string $secondaryPhone,
        string $email,
        array $phones,
        array $catalogs,
        array &$unmatchedSeries,
        array &$rowWarnings,
    ): array {
        $notes = [];
        $data = $this->parseDateCell($cells['data'], 'Data', $notes, $rowWarnings);
        $fields = $data === null ? [] : ['data' => $data];
        $sellerName = $this->cellString($cells['seller']);
        $aluno = $this->cellString($cells['aluno']);
        $statusName = $this->cellString($cells['status']);
        $statusKey = $this->normalizeLabel($statusName);

        if ($statusName !== '') {
            if (! isset($catalogs['statuses'][$statusKey])) {
                $this->preserveUnmappedValue('Status', $cells['status'], $notes, $rowWarnings);
            } else {
                $fields['status_id'] = $catalogs['statuses'][$statusKey];
                $fields += $this->statusFlags($statusKey);
            }
        }

        $cycleName = $this->cellString($cells['ciclo']);

        if ($cycleName !== '') {
            $cycleKey = $this->normalizeLabel($cycleName);

            if ($cycleKey === $this->normalizeLabel('Educação Infanti')) {
                $cycleKey = $this->normalizeLabel('Educação Infantil');
            }

            if (! isset($catalogs['cycles'][$cycleKey])) {
                $this->preserveUnmappedValue('Ciclo', $cells['ciclo'], $notes, $rowWarnings);
            } else {
                $fields['ciclo_id'] = $catalogs['cycles'][$cycleKey];
            }
        }

        $serieName = $this->cellString($cells['serie']);
        $serieKey = $this->normalizeLabel($serieName);
        $serie = $serieName === ''
            ? null
            : ($catalogs['series'][$serieKey] ?? $this->matchSerieVariant($serieName, $catalogs['series']));

        if ($serieName !== '' && $serie === null) {
            $unmatchedSeries[$serieName] = ($unmatchedSeries[$serieName] ?? 0) + 1;
        } elseif ($serie !== null) {
            $fields['serie_id'] = $serie['id'];
        }

        $turnName = $this->cellString($cells['turno']);

        if ($turnName !== '') {
            $turnKey = $this->normalizeLabel($turnName);

            if (! isset($catalogs['turns'][$turnKey])) {
                $this->preserveUnmappedValue('Turno', $cells['turno'], $notes, $rowWarnings);
            } else {
                $fields['turno_id'] = $catalogs['turns'][$turnKey];
            }
        }

        $this->copyText($fields, $cells, 'responsavel');
        $this->copyText($fields, $cells, 'canal_mkt');
        $this->copyText($fields, $cells, 'canal_contato');
        $this->copyText($fields, $cells, 'email');
        $this->copyText($fields, $cells, 'aluno');

        if ($phone !== '') {
            $fields['telefone'] = $phone;
        }

        if ($secondaryPhone !== '') {
            $fields['telefone_secundario'] = $secondaryPhone;
        }

        $birth = $this->parseDateCell($cells['nascimento'], 'Data Nascimento', $notes, $rowWarnings);
        if ($birth !== null) {
            $fields['nascimento'] = $birth->toDateString();
        }

        $age = $this->cellString($cells['idade']);
        if ($age !== '' && preg_match('/^\s*(\d{1,3})(?:\.0+)?(?:\s+anos)?\s*$/iu', $age, $matches)) {
            $ageValue = (int) $matches[1];
            if ($ageValue > 120) {
                $this->preserveUnmappedValue('Idade', $cells['idade'], $notes, $rowWarnings);
            } else {
                $fields['idade'] = $ageValue;
            }
        } elseif ($age !== '') {
            $this->preserveUnmappedValue('Idade', $cells['idade'], $notes, $rowWarnings);
        }

        $returnDate = $this->parseDateCell($cells['return_date'], 'Data Retorno', $notes, $rowWarnings);
        if ($returnDate !== null) {
            $fields['retorno_data'] = $returnDate;
        }

        $discount = $this->cellString($cells['desconto']);
        if ($discount !== '') {
            try {
                $fields['desconto'] = $this->parseDiscount($discount);
            } catch (InvalidArgumentException) {
                $this->preserveUnmappedValue('Desconto', $cells['desconto'], $notes, $rowWarnings);
            }
        }

        $matriculationDate = $this->parseDateCell($cells['data_matricula'], 'Data Matricula', $notes, $rowWarnings);
        if ($matriculationDate !== null) {
            $fields['data_matricula'] = $matriculationDate;
        }

        $comment = $this->cellString($cells['comment']);
        $appointmentDate = $this->parseDateCell($cells['appointment_date'], 'Data Agendamento', $notes, $rowWarnings);
        $appointmentTime = $this->parseTimeCell($cells['appointment_time'], 'Hora Agendada', $notes, $rowWarnings);
        $visitDate = $this->parseDateCell($cells['visit_date'], 'Data Visita', $notes, $rowWarnings);
        $visitTime = $this->parseTimeCell($cells['visit_time'], 'Hora Visita', $notes, $rowWarnings);
        $observations = implode("\n", array_values(array_unique(array_filter([$comment, ...$notes]))));
        if ($observations !== '') {
            $fields['observacoes'] = $observations;
        }

        return [
            'row_number' => $rowNumber,
            'data' => $data,
            'fields' => $fields,
            'phones' => $phones,
            'student_key' => $this->normalizeIdentity($aluno),
            'student_name' => $aluno,
            'email_key' => mb_strtolower(trim($email)),
            'seller_name' => $sellerName,
            'appointment_date' => $appointmentDate,
            'appointment_time' => $appointmentDate === null ? null : ($appointmentTime ?? '12:00:00'),
            'appointment_time_informed' => $appointmentTime !== null,
            'visit_date' => $visitDate,
            'visit_time' => $visitTime,
            'return_date' => $returnDate,
            'observations' => $observations !== '' ? $observations : null,
            'status_name' => $statusName,
            'serie_name' => $serieName !== '' ? $serieName : null,
        ];
    }

    /**
     * Second try for the Turma column, for the ways schools write grades:
     * "6 ºano", "2 º ano", "4º", "5° A" → "N ano"; "1º EM", "3°EM" → "N Série".
     * Ambiguous values ("Pré", "3 anos", two grades in one cell) stay unmatched.
     *
     * @param  array<string, array{id: int, name: string}>  $series
     * @return array{id: int, name: string}|null
     */
    private function matchSerieVariant(string $name, array $series): ?array
    {
        $text = mb_strtolower(Str::ascii(trim($name)));
        // "º" becomes "o" and "°" disappears in ASCII: drop the ordinal marker.
        $text = (string) preg_replace('/(\d)\s*o(?=\s|$|ano|serie|em)/u', '$1 ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (preg_match('/^(\d)\s*(?:em|ensino medio)$/u', $text, $matches)) {
            $text = "{$matches[1]} serie";
        } elseif (preg_match('/^(\d)(?:\s*ano|\s+[a-z])?$/u', $text, $matches)) {
            $text = "{$matches[1]} ano";
        } else {
            return null;
        }

        return $series[$this->normalizeLabel($text)] ?? null;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, array{value: mixed, display: string}>  $cells
     */
    private function copyText(array &$fields, array $cells, string $key): void
    {
        $value = $this->cellString($cells[$key]);

        if ($value !== '') {
            $fields[$key] = $value;
        }
    }

    /**
     * @param  array{value: mixed, display: string}  $cell
     * @param  list<string>  $notes
     * @param  list<string>  $warnings
     */
    private function parseDateCell(array $cell, string $label, array &$notes, array &$warnings): ?CarbonImmutable
    {
        if ($this->isBlank($cell['value'])) {
            return null;
        }

        try {
            return $this->parseDate($cell['value'], $label);
        } catch (InvalidArgumentException|SpreadsheetException) {
            $this->preserveUnmappedValue($label, $cell, $notes, $warnings);

            return null;
        }
    }

    /**
     * @param  array{value: mixed, display: string}  $cell
     * @param  list<string>  $notes
     * @param  list<string>  $warnings
     */
    private function parseTimeCell(array $cell, string $label, array &$notes, array &$warnings): ?string
    {
        if ($this->isBlank($cell['value'])) {
            return null;
        }

        try {
            return $this->optionalTime($cell['value'], $label);
        } catch (InvalidArgumentException|SpreadsheetException) {
            $this->preserveUnmappedValue($label, $cell, $notes, $warnings);

            return null;
        }
    }

    /**
     * @param  array{value: mixed, display: string}  $cell
     * @param  list<string>  $notes
     * @param  list<string>  $warnings
     */
    private function preserveUnmappedValue(
        string $label,
        array $cell,
        array &$notes,
        array &$warnings,
    ): void {
        $value = $this->cellString($cell);
        if ($value === '') {
            return;
        }

        $notes[] = "{$label} (valor original): {$value}";
        $warnings[] = "{$label}: \"{$value}\" inválida ou sem correspondência; valor original salvo nas observações.";
    }

    /**
     * @param  array{
     *     row_number: int,
     *     phones: list<string>,
     *     student_key: string,
     *     student_name: string,
     *     email_key: string
     * }  $row
     * @param  Collection<int, Lead>  $leadsById
     * @param  array<string, list<int>>  $phoneIndex
     * @param  array<string, list<int>>  $emailIndex
     * @param  array<string, list<int>>  $phoneContactIndex
     * @param  array<string, list<int>>  $emailContactIndex
     */
    private function findLead(
        array $row,
        Collection $leadsById,
        array $phoneIndex,
        array $emailIndex,
        array $phoneContactIndex,
        array $emailContactIndex,
        bool &$ambiguous,
    ): ?Lead {
        $studentKey = $row['student_key'];
        $matches = [];

        if ($studentKey !== '') {
            foreach ($row['phones'] as $phone) {
                foreach ($phoneIndex[$phone.'|'.$studentKey] ?? [] as $leadId) {
                    $matches[$leadId] = true;
                }
            }

            if ($row['email_key'] !== '') {
                foreach ($emailIndex[$row['email_key'].'|'.$studentKey] ?? [] as $leadId) {
                    $matches[$leadId] = true;
                }
            }
        } else {
            foreach ($row['phones'] as $phone) {
                foreach ($phoneContactIndex[$phone] ?? [] as $leadId) {
                    $matches[$leadId] = true;
                }
            }

            if ($row['email_key'] !== '') {
                foreach ($emailContactIndex[$row['email_key']] ?? [] as $leadId) {
                    $matches[$leadId] = true;
                }
            }
        }

        // Name filled in or completed in the sheet after the first import: it is
        // the same student, not another lead (with another appointment).
        if ($matches === [] && $studentKey !== '') {
            $contacts = [];

            foreach ($row['phones'] as $phone) {
                $contacts += array_flip($phoneContactIndex[$phone] ?? []);
            }

            if ($row['email_key'] !== '') {
                $contacts += array_flip($emailContactIndex[$row['email_key']] ?? []);
            }

            foreach (array_keys($contacts) as $leadId) {
                if ($this->sameStudent((string) $leadsById->get($leadId)?->aluno, $row['student_name'])) {
                    $matches[$leadId] = true;
                }
            }
        }

        if (count($matches) > 1) {
            $ambiguous = true;

            return null;
        }

        if ($matches === []) {
            return null;
        }

        return $leadsById->get((int) array_key_first($matches));
    }

    /**
     * One name is empty on the lead or holds every word of the other. Siblings
     * who only share the first name are not the same student.
     */
    private function sameStudent(string $current, string $incoming): bool
    {
        $words = fn (string $name): array => array_values(array_diff(
            preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ['de', 'da', 'do', 'das', 'dos', 'e'],
        ));
        [$known, $new] = [$words($current), $words($incoming)];

        if ($known === []) {
            return true;
        }

        return array_diff($known, $new) === [] || array_diff($new, $known) === [];
    }

    /**
     * @param  array<string, list<int>>  $phoneIndex
     * @param  array<string, list<int>>  $emailIndex
     * @param  array<string, list<int>>  $phoneContactIndex
     * @param  array<string, list<int>>  $emailContactIndex
     */
    private function addLeadToIndexes(
        Lead $lead,
        array &$phoneIndex,
        array &$emailIndex,
        array &$phoneContactIndex,
        array &$emailContactIndex,
    ): void {
        $studentKey = $this->normalizeIdentity((string) $lead->aluno);

        foreach ([
            $this->normalizePhone((string) $lead->telefone),
            $this->normalizePhone((string) $lead->telefone_secundario),
        ] as $phone) {
            if ($phone !== null) {
                $this->addToIndex($phoneContactIndex, $phone, $lead->id);
                if ($studentKey !== '') {
                    $this->addToIndex($phoneIndex, $phone.'|'.$studentKey, $lead->id);
                }
            }
        }

        $email = mb_strtolower(trim((string) $lead->email));
        if ($email !== '') {
            $this->addToIndex($emailContactIndex, $email, $lead->id);
            if ($studentKey !== '') {
                $this->addToIndex($emailIndex, $email.'|'.$studentKey, $lead->id);
            }
        }
    }

    /**
     * @param  array<string, list<int>>  $phoneIndex
     * @param  array<string, list<int>>  $emailIndex
     * @param  array<string, list<int>>  $phoneContactIndex
     * @param  array<string, list<int>>  $emailContactIndex
     */
    private function removeLeadFromIndexes(
        Lead $lead,
        array &$phoneIndex,
        array &$emailIndex,
        array &$phoneContactIndex,
        array &$emailContactIndex,
    ): void {
        $this->removeFromIndex($phoneIndex, $lead->id);
        $this->removeFromIndex($emailIndex, $lead->id);
        $this->removeFromIndex($phoneContactIndex, $lead->id);
        $this->removeFromIndex($emailContactIndex, $lead->id);
    }

    /**
     * @param  array<string, list<int>>  $index
     */
    private function addToIndex(array &$index, string $key, int $leadId): void
    {
        if (! in_array($leadId, $index[$key] ?? [], true)) {
            $index[$key][] = $leadId;
        }
    }

    /**
     * @param  array<string, list<int>>  $index
     */
    private function removeFromIndex(array &$index, int $leadId): void
    {
        foreach ($index as $key => $ids) {
            $index[$key] = array_values(array_filter(
                $ids,
                fn (int $id): bool => $id !== $leadId,
            ));

            if ($index[$key] === []) {
                unset($index[$key]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $original
     */
    private function recordImportedLeadChanges(Lead $lead, array $original, ?int $userId, ?string $reason = null): void
    {
        $labels = [
            'vendedor_id' => 'Vendedor',
            'data' => 'Data do contato',
            'responsavel' => 'Responsável',
            'telefone' => 'Telefone',
            'telefone_secundario' => 'Telefone secundário',
            'email' => 'E-mail',
            'aluno' => 'Aluno',
            'idade' => 'Idade',
            'nascimento' => 'Data de nascimento',
            'serie_id' => 'Série',
            'ciclo_id' => 'Ciclo',
            'turno_id' => 'Turno',
            'canal_mkt' => 'Canal de marketing',
            'canal_contato' => 'Canal de contato',
            'status_id' => 'Situação',
            'negociando' => 'Negociando',
            'nao_responde' => 'Não Responde',
            'tipo_matricula' => 'Tipo de matrícula',
            'motivo_perda' => 'Motivo da perda',
            'retorno_data' => 'Data de retorno',
            'observacoes' => 'Observações',
            'data_matricula' => 'Data de matrícula',
            'desconto' => 'Desconto',
        ];
        $changes = [];
        $updated = $lead->getChanges();

        foreach ($labels as $field => $label) {
            if (! array_key_exists($field, $updated)) {
                continue;
            }

            $changes[] = [
                'field' => $label,
                'old' => $this->historyValue($field, $original[$field] ?? null),
                'new' => $this->historyValue($field, $updated[$field]),
            ];
        }

        if ($changes !== [] && $reason !== null) {
            $changes[] = ['field' => 'Origem da alteração', 'old' => null, 'new' => $reason];
        }

        if ($changes !== []) {
            LeadHistory::query()->create([
                'lead_id' => $lead->id,
                'user_id' => $userId,
                'changes' => $changes,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Marcações da lead que acompanham um STATUS antigo da planilha (D-066),
     * só quando a situação antiga não existe mais como situação ativa.
     *
     * @return array<string, bool|string>
     */
    private function statusFlags(string $statusKey): array
    {
        if (! array_key_exists($statusKey, $this->statusFlagsCache)) {
            $this->statusFlagsCache[$statusKey] = [];

            foreach (LeadStatuses::LEGACY as $old => [, $flags]) {
                if ($this->normalizeLabel($old) === $statusKey
                    && ! LeadStatus::query()->where('nome', $old)->where('ativo', true)->exists()) {
                    $this->statusFlagsCache[$statusKey] = $flags;
                }
            }
        }

        return $this->statusFlagsCache[$statusKey];
    }

    private function historyValue(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || in_array($field, ['negociando', 'nao_responde'], true)) {
            return (bool) $value ? 'Sim' : 'Não';
        }

        if ($field === 'tipo_matricula') {
            return $value === LeadStatuses::TIPO_ALUNO ? 'Já é aluno' : 'Rematrícula';
        }

        if (! is_int($value) && ! is_string($value)) {
            return (string) $value;
        }

        return match ($field) {
            'vendedor_id' => Vendedor::query()->find($value)->nome,
            'serie_id' => Serie::query()->find($value)->nome,
            'ciclo_id' => Ciclo::query()->find($value)->nome,
            'turno_id' => Turno::query()->find($value)->nome,
            'status_id' => LeadStatus::query()->find($value)->nome,
            default => (string) $value,
        };
    }

    /**
     * @return array<string, Vendedor>
     */
    private function sellerIndex(int $unitId): array
    {
        $sellers = [];

        foreach (Vendedor::query()
            ->where('unidade_id', $unitId)
            ->orderByDesc('ativo')
            ->orderBy('id')
            ->get() as $seller) {
            $key = $this->normalizeIdentity($seller->nome);

            if ($key !== '' && ! isset($sellers[$key])) {
                $sellers[$key] = $seller;
            }
        }

        return $sellers;
    }

    /** A lead já chegou à matrícula: matriculada no sistema, em visita ou marcada como Matriculado. */
    private function reachedEnrollment(Lead $lead): bool
    {
        return $lead->status?->nome === 'Matriculado'
            || $lead->matriculas()->exists()
            || $lead->visitas()->where(fn ($visits) => $visits
                ->whereIn('status', ManagerPanelService::ENROLLED_VISIT_STATUSES)
                ->orWhereHas('matriculas'))->exists();
    }

    /**
     * Agendamentos e visitas da lead que seguiam com o vendedor anterior (ou sem
     * vendedor) acompanham a troca; visita já matriculada fica com quem vendeu.
     */
    private function passSeller(Lead $lead, int $from): void
    {
        $previous = fn ($query) => $query->where(fn ($inner) => $inner->whereNull('vendedor_id')->orWhere('vendedor_id', $from));

        Agendamento::query()->where('lead_id', $lead->id)->where($previous)->update(['vendedor_id' => $lead->vendedor_id]);
        Visita::query()
            ->where('lead_id', $lead->id)
            ->where($previous)
            ->whereNotIn('status', ManagerPanelService::ENROLLED_VISIT_STATUSES)
            ->whereDoesntHave('matriculas')
            ->update(['vendedor_id' => $lead->vendedor_id]);
    }

    /**
     * @param  array<string, Vendedor>  $sellers
     */
    private function resolveSeller(
        string $name,
        int $unitId,
        array &$sellers,
        int &$createdCount,
    ): Vendedor {
        $key = $this->normalizeIdentity($name);

        if (isset($sellers[$key])) {
            return $sellers[$key];
        }

        $seller = Vendedor::query()->create([
            'unidade_id' => $unitId,
            'nome' => $name,
            'ativo' => true,
        ]);
        $sellers[$key] = $seller;
        $createdCount++;

        return $seller;
    }

    private function visitStatus(string $leadStatus): string
    {
        return match ($this->normalizeLabel($leadStatus)) {
            $this->normalizeLabel('Atendendo') => 'Em Atendimento',
            $this->normalizeLabel('Sem Interesse') => 'Sem Interesse',
            default => 'Aguardando',
        };
    }

    private function parseDate(mixed $value, string $label): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return $this->validateDatabaseDate(CarbonImmutable::instance($value), $label);
        }

        if (is_numeric($value)) {
            if ((float) $value <= 0) {
                throw new InvalidArgumentException("{$label} não contém uma data válida.");
            }

            return $this->validateDatabaseDate(
                CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value)),
                $label,
            );
        }

        $text = trim((string) $value);

        if ($text === '') {
            throw new InvalidArgumentException("{$label} está vazia.");
        }

        // Day first, as the schools write it: "05/12/26" is 5 December, and a
        // date without the year is refused instead of read as month/day.
        if (preg_match('/^(\d{1,2})\/(\d{1,2})(?:\/(\d{2}))?$/', $text, $short)) {
            if (! isset($short[3])) {
                throw new InvalidArgumentException("{$label} \"{$text}\" está sem o ano.");
            }

            $text = "{$short[1]}/{$short[2]}/20{$short[3]}";
        }

        $date = \DateTimeImmutable::createFromFormat('!d/m/Y', $text);
        $dateErrors = \DateTimeImmutable::getLastErrors();

        if (
            $date !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        ) {
            return $this->validateDatabaseDate(CarbonImmutable::instance($date), $label);
        }

        try {
            $date = CarbonImmutable::parse($text);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException("{$label} \"{$text}\" não contém uma data válida.");
        }

        return $this->validateDatabaseDate($date, $label);
    }

    private function validateDatabaseDate(CarbonImmutable $date, string $label): CarbonImmutable
    {
        if ($date->year < 1000 || $date->year > 9999) {
            throw new InvalidArgumentException(
                "{$label} \"{$date->format('d/m/Y')}\" está fora do intervalo de datas aceito pelo MySQL.",
            );
        }

        return $date;
    }

    private function optionalTime(mixed $value, string $label): ?string
    {
        if ($this->isBlank($value)) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->format('H:i:s');
        }

        if (is_numeric($value) && (float) $value >= 0 && (float) $value < 1) {
            return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))
                ->format('H:i:s');
        }

        $text = mb_strtolower(Str::ascii(trim((string) $value)));
        $text = preg_replace('/^as\s+/u', '', $text) ?? $text;

        if (in_array($text, ['manha', 'tarde', 'noite'], true)) {
            return null;
        }

        if (! preg_match('/^(\d{1,2})(?:\s*(?:h|:)\s*(\d{1,2})?)?$/u', $text, $matches)) {
            throw new InvalidArgumentException("{$label} \"{$text}\" não contém um horário válido.");
        }

        $hour = (int) $matches[1];
        $minute = (int) ($matches[2] ?? 0);

        if ($hour > 23 || $minute > 59) {
            throw new InvalidArgumentException("{$label} \"{$text}\" está fora do intervalo permitido.");
        }

        return sprintf('%02d:%02d:00', $hour, $minute);
    }

    private function parseDiscount(string $value): int
    {
        $hasPercentSign = str_contains($value, '%');
        $text = str_replace(',', '.', trim(str_replace('%', '', $value)));

        if (! is_numeric($text)) {
            throw new InvalidArgumentException("desconto \"{$value}\" não é válido.");
        }

        $discount = (float) $text;

        if (! $hasPercentSign && $discount >= 0 && $discount <= 1) {
            $discount *= 100;
        }

        if ($discount < 0 || $discount > 100) {
            throw new InvalidArgumentException("desconto \"{$value}\" está fora do intervalo de 0% a 100%.");
        }

        return (int) round($discount);
    }

    /**
     * @param  array{value: mixed, display: string}  $cell
     */
    private function cellString(array $cell): string
    {
        if ($this->isBlank($cell['value'])) {
            return '';
        }

        if ($cell['display'] !== '') {
            return trim($cell['display']);
        }

        return trim((string) $cell['value']);
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && in_array(trim($value), ['', '-'], true));
    }

    private function normalizePhone(string $value): ?string
    {
        $digits = preg_replace('/\D+/u', '', $value);

        return is_string($digits) && strlen($digits) > 0 ? $digits : null;
    }

    private function normalizeIdentity(string $value): string
    {
        return $this->normalizeLabel($value);
    }

    private function normalizeLabel(string $value): string
    {
        return SheetCycles::normalize($value);
    }
}
