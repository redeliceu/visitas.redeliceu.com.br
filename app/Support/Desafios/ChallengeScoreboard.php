<?php

namespace App\Support\Desafios;

use App\Models\Desafio;
use App\Models\DesafioResultado;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Matricula;
use App\Models\MatriculaAudit;
use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\LegacyLeadImportService;
use App\Support\ManagerPanelService;
use App\Support\SheetVisits;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Apuração dos desafios entre unidades, conforme o Regulamento (D-043).
 * O placar é sempre recalculado a partir dos registros (R-40); nada é
 * acumulado em contador.
 *
 * @phpstan-type Registro array{id: int, em: string, vendedor_id: int|null, fonte: string, aluno?: string|null}
 * @phpstan-type Fato array{id: int, em: string, unidade_id: int, vendedor_id: int|null, fonte: string, aluno?: string|null}
 * @phpstan-type Participante array{key: string, unidade_id: int|null, vendedor_id: int|null, rotulo: string, meta: int|null, base: int|null, destaque: Destaque|null, registros: Collection<int, Fato>}
 * @phpstan-type Destaque array{vendedor_id: int, nome: string, valor: int, base: int|null, taxa: float|null}
 * @phpstan-type Linha array{key: string, unidade_id: int|null, vendedor_id: int|null, rotulo: string, meta: int|null, valor: int, base: int|null, taxa: float|null, destaque: Destaque|null, alcancado_em: CarbonImmutable|null, chegou: bool, posicao: int, pontos: int, progresso: int, registros: list<Registro>}
 * @phpstan-type Placar array{rows: list<Linha>, terminou_em: CarbonImmutable|null, descartes: array<string, int>, sem_vendedor: int}
 *
 * @phpstan-import-type VisitaPlanilha from SheetVisits
 */
class ChallengeScoreboard
{
    /** Fontes gravadas pelos importadores; visitas delas não contam (R-21). */
    /** Origem do registro: efetivado no sistema ou lead "Matriculado" da planilha/importação (R-15). */
    public const FONTE_SISTEMA = 'sistema';

    public const FONTE_PLANILHA = 'planilha';

    /** Visita contada pela "Data Visita" de uma linha da planilha (D-069). */
    public const FONTE_LINHA = 'linha';

    /** @var (\Closure(VisitaPlanilha): (CarbonImmutable|null))|null */
    private ?\Closure $seenResolver = null;

    public function __construct(
        private readonly SheetVisits $sheetVisits,
        private readonly SheetRefresher $refresher,
    ) {}

    /**
     * Cópia que decide quando cada visita da planilha foi vista. Serve à
     * reapuração de desafios anteriores ao retrato, que não têm esse registro.
     *
     * @param  \Closure(VisitaPlanilha): (CarbonImmutable|null)  $resolver
     */
    public function usingSeen(\Closure $resolver): static
    {
        $copy = clone $this;
        $copy->seenResolver = $resolver;

        return $copy;
    }

    public const FONTES_IMPORTADAS = [
        LegacyLeadImportService::SOURCE_MANUAL,
        LegacyLeadImportService::SOURCE_SHEET,
    ];

    /**
     * @return array{
     *     rows: list<Linha>,
     *     terminou_em: CarbonImmutable|null,
     *     descartes: array<string, int>,
     *     sem_vendedor: int
     * }
     */
    public function compute(Desafio $desafio, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        // Instantes reais (UTC) do início e do fim em Brasília.
        $inicio = $desafio->inicioInstante();
        $fim = $desafio->fimInstante();
        $janelaFim = $now->lessThan($fim) ? $now : $fim;
        $unitIds = array_values(array_map('intval', $desafio->unidade_ids));

        if ($now->lessThan($inicio)) {
            return $this->result($desafio, [], null, [], 0);
        }

        [$records, $descartes, $base] = $this->recordsFor($desafio->disputa(), $desafio, $unitIds, $inicio, $fim, $now);

        $semVendedor = 0;
        if ($desafio->porVendedor()) {
            $semVendedor = $records->whereNull('vendedor_id')->count();
            $participants = $this->sellerParticipants($records, $base);
        } else {
            $units = Unidade::query()->findMany($unitIds)->keyBy('id');
            $destaques = $desafio->comDestaque() ? $this->destaques($desafio, $unitIds, $inicio, $fim, $now, $records, $base) : [];
            $participants = collect($unitIds)->map(fn (int $unitId): array => [
                'key' => 'u:'.$unitId,
                'unidade_id' => $unitId,
                'vendedor_id' => null,
                'rotulo' => $units->get($unitId)->nome ?? 'Unidade '.$unitId,
                'meta' => $desafio->metaDe($unitId),
                'base' => $base->isEmpty() ? null : $base->where('unidade_id', $unitId)->count(),
                'destaque' => $destaques[$unitId] ?? null,
                'registros' => $records->where('unidade_id', $unitId)->values(),
            ]);
        }

        $terminouEm = null;
        if ($desafio->isCorrida()) {
            $alvo = max(1, (int) $desafio->alvo);
            $reach = $participants
                ->map(fn (array $p): array => [
                    'unidade_id' => $p['unidade_id'],
                    'em' => $p['registros']->count() >= $alvo ? $p['registros'][$alvo - 1]['em'] : null,
                ])
                ->filter(fn (array $item): bool => $item['em'] !== null);
            // Por vendedor, a unidade vale pelo primeiro vendedor dela a chegar.
            if ($desafio->vendedorPontuaUnidade()) {
                $reach = $reach->sortBy('em')->unique('unidade_id');
            }
            $reachTimes = $reach->pluck('em')->sort()->values();
            $vagas = min($this->scoringSlots($desafio), count($unitIds));
            // A corrida termina quando não há mais pontos a distribuir (R-41).
            if ($vagas > 0 && $reachTimes->count() >= $vagas) {
                $terminouEm = CarbonImmutable::parse($reachTimes[$vagas - 1]);
                $limite = $terminouEm->toIso8601String();
                $participants = $participants->map(function (array $p) use ($limite): array {
                    $p['registros'] = $p['registros']->filter(fn (array $r): bool => $r['em'] <= $limite)->values();

                    return $p;
                });
            }
        }

        if ($desafio->individual() && $participants->isNotEmpty()) {
            // Missão individual termina antes do fim se todas baterem a meta (R-74).
            $reachTimes = $participants->map(fn (array $p) => $p['meta'] !== null && $p['registros']->count() >= $p['meta'] ? $p['registros'][$p['meta'] - 1]['em'] : null);
            if ($reachTimes->filter()->count() === $participants->count()) {
                $terminouEm = CarbonImmutable::parse($reachTimes->sort()->last());
            }
        }

        if ($terminouEm === null && $now->greaterThan($fim)) {
            $terminouEm = $fim;
        }

        return $this->result($desafio, $participants->all(), $terminouEm, $descartes, $semVendedor);
    }

    /**
     * Executa a apuração periódica (R-43): grava o término e, passada a janela
     * de conferência, congela o resultado oficial (R-42).
     */
    public function apurar(Desafio $desafio, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());

        if ($desafio->cancelado_em !== null || $desafio->congelado_em !== null || $now->lessThan($desafio->inicioInstante())) {
            return false;
        }

        $placar = $this->compute($desafio, $now);
        if (! $this->dueToFreeze($desafio, $placar['terminou_em'], $now)) {
            return false;
        }

        // Antes de congelar, a planilha de cada unidade é lida de novo; se
        // alguma falhar, o resultado espera a próxima apuração (D-069).
        if (! $this->refresher->refresh(array_values(array_map('intval', $desafio->unidade_ids)))) {
            Log::warning('desafios:apurar', ['desafio_id' => $desafio->id, 'situacao' => 'planilha não sincronizada; congelamento adiado']);

            return false;
        }

        $placar = $this->compute($desafio, $now);
        $terminouEm = $placar['terminou_em'];
        if ($terminouEm === null || ! $this->dueToFreeze($desafio, $terminouEm, $now)) {
            return false;
        }

        $this->freeze($desafio, $placar, $now);

        $desafio->refresh();

        return $desafio->congelado_em !== null;
    }

    /**
     * Grava (ou regrava, na reapuração) o resultado oficial.
     *
     * @param  Placar  $placar
     */
    public function freeze(Desafio $desafio, array $placar, CarbonInterface $now, bool $replace = false): void
    {
        $terminouEm = $placar['terminou_em'];

        DB::transaction(function () use ($desafio, $placar, $now, $terminouEm, $replace): void {
            $locked = Desafio::query()->lockForUpdate()->findOrFail($desafio->id);
            if (($locked->congelado_em !== null && ! $replace) || $locked->cancelado_em !== null) {
                return;
            }

            DesafioResultado::query()->where('desafio_id', $locked->id)->delete();
            foreach ($placar['rows'] as $row) {
                DesafioResultado::query()->create([
                    'desafio_id' => $locked->id,
                    'unidade_id' => $row['unidade_id'],
                    'vendedor_id' => $row['vendedor_id'],
                    'rotulo' => $row['rotulo'],
                    'posicao' => $row['posicao'],
                    'valor' => $row['valor'],
                    'base' => $row['base'],
                    'pontos' => $row['pontos'],
                    'alcancado_em' => $row['alcancado_em'],
                    'registros' => $row['registros'],
                    'destaque' => $row['destaque'],
                ]);
            }

            $locked->forceFill(['terminou_em' => $terminouEm, 'congelado_em' => $replace ? ($locked->congelado_em ?? $now) : $now])->save();
        });
    }

    /**
     * Passou a janela de conferência (R-42)? Nos desafios com visitas da
     * planilha, também o prazo de lançamento: 24 h após o fim do dia do
     * término, no horário de Brasília (D-069). Grava o término provisório.
     */
    private function dueToFreeze(Desafio $desafio, ?CarbonImmutable $terminouEm, CarbonImmutable $now): bool
    {
        $due = $terminouEm !== null && ! $now->lessThan($terminouEm->addHours(Desafio::JANELA_CONFERENCIA_HORAS));
        if ($due && $this->countsSheetVisits($desafio)) {
            $due = ! $now->lessThan($this->launchDeadline($terminouEm));
        }

        if (! $due && $desafio->terminou_em?->toDateTimeString() !== $terminouEm?->toDateTimeString()) {
            $desafio->forceFill(['terminou_em' => $terminouEm])->save();
        }

        return $due;
    }

    private function countsSheetVisits(Desafio $desafio): bool
    {
        $visitDisputes = [Desafio::DISPUTA_VISITAS, Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA, Desafio::DISPUTA_CONVERSAO_LEAD_VISITA];

        $disputes = $desafio->comDestaque() ? [$desafio->disputa(), $desafio->disputaDestaque()] : [$desafio->disputa()];

        return array_intersect($disputes, $visitDisputes) !== []
            && $this->sheetVisits->sheetUnitIds(array_values(array_map('intval', $desafio->unidade_ids))) !== [];
    }

    /**
     * Visita lançada na planilha até 24 h depois do fim do dia (D-069), em
     * Brasília. $lastDay é um instante; vale o dia dele em Brasília.
     */
    public function launchDeadline(CarbonInterface $lastDay): CarbonImmutable
    {
        return CarbonImmutable::parse($this->dia($lastDay).' 23:59:59', Desafio::FUSO)
            ->addHours(Desafio::JANELA_CONFERENCIA_HORAS)
            ->utc();
    }

    /**
     * Placar oficial (congelado) no mesmo formato do provisório.
     *
     * @return list<Linha>
     */
    public function frozenRows(Desafio $desafio): array
    {
        $resultados = $desafio->resultados()->get();
        $max = max(1, (int) $resultados->max('valor'));

        return array_values($resultados->map(fn (DesafioResultado $r): array => [
            'key' => $r->vendedor_id ? 'v:'.$r->vendedor_id : 'u:'.$r->unidade_id,
            'unidade_id' => $r->unidade_id,
            'vendedor_id' => $r->vendedor_id,
            'rotulo' => $r->rotulo,
            'meta' => $desafio->metaDe($r->unidade_id),
            'valor' => $r->valor,
            'base' => $r->base,
            'taxa' => $this->rate($r->valor, $r->base),
            'destaque' => $r->destaque,
            'alcancado_em' => $r->alcancado_em ? CarbonImmutable::instance($r->alcancado_em) : null,
            'chegou' => $this->reached($desafio, $r->valor, $desafio->metaDe($r->unidade_id)),
            'posicao' => $r->posicao,
            'pontos' => $r->pontos,
            'progresso' => $this->progress($desafio, $r->valor, $max, $desafio->metaDe($r->unidade_id)),
            'registros' => array_values(array_map(fn (array $registro): array => [
                'id' => (int) $registro['id'],
                'em' => (string) $registro['em'],
                'vendedor_id' => isset($registro['vendedor_id']) ? (int) $registro['vendedor_id'] : null,
                'fonte' => (string) ($registro['fonte'] ?? self::FONTE_SISTEMA),
                'aluno' => isset($registro['aluno']) ? (string) $registro['aluno'] : null,
            ], $r->registros)),
        ])->all());
    }

    /**
     * Matrículas válidas pelas mesmas regras dos desafios (R-10 a R-14), para
     * blocos da arena fora de um desafio (ex.: "Tripulantes da semana").
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, Fato>
     */
    public function enrollments(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim): Collection
    {
        return $this->enrollmentRecords($unitIds, $inicio, $fim)[0];
    }

    public function scoringSlots(Desafio $desafio): int
    {
        if ($desafio->tipo === Desafio::TIPO_MELHOR_VENDEDOR) {
            return 1;
        }

        return count(array_filter(Desafio::TABELA_PONTOS[$desafio->pontos] ?? [$desafio->pontos]));
    }

    /**
     * Matrículas efetivadas no sistema (R-10 a R-14).
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>}
     */
    private function enrollmentRecords(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $janelaFim): array
    {
        $candidates = Matricula::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereBetween('created_at', [$inicio, $janelaFim])
            ->with(['visita:id,vendedor_id,lead_id', 'lead:id,vendedor_id'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'unidade_id', 'lead_id', 'visita_id', 'status', 'created_at']);

        $seen = [];
        $descartes = ['canceladas' => 0, 'duplicadas' => 0];
        $records = collect();

        foreach ($candidates as $enrollment) {
            if ($enrollment->status !== 'Ativa') {
                $descartes['canceladas']++;

                continue;
            }

            $aluno = $enrollment->lead_id ? 'l'.$enrollment->lead_id : 'v'.$enrollment->visita_id;
            if (isset($seen[$aluno])) {
                $descartes['duplicadas']++;

                continue;
            }
            $seen[$aluno] = true;

            $sellerId = $enrollment->visita->vendedor_id ?? $enrollment->lead?->vendedor_id;
            $records->push([
                'id' => $enrollment->id,
                'em' => CarbonImmutable::instance($enrollment->created_at)->toIso8601String(),
                'unidade_id' => (int) $enrollment->unidade_id,
                'vendedor_id' => $sellerId !== null ? (int) $sellerId : null,
                'fonte' => self::FONTE_SISTEMA,
            ]);
        }

        // Leads "Matriculado" vindas da planilha/importação, pela data de matrícula (R-15, D-046).
        // Lead com matrícula no sistema (direta ou pela visita) fica só com a do sistema.
        $planilha = Lead::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereHas('status', fn (Builder $query) => $query->where('nome', 'Matriculado'))
            // Rematrícula e quem já é aluno não pontuam (D-066).
            ->whereNull('tipo_matricula')
            // Datas sem hora: dias de calendário de Brasília.
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $dated) => $dated
                    ->whereDate('data_matricula', '>=', $this->dia($inicio))
                    ->whereDate('data_matricula', '<=', $this->dia($janelaFim)))
                ->orWhere(fn (Builder $undated) => $undated
                    ->whereNull('data_matricula')
                    ->whereDate('data', '>=', $this->dia($inicio))
                    ->whereDate('data', '<=', $this->dia($janelaFim))))
            ->whereDoesntHave('matriculas')
            ->whereDoesntHave('visitas', fn (Builder $query) => $query->whereHas('matriculas'))
            ->get(['id', 'unidade_id', 'vendedor_id', 'data', 'data_matricula']);

        foreach ($planilha as $lead) {
            if (isset($seen['l'.$lead->id])) {
                $descartes['duplicadas']++;

                continue;
            }
            $seen['l'.$lead->id] = true;
            $quando = $lead->data_matricula ?? $lead->data;
            $records->push([
                'id' => $lead->id,
                'em' => $this->inicioDoDia($quando)->toIso8601String(),
                'unidade_id' => (int) $lead->unidade_id,
                'vendedor_id' => $lead->vendedor_id !== null ? (int) $lead->vendedor_id : null,
                'fonte' => self::FONTE_PLANILHA,
            ]);
        }
        $records = $records->sortBy([['em', 'asc'], ['id', 'asc']])->values();

        // Reativadas durante o desafio, mas efetivadas antes dele (R-11).
        $descartes['reativadas_fora_do_periodo'] = MatriculaAudit::query()
            ->where('acao', 'Reativada')
            ->whereBetween('created_at', [$inicio, $janelaFim])
            ->whereHas('matricula', fn (Builder $query) => $query
                ->whereIn('unidade_id', $unitIds)
                ->where('created_at', '<', $inicio))
            ->distinct()
            ->count('matricula_id');

        return [$records, $descartes];
    }

    /**
     * Registros da disputa e, nas conversões, a base de quem poderia converter.
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>, 2: Collection<int, Fato>}
     */
    private function recordsFor(string $disputa, Desafio $desafio, array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $janelaFim = $now->lessThan($fim) ? $now : $fim;

        if ($disputa === Desafio::DISPUTA_VISITAS) {
            [$records, $descartes] = $this->visitRecords($unitIds, $inicio, $fim, $now);

            return [$records, $descartes, collect()];
        }

        if ($disputa === Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA || $disputa === Desafio::DISPUTA_CONVERSAO_LEAD_VISITA) {
            return $this->conversionRecords($disputa, $unitIds, $inicio, $fim, $now);
        }

        [$records, $descartes] = $this->enrollmentRecords($unitIds, $inicio, $janelaFim);

        return [$records, $descartes, collect()];
    }

    /**
     * Conversões (D-055). Nas unidades com planilha, pelas visitas da "Data
     * Visita" (D-069); nas demais, pelos registros do sistema.
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>, 2: Collection<int, Fato>}
     */
    private function conversionRecords(string $disputa, array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $sheetUnits = $this->sheetVisits->sheetUnitIds($unitIds);
        $otherUnits = array_values(array_diff($unitIds, $sheetUnits));
        $janelaFim = $now->lessThan($fim) ? $now : $fim;
        [$records, $descartes, $base] = $otherUnits === [] ? [collect(), [], collect()] : $this->systemConversionRecords($disputa, $otherUnits, $inicio, $janelaFim);

        if ($sheetUnits !== []) {
            [$visits, $late] = $this->sheetVisitsIn($sheetUnits, $inicio, $fim, $now);
            if ($late > 0) {
                $descartes['lancadas_fora_do_prazo'] = $late;
            }

            if ($disputa === Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA) {
                // Base: as visitas do período; converte quem tem "Matriculado" em
                // alguma linha da mesma visita ou matrícula ativa no sistema.
                $visits = $this->sheetVisits->withSystemEnrollments($visits);
                $records = $records->concat($visits->filter(fn (array $visit): bool => $visit['matriculado'])->map(fn (array $visit): array => $this->visitFato($visit)));
                $base = $base->concat($visits->map(fn (array $visit): array => $this->visitFato($visit)));
            } else {
                // Base: famílias com "Data do contato" no período unidas às visitas
                // do período; nunca passa de 100% (D-069).
                $visited = $visits->pluck('familia')->flip();
                $contacts = $this->sheetVisits->contacts($sheetUnits, $this->dia($inicio), $this->dia($janelaFim))
                    ->reject(fn (array $contact): bool => $visited->has($contact['familia']));
                $records = $records->concat($visits->map(fn (array $visit): array => $this->visitFato($visit)));
                $base = $base->concat($visits->map(fn (array $visit): array => $this->visitFato($visit)))
                    ->concat($contacts->map(fn (array $contact): array => $this->fato($contact['id'], $this->inicioDoDia($contact['data_contato']), $contact['unidade_id'], $contact['vendedor_id'], self::FONTE_LINHA)));
            }
        }

        $sort = fn (Collection $items): Collection => $items->sortBy([['em', 'asc'], ['id', 'asc']])->values();

        return [$sort($records), $descartes, $sort($base)];
    }

    /**
     * Conversões pelos registros do sistema, nas unidades sem planilha: por
     * coorte do período, de quantos leads ou visitas do período avançaram.
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>, 2: Collection<int, Fato>}
     */
    private function systemConversionRecords(string $disputa, array $unitIds, CarbonImmutable $inicio, CarbonImmutable $janelaFim): array
    {
        $de = $this->dia($inicio);
        $ate = $this->dia($janelaFim);

        if ($disputa === Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA) {
            $enrolledStatus = LeadStatus::query()->where('nome', 'Matriculado')->value('id');
            $all = Visita::query()
                ->whereIn('unidade_id', $unitIds)
                ->whereDate('data', '>=', $de)
                ->whereDate('data', '<=', $ate)
                ->with(['matriculaAtiva:id,visita_id', 'lead:id,vendedor_id,status_id'])
                ->orderBy('data')
                ->orderBy('id')
                ->get(['id', 'unidade_id', 'lead_id', 'vendedor_id', 'status', 'data']);

            $enrolled = fn (Visita $visit): bool => in_array($visit->status, ManagerPanelService::ENROLLED_VISIT_STATUSES, true)
                || $visit->matriculaAtiva !== null
                || ($enrolledStatus !== null && (int) $visit->lead?->status_id === (int) $enrolledStatus);
            $record = function (Visita $visit): array {
                return $this->fato($visit->id, $this->inicioDoDia($visit->data), (int) $visit->unidade_id, $visit->vendedor_id ?? $visit->lead?->vendedor_id, self::FONTE_SISTEMA);
            };

            return [$all->filter($enrolled)->map($record)->values(), [], $all->map($record)->values()];
        }

        $all = Lead::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $de)
            ->whereDate('data', '<=', $ate)
            ->orderBy('data')
            ->orderBy('id')
            ->get(['id', 'unidade_id', 'vendedor_id', 'data']);
        $withVisit = Visita::query()->whereIn('lead_id', $all->modelKeys())->pluck('lead_id')->flip();
        $record = fn (Lead $lead): array => $this->fato($lead->id, $this->inicioDoDia($lead->data), (int) $lead->unidade_id, $lead->vendedor_id, self::FONTE_PLANILHA);

        return [$all->filter(fn (Lead $lead): bool => $withVisit->has($lead->id))->map($record)->values(), [], $all->map($record)->values()];
    }

    /**
     * Um participante por vendedor que tem conversão ou base na disputa.
     *
     * @param  Collection<int, Fato>  $records
     * @param  Collection<int, Fato>  $base
     * @return Collection<int, Participante>
     */
    private function sellerParticipants(Collection $records, Collection $base): Collection
    {
        $sellerIds = $records->pluck('vendedor_id')->merge($base->pluck('vendedor_id'))->filter()->unique()->values();
        $sellers = Vendedor::query()->with('unidade:id,nome')->findMany($sellerIds->all())->keyBy('id');

        return $sellerIds->map(fn (int $sellerId): array => $this->participant(
            $sellerId,
            $sellers->get($sellerId),
            $records->where('vendedor_id', $sellerId)->values(),
            $base,
        ));
    }

    /**
     * Vendedor que mais se destaca em cada escola numa missão individual (D-055).
     * Ordem: mais conversões (ou registros), depois maior taxa, depois nome.
     *
     * @param  list<int>  $unitIds
     * @param  Collection<int, Fato>  $mainRecords
     * @param  Collection<int, Fato>  $mainBase
     * @return array<int, Destaque>
     */
    private function destaques(Desafio $desafio, array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now, Collection $mainRecords, Collection $mainBase): array
    {
        $disputa = $desafio->disputaDestaque();
        [$records, , $base] = $disputa === $desafio->disputa()
            ? [$mainRecords, [], $mainBase]
            : $this->recordsFor($disputa, $desafio, $unitIds, $inicio, $fim, $now);

        $result = [];
        $best = $this->sellerParticipants($records, $base)
            ->filter(fn (array $p): bool => $p['unidade_id'] !== null)
            ->map(fn (array $p): array => [
                'unidade_id' => (int) $p['unidade_id'],
                'vendedor_id' => (int) $p['vendedor_id'],
                'nome' => trim(explode(' · ', (string) $p['rotulo'])[0]),
                'valor' => $p['registros']->count(),
                'base' => $p['base'],
                'taxa' => $this->rate($p['registros']->count(), $p['base']),
            ])
            ->filter(fn (array $p): bool => $p['valor'] > 0)
            ->sort(fn (array $a, array $b): int => [$b['valor'], $b['taxa'] ?? 0, $a['nome']] <=> [$a['valor'], $a['taxa'] ?? 0, $b['nome']]);

        foreach ($best as $item) {
            $unitId = $item['unidade_id'];
            if (! isset($result[$unitId])) {
                $result[$unitId] = ['vendedor_id' => $item['vendedor_id'], 'nome' => $item['nome'], 'valor' => $item['valor'], 'base' => $item['base'], 'taxa' => $item['taxa']];
            }
        }

        return $result;
    }

    /** O dia de calendário de um instante, em Brasília. */
    private function dia(CarbonInterface $instante): string
    {
        return CarbonImmutable::instance($instante)->setTimezone(Desafio::FUSO)->toDateString();
    }

    /** Data sem hora (gravada como dia de calendário): meia-noite de Brasília, em UTC. */
    private function inicioDoDia(CarbonInterface|string|null $data): CarbonImmutable
    {
        $dia = $data instanceof CarbonInterface ? $data->format('Y-m-d') : CarbonImmutable::parse($data)->toDateString();

        return CarbonImmutable::parse($dia, Desafio::FUSO)->startOfDay()->utc();
    }

    /** @return Fato */
    private function fato(int $id, CarbonInterface|string|null $quando, int $unitId, int|string|null $sellerId, string $fonte): array
    {
        return [
            'id' => $id,
            'em' => CarbonImmutable::parse($quando)->toIso8601String(),
            'unidade_id' => $unitId,
            'vendedor_id' => $sellerId !== null ? (int) $sellerId : null,
            'fonte' => $fonte,
        ];
    }

    /**
     * @param  Collection<int, Fato>  $records
     * @param  Collection<int, Fato>  $base
     * @return Participante
     */
    private function participant(int $sellerId, ?Vendedor $seller, Collection $records, Collection $base): array
    {
        return [
            'key' => 'v:'.$sellerId,
            'unidade_id' => $seller?->unidade_id,
            'vendedor_id' => $sellerId,
            'rotulo' => trim(($seller->nome ?? 'Vendedor').' · '.($seller?->unidade->nome ?? '')),
            'meta' => null,
            'base' => $base->isEmpty() ? null : $base->where('vendedor_id', $sellerId)->count(),
            'destaque' => null,
            'registros' => $records,
        ];
    }

    private function rate(int $valor, ?int $base): ?float
    {
        return $base !== null && $base > 0 ? round($valor * 100 / $base, 1) : null;
    }

    /**
     * Visitas do desafio. Nas unidades com planilha, pela "Data Visita" (D-069):
     * qualquer STATUS, uma por família na mesma visita, lançada até 24 h após
     * o fim. Nas unidades sem planilha, as lançadas no sistema (R-20 a R-23).
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>}
     */
    private function visitRecords(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $sheetUnits = $this->sheetVisits->sheetUnitIds($unitIds);
        $otherUnits = array_values(array_diff($unitIds, $sheetUnits));
        [$records, $descartes] = $otherUnits === [] ? [collect(), []] : $this->systemVisitRecords($otherUnits, $inicio, $fim, $now);

        if ($sheetUnits !== []) {
            [$visits, $late] = $this->sheetVisitsIn($sheetUnits, $inicio, $fim, $now);
            $records = $records->concat($visits->map(fn (array $visit): array => $this->visitFato($visit)));
            $descartes['lancadas_fora_do_prazo'] = ($descartes['lancadas_fora_do_prazo'] ?? 0) + $late;
        }

        return [$records->sortBy([['em', 'asc'], ['id', 'asc']])->values(), $descartes];
    }

    /**
     * Visitas da planilha com data no período (até hoje) e o número das
     * lançadas depois do prazo.
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, VisitaPlanilha>, 1: int}
     */
    private function sheetVisitsIn(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $ultimaData = $this->dia($now->lessThan($fim) ? $now : $fim);
        $prazo = $this->launchDeadline($fim);
        $visits = $this->sheetVisits->visits($unitIds, $this->dia($inicio), $ultimaData);

        if ($this->seenResolver !== null) {
            $resolver = $this->seenResolver;
            $visits = $visits->map(function (array $visit) use ($resolver): array {
                $visit['vista_em'] = $resolver($visit);

                return $visit;
            });
        }

        // Prazo de cada unidade: estende-se se a planilha estava com erro quando ele acabou.
        $prazos = $this->unitDeadlines($unitIds, $prazo);

        // Sem registro de quando foi vista (reapuração sem correspondência), a visita conta.
        [$inTime, $late] = $visits->partition(function (array $visit) use ($prazos, $prazo): bool {
            $limite = array_key_exists($visit['unidade_id'], $prazos) ? $prazos[$visit['unidade_id']] : $prazo;

            return $visit['vista_em'] === null || $limite === null || ! $visit['vista_em']->greaterThan($limite);
        });

        return [$inTime->values(), $late->count()];
    }

    /**
     * Prazo de lançamento por unidade. Se a importação da planilha estava com
     * erro quando o prazo acabou (último registro de sincronização até o
     * prazo com situação de erro), o prazo da unidade vai até a primeira
     * importação bem-sucedida depois dele; sem ela ainda, não há limite (o
     * congelamento já espera a planilha). Erros repetidos não geram registro
     * novo, então o último registro representa o estado da planilha.
     *
     * @param  list<int>  $unitIds
     * @return array<int, CarbonImmutable|null>
     */
    private function unitDeadlines(array $unitIds, CarbonImmutable $prazo): array
    {
        $prazos = [];

        foreach ($unitIds as $unitId) {
            $last = PlanilhaSincronizacao::query()
                ->where('unidade_id', $unitId)
                ->where('executada_em', '<=', $prazo)
                ->orderByDesc('executada_em')
                ->orderByDesc('id')
                ->first(['id', 'situacao']);

            if ($last?->situacao !== PlanilhaSincronizacao::SITUACAO_ERRO) {
                $prazos[$unitId] = $prazo;

                continue;
            }

            $ok = PlanilhaSincronizacao::query()
                ->where('unidade_id', $unitId)
                ->where('executada_em', '>', $prazo)
                ->where('situacao', PlanilhaSincronizacao::SITUACAO_OK)
                ->orderBy('executada_em')
                ->orderBy('id')
                ->first(['id', 'executada_em']);

            $prazos[$unitId] = $ok === null ? null : CarbonImmutable::instance($ok->executada_em);
        }

        return $prazos;
    }

    /**
     * @param  VisitaPlanilha  $visit
     * @return Fato
     */
    private function visitFato(array $visit): array
    {
        $linhas = $visit['linhas'] === [] ? '' : 'linha '.implode(', ', $visit['linhas']);
        $alunos = implode(', ', $visit['alunos']);

        return [
            'id' => $visit['id'],
            'em' => $this->visitMoment($visit['data_visita'], $visit['vista_em']),
            'unidade_id' => $visit['unidade_id'],
            'vendedor_id' => $visit['vendedor_id'],
            'fonte' => self::FONTE_LINHA,
            'aluno' => mb_substr(trim($alunos.($alunos !== '' && $linhas !== '' ? ' · ' : '').$linhas), 0, 255) ?: null,
        ];
    }

    /**
     * O momento da visita é o dia da "Data Visita"; dentro do dia, a hora em
     * que a sincronização a viu (horário de Brasília) desempata. Lançada depois
     * do dia, fica no fim dele; antes, no começo.
     */
    private function visitMoment(string $dataVisita, ?CarbonImmutable $vista): string
    {
        $start = CarbonImmutable::parse($dataVisita, Desafio::FUSO)->startOfDay();
        if ($vista === null) {
            return $start->utc()->toIso8601String();
        }

        $local = $vista->setTimezone(Desafio::FUSO);

        return $local->max($start)->min($start->endOfDay())->utc()->toIso8601String();
    }

    /**
     * Visitas lançadas no sistema (R-20 a R-23), nas unidades sem planilha.
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, Fato>, 1: array<string, int>}
     */
    private function systemVisitRecords(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $limiteLancamento = $fim->addHours(Desafio::JANELA_CONFERENCIA_HORAS);
        $limite = $now->lessThan($limiteLancamento) ? $now : $limiteLancamento;
        $ultimaData = $this->dia($now->lessThan($fim) ? $now : $fim);

        $base = fn (): Builder => Visita::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $this->dia($inicio))
            ->whereDate('data', '<=', $ultimaData);
        $importFilter = fn (Builder $query) => $query->whereNull('fonte')->orWhereNotIn('fonte', self::FONTES_IMPORTADAS);

        $records = $base()
            ->where($importFilter)
            ->whereBetween('created_at', [$inicio, $limite])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'unidade_id', 'vendedor_id', 'created_at'])
            ->map(fn (Visita $visit): array => $this->fato($visit->id, $visit->created_at, (int) $visit->unidade_id, $visit->vendedor_id, self::FONTE_SISTEMA))
            ->values();

        $descartes = [
            'importadas' => $base()->whereIn('fonte', self::FONTES_IMPORTADAS)->count(),
            'lancadas_fora_do_prazo' => $base()
                ->where($importFilter)
                ->where(fn (Builder $query) => $query
                    ->where('created_at', '<', $inicio)
                    ->orWhere('created_at', '>', $limite))
                ->count(),
        ];

        return [$records, $descartes];
    }

    /**
     * @param  array<int, Participante>  $participants
     * @param  array<string, int>  $descartes
     * @return array{
     *     rows: list<Linha>,
     *     terminou_em: CarbonImmutable|null,
     *     descartes: array<string, int>,
     *     sem_vendedor: int
     * }
     */
    private function result(Desafio $desafio, array $participants, ?CarbonImmutable $terminouEm, array $descartes, int $semVendedor): array
    {
        $rows = collect($participants)->map(function (array $p) use ($desafio): array {
            $registros = $p['registros'];
            $valor = $registros->count();
            $chegou = $this->reached($desafio, $valor, $p['meta']);
            $linha = $desafio->individual() ? (int) $p['meta'] : max(1, (int) $desafio->alvo);
            $marco = $chegou ? $registros[$linha - 1]['em'] : ($registros->last()['em'] ?? null);

            return [
                'key' => $p['key'],
                'unidade_id' => $p['unidade_id'],
                'vendedor_id' => $p['vendedor_id'],
                'rotulo' => $p['rotulo'],
                'meta' => $p['meta'],
                'valor' => $valor,
                'base' => $p['base'],
                'taxa' => $this->rate($valor, $p['base']),
                'destaque' => $p['destaque'],
                'alcancado_em' => $marco ? CarbonImmutable::parse($marco) : null,
                'chegou' => $chegou,
                'registros' => array_values($registros->map(fn (array $r): array => [
                    'id' => $r['id'],
                    'em' => $r['em'],
                    'vendedor_id' => $r['vendedor_id'],
                    'fonte' => $r['fonte'],
                    'aluno' => $r['aluno'] ?? null,
                ])->all()),
            ];
        });

        // Ordem: quem cruzou a chegada, maior valor (na individual, maior % da meta), quem chegou antes (R-44, R-73).
        $sorted = $rows->sort(function (array $a, array $b): int {
            if ($a['chegou'] !== $b['chegou']) {
                return $a['chegou'] ? -1 : 1;
            }
            if (! $a['chegou'] && $a['meta'] !== null && $b['meta'] !== null) {
                $ratio = ($b['valor'] * $a['meta']) <=> ($a['valor'] * $b['meta']);
                if ($ratio !== 0) {
                    return $ratio;
                }
            }
            if (! $a['chegou'] && $a['valor'] !== $b['valor']) {
                return $b['valor'] <=> $a['valor'];
            }
            // Conversão: com o mesmo volume, vale a maior taxa (menor base).
            if ($a['base'] !== null && $b['base'] !== null && $a['valor'] === $b['valor']) {
                $byRate = ($b['valor'] * $a['base']) <=> ($a['valor'] * $b['base']);
                if ($byRate !== 0) {
                    return $byRate;
                }
            }
            $ta = $a['alcancado_em']?->getTimestamp() ?? PHP_INT_MAX;
            $tb = $b['alcancado_em']?->getTimestamp() ?? PHP_INT_MAX;

            return [$ta, $a['rotulo']] <=> [$tb, $b['rotulo']];
        })->values();

        $tabela = $desafio->porVendedor() ? [0, 0, 0] : (Desafio::TABELA_PONTOS[$desafio->pontos] ?? [$desafio->pontos, 0, 0]);
        $max = max(1, (int) $sorted->max('valor'));
        $posicao = 0;
        $anterior = null;
        $final = [];

        foreach ($sorted as $index => $row) {
            $assinatura = [$row['chegou'], $row['valor'], $row['base'], $row['meta'], $row['alcancado_em']?->getTimestamp()];
            if ($assinatura !== $anterior) {
                $posicao = $index + 1;
                $anterior = $assinatura;
            }

            $elegivel = $desafio->isCorrida() || $desafio->individual() ? $row['chegou'] : $row['valor'] > 0;
            $row['posicao'] = $posicao;
            // Na individual, toda escola que bate a própria meta leva os pontos da missão (R-72).
            $row['pontos'] = ! $elegivel ? 0 : ($desafio->individual() ? $desafio->pontos : ($tabela[$posicao - 1] ?? 0));
            $row['progresso'] = $this->progress($desafio, $row['valor'], $max, $row['meta']);
            $final[] = $row;
        }

        if ($desafio->vendedorPontuaUnidade()) {
            $final = $this->unitPointsByBestSeller($desafio, $final);
        }

        return [
            'rows' => $final,
            'terminou_em' => $terminouEm,
            'descartes' => $descartes,
            'sem_vendedor' => $semVendedor,
        ];
    }

    /**
     * Missão geral por vendedor: cada unidade entra com o melhor vendedor dela,
     * e a unidade dele leva os pontos da posição (D-055).
     *
     * @param  list<Linha>  $rows  já ordenadas
     * @return list<Linha>
     */
    private function unitPointsByBestSeller(Desafio $desafio, array $rows): array
    {
        $tabela = Desafio::TABELA_PONTOS[$desafio->pontos] ?? [$desafio->pontos, 0, 0];
        $seen = [];
        $position = 0;
        $previous = null;

        foreach ($rows as $index => $row) {
            $unitId = (int) $row['unidade_id'];
            if (isset($seen[$unitId])) {
                continue;
            }
            $seen[$unitId] = true;

            $signature = [$row['valor'], $row['taxa']];
            if ($signature !== $previous) {
                $position = count($seen);
                $previous = $signature;
            }
            $eligible = $desafio->isCorrida() ? $row['chegou'] : $row['valor'] > 0;
            $rows[$index]['pontos'] = $eligible ? ($tabela[$position - 1] ?? 0) : 0;
        }

        return $rows;
    }

    private function reached(Desafio $desafio, int $valor, ?int $meta): bool
    {
        if ($desafio->individual()) {
            return $meta !== null && $valor >= $meta;
        }

        return $desafio->isCorrida() && $valor >= max(1, (int) $desafio->alvo);
    }

    private function progress(Desafio $desafio, int $valor, int $max, ?int $meta = null): int
    {
        $base = match (true) {
            $desafio->individual() => max(1, (int) $meta),
            $desafio->isCorrida() => max(1, (int) $desafio->alvo),
            default => $max,
        };

        return (int) min(100, round($valor * 100 / $base));
    }
}
