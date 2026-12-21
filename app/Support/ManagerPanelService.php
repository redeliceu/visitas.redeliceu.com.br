<?php

namespace App\Support;

use App\Models\Agendamento;
use App\Models\Campanha;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Painel do gestor de unidade (D-049): meta da campanha, desempenho da equipe
 * e evolução por semana ou mês.
 *
 * As taxas da equipe são por coorte (dos registros do período, quantos
 * avançaram), por isso nunca passam de 100%.
 */
class ManagerPanelService
{
    public const WEEK = 'semana';

    public const MONTH = 'mes';

    private const TREND_BUCKETS = [self::WEEK => 8, self::MONTH => 6];

    /** O tempo de resposta usa pelo menos estes dias corridos (D-051). */
    private const REPLY_SAMPLE_DAYS = 7;

    private const FOLLOW_UP_STATUSES = [LeadStatuses::EM_CONTATO, LeadStatuses::VISITA_AGENDADA];

    public const ENROLLED_VISIT_STATUSES = ['Matriculado', 'Matrícula'];

    public function __construct(
        private readonly CommercialReportService $reportService,
        private readonly AttendanceTimes $attendanceTimes,
        private readonly SheetVisits $sheetVisits,
    ) {}

    /**
     * @param  EloquentCollection<int, Unidade>  $units  unidades que o usuário acessa
     * @return array<string, mixed>
     */
    public function build(User $user, EloquentCollection $units, ?int $unitId, string $view, CarbonImmutable $reference, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::today();
        $visible = $unitId ? $units->where('id', $unitId)->values() : $units;
        $unitIds = array_values(array_map('intval', $visible->modelKeys()));
        $period = $this->period($view, $reference, $today);
        // Semana ou mês recém-começado completa a amostra com os dias anteriores.
        $sampleStart = min(
            $period['inicio'],
            CarbonImmutable::parse($period['ate'])->subDays(self::REPLY_SAMPLE_DAYS - 1)->toDateString(),
        );
        $times = $this->attendanceTimes->forPeriod($unitIds, $sampleStart, $period['ate']);
        $campaigns = $this->campaigns($unitIds, $today);
        $campaignReports = [];

        foreach ($campaigns as $campaign) {
            $campaignReports[(int) $campaign->unidade_id] = $this->campaignResult($user, $campaign, $today);
        }

        // Semana e mês correntes, independentes do período escolhido abaixo.
        $weekStart = $this->start(self::WEEK, $today);
        $monthStart = $this->start(self::MONTH, $today);
        // A lista de unidades da tela não traz as metas.
        $shortGoals = Unidade::query()->whereIn('id', $unitIds)->get(['id', 'meta_semanal', 'meta_mensal'])->keyBy('id');

        return [
            'period' => $period,
            'week' => $this->week($user, $unitId, $unitIds, $weekStart, $today),
            'goals' => array_values($visible->map(fn (Unidade $unit): array => [
                ...$this->goal($unit, $campaigns->get($unit->id), $campaignReports[$unit->id] ?? null, $today),
                'semana' => $this->shortGoal($shortGoals->get($unit->id)?->meta_semanal, $this->volumes($user, $unit->id, $weekStart->toDateString(), $today->toDateString())['sales']),
                'mes' => $this->shortGoal($shortGoals->get($unit->id)?->meta_mensal, $this->volumes($user, $unit->id, $monthStart->toDateString(), $today->toDateString())['sales']),
            ])->all()),
            // Visão geral das unidades: filtro próprio; sem ele, o acumulado histórico.
            'overall' => $this->volumes($user, $unitId, $from ?? '2000-01-01', $to ?? $today->toDateString()),
            'leadSources' => $this->leadSources($unitIds, $from ?? '2000-01-01', $to ?? $today->toDateString()),
            ...$this->conversionGoals($unitIds),
            'totals' => [
                'current' => $this->volumes($user, $unitId, $period['inicio'], $period['ate']),
                'previous' => $this->volumes($user, $unitId, $period['anterior_inicio'], $period['anterior_fim']),
            ],
            ...$this->team($user, $unitId, $unitIds, $period, $campaigns, $campaignReports, $today, $times['vendedores']),
            'times' => [
                'total' => $times['total'],
                'atendimentos' => $times['atendimentos'],
                'atualizado_em' => $times['atualizado_em'],
                'desde' => $sampleStart,
                'ate' => $period['ate'],
            ],
            'trend' => $this->trend($user, $unitId, $view, CarbonImmutable::parse($period['inicio']), $today),
        ];
    }

    /**
     * Agendamentos desta semana (sem os cancelados) e matrículas da anterior.
     *
     * @param  list<int>  $unitIds
     * @return array{inicio: string, fim: string, agendamentos: int, por_vir: int, anterior_inicio: string, anterior_fim: string, matriculas_anteriores: int, matriculas_na_semana: int, rematriculas_na_semana: int|null}
     */
    private function week(User $user, ?int $unitId, array $unitIds, CarbonImmutable $start, CarbonImmutable $today): array
    {
        $end = $this->end(self::WEEK, $start);
        $previousStart = $this->shift(self::WEEK, $start, -1);
        $previousEnd = $this->end(self::WEEK, $previousStart);
        $appointments = $this->inPeriod(Agendamento::query(), $unitIds, $start->toDateString(), $end->toDateString())
            ->where('status', '!=', 'Cancelado');

        $previous = $this->volumes($user, $unitId, $previousStart->toDateString(), $previousEnd->toDateString());
        $current = $this->volumes($user, $unitId, $start->toDateString(), $today->toDateString());

        return [
            'inicio' => $start->toDateString(),
            'fim' => $end->toDateString(),
            'agendamentos' => (clone $appointments)->count(),
            'por_vir' => (clone $appointments)->where('status', 'Agendado')->whereDate('data', '>=', $today->toDateString())->count(),
            'anterior_inicio' => $previousStart->toDateString(),
            'anterior_fim' => $previousEnd->toDateString(),
            'matriculas_anteriores' => $previous['sales'],
            'matriculas_na_semana' => $current['sales'],
            'rematriculas_na_semana' => $current['rematriculas'],
        ];
    }

    /**
     * Meta semanal ou mensal da escola (D-044) contra as matrículas feitas.
     *
     * @return array{meta: int|null, realizado: int, faltam: int|null}
     */
    private function shortGoal(?int $goal, int $sales): array
    {
        $goal = $goal > 0 ? $goal : null;

        return ['meta' => $goal, 'realizado' => $sales, 'faltam' => $goal === null ? null : max(0, $goal - $sales)];
    }

    /**
     * Período escolhido e o mesmo trecho do período anterior, para comparar
     * uma semana ou mês em andamento sem vantagem para o que já fechou.
     *
     * @return array{tipo: string, inicio: string, fim: string, ate: string, parcial: bool, anterior_inicio: string, anterior_fim: string, nav_anterior: string, nav_proximo: string|null}
     */
    private function period(string $view, CarbonImmutable $reference, CarbonImmutable $today): array
    {
        $start = $this->start($view, $reference);
        $end = $this->end($view, $start);
        $until = $end->min($today);
        $previousStart = $this->shift($view, $start, -1);
        $previousEnd = $this->end($view, $previousStart);
        $partial = $until->lessThan($end);
        $previousUntil = $partial
            ? $previousStart->addDays((int) $start->diffInDays($until))->min($previousEnd)
            : $previousEnd;
        $next = $this->shift($view, $start, 1);

        return [
            'tipo' => $view,
            'inicio' => $start->toDateString(),
            'fim' => $end->toDateString(),
            'ate' => $until->toDateString(),
            'parcial' => $partial,
            'anterior_inicio' => $previousStart->toDateString(),
            'anterior_fim' => $previousUntil->toDateString(),
            'nav_anterior' => $previousStart->toDateString(),
            'nav_proximo' => $next->lessThanOrEqualTo($today) ? $next->toDateString() : null,
        ];
    }

    private function start(string $view, CarbonImmutable $date): CarbonImmutable
    {
        return $view === self::MONTH
            ? $date->startOfMonth()
            : $date->startOfWeek(CarbonImmutable::MONDAY);
    }

    private function end(string $view, CarbonImmutable $start): CarbonImmutable
    {
        return ($view === self::MONTH ? $start->endOfMonth() : $start->addDays(6))->startOfDay();
    }

    private function shift(string $view, CarbonImmutable $start, int $steps): CarbonImmutable
    {
        return $view === self::MONTH ? $start->addMonthsNoOverflow($steps) : $start->addWeeks($steps);
    }

    /**
     * @return array{leads: int, appointments: int, visits: int, sales: int, rematriculas: int|null}
     */
    private function volumes(User $user, ?int $unitId, string $start, string $end): array
    {
        $report = $this->reportService->build($user, $unitId, $start, $end);
        $all = $report['all'];

        return [
            'leads' => (int) $all['leads'],
            'appointments' => (int) $all['appointments'],
            'visits' => $this->visitCount($report['byUnit'], $start, $end),
            'sales' => (int) $all['sales'],
            'rematriculas' => $all['rematriculas'] === null ? null : (int) $all['rematriculas'],
        ];
    }

    /**
     * Visitas pela "Data Visita" da planilha nas unidades com planilha (D-069);
     * nas demais, as do sistema, como no relatório. O relatório e o dashboard
     * continuam com a contagem do sistema.
     *
     * @param  array<int, array{unit_id: int, visits: int}>  $byUnit
     */
    private function visitCount(array $byUnit, string $start, string $end): int
    {
        $unitIds = array_map('intval', array_column($byUnit, 'unit_id'));
        $sheetUnits = $this->sheetVisits->sheetUnitIds($unitIds);
        $system = array_sum(array_map(
            fn (array $row): int => in_array((int) $row['unit_id'], $sheetUnits, true) ? 0 : (int) $row['visits'],
            $byUnit,
        ));

        return $system + $this->sheetVisits->visits($sheetUnits, $start, $end)->count();
    }

    /**
     * De onde vêm os leads do funil geral. Os sem data de contato não entram
     * na contagem e são informados à parte.
     *
     * @param  list<int>  $unitIds
     * @return array{origens: list<array{origem: string, total: int}>, sem_data: int}
     */
    private function leadSources(array $unitIds, string $start, string $end): array
    {
        $origins = $this->inPeriod(Lead::query(), $unitIds, $start, $end)
            ->toBase()
            ->selectRaw('origem, COUNT(*) as total')
            ->groupBy('origem')
            ->orderByDesc('total')
            ->get()
            ->map(fn (object $row): array => ['origem' => (string) $row->origem, 'total' => (int) $row->total])
            ->all();

        return [
            'origens' => array_values($origins),
            'sem_data' => Lead::query()->whereIn('unidade_id', $unitIds)->whereNull('data')->count(),
        ];
    }

    /**
     * Meta de conversão de cada etapa para as unidades em tela. Se elas têm
     * metas diferentes, não há uma só para comparar e o funil fica sem meta.
     *
     * @param  list<int>  $unitIds
     * @return array{conversionGoals: array<string, float|null>, conversionGoalsDiffer: bool}
     */
    private function conversionGoals(array $unitIds): array
    {
        $units = Unidade::query()
            ->whereIn('id', $unitIds)
            ->get(['id', ...array_values(Unidade::CONVERSION_GOALS)]);
        $goals = [];
        $differ = false;

        foreach (Unidade::CONVERSION_GOALS as $stage => $column) {
            $values = $units->map(fn (Unidade $unit): ?float => $unit->conversionGoals()[$stage])->unique();
            $differ = $differ || $values->count() > 1;
            $goals[$stage] = $values->count() === 1 ? $values->first() : null;
        }

        return ['conversionGoals' => $goals, 'conversionGoalsDiffer' => $differ];
    }

    /**
     * Campanha de cada unidade: a que está em vigor ou, sem ela, a mais recente.
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, Campanha>
     */
    private function campaigns(array $unitIds, CarbonImmutable $today): Collection
    {
        $date = $today->toDateString();

        return Campanha::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereNotNull('inicio')
            ->whereNotNull('fim')
            ->with('metasVendedores')
            ->orderByDesc('inicio')
            ->get()
            ->sortByDesc(fn (Campanha $campaign): int => $campaign->inicio?->toDateString() <= $date
                && $campaign->fim?->toDateString() >= $date ? 1 : 0)
            ->unique('unidade_id')
            ->keyBy('unidade_id');
    }

    /**
     * Matrículas e visitas da campanha até hoje, na unidade e por vendedor.
     *
     * @return array{sales: int, visits: int, sellers: array<int, int>}
     */
    private function campaignResult(User $user, Campanha $campaign, CarbonImmutable $today): array
    {
        $result = ['sales' => 0, 'visits' => 0, 'sellers' => []];
        $start = (string) $campaign->inicio?->toDateString();
        $end = min((string) $campaign->fim?->toDateString(), $today->toDateString());

        if ($start > $end) {
            return $result;
        }

        $report = $this->reportService->build($user, $campaign->unidade_id, $start, $end);
        $result['sales'] = (int) $report['all']['sales'];
        $result['visits'] = $this->visitCount($report['byUnit'], $start, $end);

        foreach ($report['bySeller'] as $row) {
            $result['sellers'][$row['seller_id']] = $row['sales'];
        }

        return $result;
    }

    /**
     * @param  array{sales: int, visits: int, sellers: array<int, int>}|null  $result
     * @return array<string, mixed>
     */
    private function goal(Unidade $unit, ?Campanha $campaign, ?array $result, CarbonImmutable $today): array
    {
        $base = ['unidade_id' => $unit->id, 'unidade' => $unit->nome];

        if ($campaign === null || $campaign->inicio === null || $campaign->fim === null) {
            return [...$base, 'campanha' => null];
        }

        $start = CarbonImmutable::parse($campaign->inicio->toDateString());
        $end = CarbonImmutable::parse($campaign->fim->toDateString());
        $meta = (int) $campaign->meta > 0 ? (int) $campaign->meta : null;
        $sales = $result['sales'] ?? 0;
        $visits = $result['visits'] ?? 0;
        $periodDays = (int) $start->diffInDays($end) + 1;
        $elapsed = $today->lessThan($start) ? 0 : min($periodDays, (int) $start->diffInDays($today) + 1);
        $daysLeft = $today->greaterThan($end) ? 0 : (int) $today->max($start)->diffInDays($end) + 1;
        $remaining = $meta === null ? null : max(0, $meta - $sales);
        $expected = $meta === null || $elapsed === 0 ? null : (int) ceil($meta * $elapsed / $periodDays);
        $weekly = $remaining === null || $daysLeft === 0
            ? null
            : (int) ceil($remaining / max(1, $daysLeft / 7));
        // Visitas por semana para chegar lá, na conversão atual da campanha.
        $rate = $visits > 0 ? min(1, $sales / $visits) : 0;

        return [
            ...$base,
            'campanha' => [
                'inicio' => $start->toDateString(),
                'fim' => $end->toDateString(),
                'meta' => $meta,
                'realizado' => $sales,
                'faltam' => $remaining,
                'progresso' => GoalProgress::percent($sales, $meta),
                'esperado' => $expected,
                'diferenca' => $expected === null ? null : $sales - $expected,
                'projecao' => $elapsed === 0 ? null : (int) round($sales / $elapsed * $periodDays),
                'dias_restantes' => $daysLeft,
                'matriculas_por_semana' => $weekly,
                'visitas_por_semana' => $weekly === null || $rate <= 0 ? null : (int) ceil($weekly / $rate),
            ],
        ];
    }

    /**
     * @param  list<int>  $unitIds
     * @return EloquentCollection<int, Lead>
     */
    private function overdueReturns(array $unitIds, CarbonImmutable $today): EloquentCollection
    {
        return Lead::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereIn('status_id', LeadStatus::query()->whereIn('nome', self::FOLLOW_UP_STATUSES)->select('id'))
            ->whereNotNull('retorno_data')
            ->whereDate('retorno_data', '<', $today->toDateString())
            ->get(['id', 'vendedor_id']);
    }

    /**
     * @param  list<int>  $unitIds
     * @param  array{inicio: string, ate: string}  $period
     * @param  Collection<int, Campanha>  $campaigns
     * @param  array<int, array{sales: int, visits: int, sellers: array<int, int>}>  $campaignReports
     * @param  array<int, array{segundos: int|null, total: int}>  $sellerTimes
     * @return array{team: list<array<string, mixed>>, teamTotal: array<string, mixed>, unassigned: array{leads: int, appointments: int, visits: int}}
     */
    private function team(User $user, ?int $unitId, array $unitIds, array $period, Collection $campaigns, array $campaignReports, CarbonImmutable $today, array $sellerTimes): array
    {
        [$start, $end] = [$period['inicio'], $period['ate']];
        $leads = $this->inPeriod(Lead::query(), $unitIds, $start, $end)->get(['id', 'vendedor_id']);
        $appointments = $this->inPeriod(Agendamento::query(), $unitIds, $start, $end)
            ->get(['id', 'vendedor_id', 'visita_id', 'status']);
        $sheetUnits = $this->sheetVisits->sheetUnitIds($unitIds);
        $systemVisits = $this->inPeriod(Visita::query(), array_values(array_diff($unitIds, $sheetUnits)), $start, $end)
            ->with(['matriculaAtiva:id,visita_id', 'lead:id,vendedor_id,status_id'])
            ->get(['id', 'lead_id', 'vendedor_id', 'status']);
        $scheduledLeads = Agendamento::query()
            ->whereIn('lead_id', $leads->modelKeys())
            ->where('status', '!=', 'Cancelado')
            ->pluck('lead_id')
            ->flip();
        $enrolledStatus = LeadStatus::query()->where('nome', 'Matriculado')->value('id');
        $overdue = $this->overdueReturns($unitIds, $today)->countBy(fn (Lead $lead): int => (int) $lead->vendedor_id);
        $sales = collect($this->reportService->build($user, $unitId, $start, $end)['bySeller'])->keyBy('seller_id');

        $enrolled = fn (Visita $visit): bool => in_array($visit->status, self::ENROLLED_VISIT_STATUSES, true)
            || $visit->matriculaAtiva !== null
            || ($enrolledStatus !== null && (int) $visit->lead?->status_id === (int) $enrolledStatus);
        // Visitas pela "Data Visita" da planilha, com a atendente da linha (D-069);
        // nas unidades sem planilha, as do sistema.
        $visits = $systemVisits
            ->map(fn (Visita $visit): array => [
                'vendedor_id' => (int) ($visit->vendedor_id ?? $visit->lead?->vendedor_id),
                'matriculado' => $enrolled($visit),
            ])
            ->toBase()
            ->concat($this->sheetVisits->withSystemEnrollments($this->sheetVisits->visits($sheetUnits, $start, $end))
                ->map(fn (array $visit): array => ['vendedor_id' => (int) $visit['vendedor_id'], 'matriculado' => $visit['matriculado']]))
            ->values();

        // Taxas de um conjunto de registros: [avançaram, total].
        $rates = function (Collection $leadSet, Collection $appointmentSet, Collection $visitSet) use ($scheduledLeads): array {
            $due = $appointmentSet->where('status', '!=', 'Cancelado');

            return [
                'agendou' => [
                    'feitos' => $leadSet->filter(fn (Lead $lead): bool => $scheduledLeads->has($lead->id))->count(),
                    'total' => $leadSet->count(),
                ],
                'compareceu' => [
                    'feitos' => $due->filter(fn (Agendamento $item): bool => $item->status === 'Compareceu' || $item->visita_id !== null)->count(),
                    'total' => $due->count(),
                ],
                'matriculou' => [
                    'feitos' => $visitSet->where('matriculado', true)->count(),
                    'total' => $visitSet->count(),
                ],
            ];
        };

        $rows = [];
        $sellers = Vendedor::query()
            ->whereIn('unidade_id', $unitIds)
            ->with('unidade:id,nome')
            ->orderBy('nome')
            ->get();

        foreach ($sellers as $seller) {
            $leadSet = $leads->where('vendedor_id', $seller->id)->values();
            $appointmentSet = $appointments->where('vendedor_id', $seller->id)->values();
            $visitSet = $visits->where('vendedor_id', $seller->id)->values();
            $sold = (int) ($sales->get($seller->id)['sales'] ?? 0);

            // Vendedor desativado só aparece se teve movimento no período.
            if (! $seller->ativo && $leadSet->isEmpty() && $appointmentSet->isEmpty() && $visitSet->isEmpty() && $sold === 0
                && ! isset($sellerTimes[$seller->id])) {
                continue;
            }

            $goal = $campaigns->get($seller->unidade_id)?->metasVendedores->firstWhere('vendedor_id', $seller->id)?->meta;
            $campaignSales = $campaignReports[$seller->unidade_id]['sellers'][$seller->id] ?? 0;

            $rows[] = [
                'id' => $seller->id,
                'nome' => $seller->nome,
                'unidade' => $seller->unidade->nome,
                'ativo' => (bool) $seller->ativo,
                'leads' => $leadSet->count(),
                'appointments' => $appointmentSet->count(),
                'visits' => $visitSet->count(),
                'sales' => $sold,
                ...$rates($leadSet, $appointmentSet, $visitSet),
                'retornos_atrasados' => (int) $overdue->get($seller->id, 0),
                'meta' => (int) $goal > 0 ? (int) $goal : null,
                'meta_realizado' => $campaignSales,
                'progresso' => GoalProgress::percent($campaignSales, $goal),
                'resposta' => $sellerTimes[$seller->id] ?? null,
            ];
        }

        // Agrupa por unidade, mantendo a ordem alfabética dentro dela.
        $rows = array_values(collect($rows)->sortBy([['unidade', 'asc'], ['nome', 'asc']])->all());

        return [
            'team' => $rows,
            'teamTotal' => $rates($leads, $appointments, $visits),
            'unassigned' => [
                'leads' => $leads->whereNull('vendedor_id')->count(),
                'appointments' => $appointments->whereNull('vendedor_id')->count(),
                'visits' => $visits->where('vendedor_id', 0)->count(),
            ],
        ];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $unitIds
     * @return Builder<TModel>
     */
    private function inPeriod(Builder $query, array $unitIds, string $start, string $end): Builder
    {
        return $query
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $start)
            ->whereDate('data', '<=', $end);
    }

    /**
     * @return list<array{inicio: string, fim: string, parcial: bool, leads: int, appointments: int, visits: int, sales: int, rematriculas: int|null}>
     */
    private function trend(User $user, ?int $unitId, string $view, CarbonImmutable $selected, CarbonImmutable $today): array
    {
        $buckets = [];

        for ($step = self::TREND_BUCKETS[$view] - 1; $step >= 0; $step--) {
            $start = $this->shift($view, $selected, -$step);
            $end = $this->end($view, $start);
            $buckets[] = [
                'inicio' => $start->toDateString(),
                'fim' => $end->toDateString(),
                'parcial' => $end->greaterThan($today),
                ...$this->volumes($user, $unitId, $start->toDateString(), $end->min($today)->toDateString()),
            ];
        }

        return $buckets;
    }
}
