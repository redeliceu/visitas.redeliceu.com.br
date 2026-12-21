<?php

namespace App\Console\Commands;

use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Support\GoogleSheets\GoogleCredentialsMissing;
use App\Support\GoogleSheets\GoogleDriveClient;
use App\Support\GoogleSheets\GoogleDriveRequestFailed;
use App\Support\LegacyImportReport;
use App\Support\LegacyLeadImportService;
use App\Support\SheetSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Scheduled on weekdays at 09:00 (D-042). Downloads each unit's Google
 * spreadsheet as a reader and runs it through the manual importer in
 * fill-only mode. Each unit is independent: an error in one never stops the
 * others. Output and logs carry counts only; the full report, which may hold
 * row values, is saved to private storage.
 */
class ImportSchoolSpreadsheets extends Command
{
    public const REPORT_DIRECTORY = 'importacoes-planilhas';

    /** Todas as unidades pedidas já estavam sendo sincronizadas por outra execução. */
    public const BUSY = 3;

    private const SKIPPED = 'sem mudança';

    private const BUSY_SITUATION = 'em andamento';

    protected $signature = 'planilhas:importar-leads
        {--unidade= : Só esta unidade}
        {--somente-alteradas : Pula a unidade cuja planilha não mudou desde a última importação}
        {--dry-run : Baixa e processa a planilha, mas não altera nada no sistema}';

    protected $description = 'Importa as planilhas Google dos colégios: cria leads novas e completa campos vazios das existentes';

    public function handle(LegacyLeadImportService $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        // Exported spreadsheets can be large for PhpSpreadsheet's default 128M.
        @ini_set('memory_limit', '512M');

        $units = Unidade::query()
            ->where('ativo', true)
            ->whereNotNull('planilha_google_id')
            ->when($this->option('unidade') !== null, fn ($query) => $query->whereKey($this->option('unidade')))
            ->orderBy('id')
            ->get();

        if ($units->isEmpty()) {
            $this->warn('Nenhuma unidade ativa com planilha Google cadastrada.');

            return self::SUCCESS;
        }

        try {
            $drive = GoogleDriveClient::fromConfig();
        } catch (GoogleCredentialsMissing $exception) {
            $this->error($exception->getMessage());
            Log::warning('planilhas:importar-leads', ['situacao' => 'sem credenciais']);

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('Simulação: nada será alterado.');
        }

        $rows = [];
        $failed = false;
        $onlyChanged = (bool) $this->option('somente-alteradas');
        $busy = 0;

        foreach ($units as $unit) {
            // Uma unidade por vez: o agendamento, o botão e o comando manual não se atropelam.
            $lock = Cache::lock('planilha-sync:'.$unit->id, 900);
            if (! $lock->get()) {
                $busy++;
                $rows[] = [$unit->id, self::BUSY_SITUATION, 0, 0, 0, 0, 0, 0, 0];

                continue;
            }

            try {
                [$situation, $result, $message] = $this->importUnit($importer, $drive, $unit, $dryRun, $onlyChanged);
            } finally {
                $lock->release();
            }

            if ($situation === self::SKIPPED) {
                $rows[] = [$unit->id, $situation, 0, 0, 0, 0, 0, 0, 0];

                continue;
            }

            $failed = $failed || $situation !== 'ok';

            // Guarda o que não entrou para a tela "Pendências da planilha" (só execuções reais).
            // Erro repetido na rodada frequente não gera um registro novo a cada 15 minutos.
            if (! $dryRun && ! ($onlyChanged && $this->repeatsLastError($unit, $message))) {
                PlanilhaSincronizacao::query()->create([
                    'unidade_id' => $unit->id,
                    'executada_em' => now(),
                    'situacao' => $situation === 'ok' ? PlanilhaSincronizacao::SITUACAO_OK : PlanilhaSincronizacao::SITUACAO_ERRO,
                    'erro' => $message,
                    'criadas' => $result['created'] ?? 0,
                    'completadas' => $result['updated'] ?? 0,
                    'linhas_irregulares' => $result['failed_details'] ?? [],
                ]);
            }

            $counts = $result === null ? [] : [
                'criadas' => $result['created'],
                'completadas' => $result['updated'],
                'vendedores_criados' => $result['sellers_created'],
                'atendentes_trocados' => $result['sellers_changed'],
                'agendamentos_criados' => $result['appointments_created'],
                'agendamentos_atualizados' => $result['appointments_updated'],
                'visitas_criadas' => $result['visits_created'],
                'linhas_com_erro' => count($result['failed_rows']),
                'de_outra_unidade' => $result['other_unit'],
                'valores_preservados' => count($result['raw_value_warnings']),
            ];

            $rows[] = [
                $unit->id,
                $situation,
                $counts['criadas'] ?? 0,
                $counts['completadas'] ?? 0,
                $counts['agendamentos_criados'] ?? 0,
                $counts['agendamentos_atualizados'] ?? 0,
                $counts['visitas_criadas'] ?? 0,
                $counts['atendentes_trocados'] ?? 0,
                $counts['linhas_com_erro'] ?? 0,
            ];

            Log::info('planilhas:importar-leads', [
                'unidade_id' => $unit->id,
                'situacao' => $situation,
                'dry_run' => $dryRun,
                ...$counts,
            ]);
        }

        if (! $dryRun) {
            PlanilhaSincronizacao::query()
                ->where('executada_em', '<', now()->subDays(PlanilhaSincronizacao::DIAS_HISTORICO))
                ->delete();
        }

        $this->table(
            ['Unidade', 'Situação', $dryRun ? 'Seriam criadas' : 'Leads criadas', 'Leads completadas', 'Agendamentos novos', 'Agendamentos atualizados', 'Visitas', 'Atendentes trocados', 'Linhas com erro'],
            $rows,
        );

        if ($busy > 0 && $busy === $units->count()) {
            $this->warn('Já existe uma sincronização em andamento para esta planilha.');

            return self::BUSY;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function repeatsLastError(Unidade $unit, ?string $message): bool
    {
        if ($message === null) {
            return false;
        }

        $last = PlanilhaSincronizacao::query()->where('unidade_id', $unit->id)->latest('id')->first();

        return $last?->situacao === PlanilhaSincronizacao::SITUACAO_ERRO && $last->erro === $message;
    }

    /**
     * Third item: a message the sales team can act on when the whole unit failed.
     *
     * @return array{0: string, 1: array{created: int, updated: int, sellers_created: int, sellers_changed: int, appointments_created: int, appointments_updated: int, visits_created: int, visits_updated: int, imported_without_date: int, imported_without_contact: int, other_unit: int, failed_rows: list<string>, failed_details: list<array{linha: int, motivo: string, responsavel: string|null, aluno: string|null, telefone: string|null, status: string|null}>, raw_value_warnings: list<string>, unmatched_series: array<string, int>, sheet_enrollments: list<string|null>, sheet_rows: list<array{linha: int, data_contato: string|null, data_visita: string|null, vendedor_id: int|null, contato: string|null, aluno: string|null, status: string|null}>}|null, 2: string|null}
     */
    private function importUnit(
        LegacyLeadImportService $importer,
        GoogleDriveClient $drive,
        Unidade $unit,
        bool $dryRun,
        bool $onlyChanged = false,
    ): array {
        $path = tempnam(sys_get_temp_dir(), 'planilha-');

        if ($path === false) {
            return ['erro: arquivo temporário', null, 'Falha interna ao preparar o download. Avise o suporte.'];
        }

        try {
            // Capturada antes do download: edição durante a leitura derruba a igualdade e entra na próxima rodada.
            $fingerprint = $drive->fingerprint((string) $unit->planilha_google_id);

            if ($onlyChanged && $fingerprint === $unit->planilha_versao) {
                return [self::SKIPPED, null, null];
            }

            $drive->downloadSpreadsheet((string) $unit->planilha_google_id, $path);
            $result = $importer->importFile($path, $unit->id, null, fillOnly: true, dryRun: $dryRun);
        } catch (GoogleDriveRequestFailed $exception) {
            $description = $exception->describe(GoogleDriveClient::serviceAccountEmail());
            $this->line("Unidade {$unit->id}: ".$description);

            return ['erro: Google HTTP '.($exception->status ?? 'conexão'), null, 'A planilha não pôde ser baixada: '.$description];
        } catch (ValidationException $exception) {
            $reason = (string) collect($exception->errors())->flatten()->first();
            $this->line("Unidade {$unit->id}: ".$reason);

            return ['erro: planilha inválida', null, 'A planilha foi baixada, mas não pôde ser lida: '.$reason];
        } catch (Throwable $exception) {
            report($exception);

            return ['erro: '.class_basename($exception), null, 'A importação falhou por um erro interno ('.class_basename($exception).'). Avise o suporte.'];
        } finally {
            @unlink($path);
        }

        if (! $dryRun) {
            $unit->forceFill([
                'planilha_importada_em' => now(),
                'planilha_versao' => $fingerprint,
                'planilha_matriculas' => $result['sheet_enrollments'],
            ])->save();
            // Retrato das linhas para contar visitas pela "Data Visita" (D-069).
            app(SheetSnapshot::class)->replace($unit->id, $result['sheet_rows'], now());
        }

        Storage::disk('local')->put(
            self::REPORT_DIRECTORY.'/unidade-'.$unit->id.'-'.now()->format('Ymd-His').($dryRun ? '-simulacao' : '').'.md',
            LegacyImportReport::markdown(
                $result,
                $unit->nome,
                $dryRun ? 'Simulação da importação da planilha Google' : 'Importação automática da planilha Google',
            ),
        );

        return ['ok', $result, null];
    }
}
