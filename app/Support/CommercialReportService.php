<?php

namespace App\Support;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\Turma;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\Sponte\SponteEnrollments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CommercialReportService
{
    public function __construct(
        private readonly UnitAccess $unitAccess,
        private readonly SellerScope $sellerScope,
        private readonly SponteEnrollments $sponteEnrollments,
    ) {}

    /**
     * @return array{
     *     all: array<string, int|string|null>,
     *     byUnit: array<int, array{label: string, unit_id: int, seller_id: int, leads: int, appointments: int, visits: int, sales: int, rematriculas: int|null}>,
     *     bySeller: array<int, array{label: string, unit_id: int, seller_id: int, leads: int, appointments: int, visits: int, sales: int, rematriculas: int|null}>,
     *     units: \Illuminate\Database\Eloquent\Collection<int, Unidade>,
     *     sellers: \Illuminate\Database\Eloquent\Collection<int, Vendedor>
     * }
     */
    public function build(
        User $user,
        ?int $unitId,
        string $start,
        string $end,
        ?int $sellerId = null,
    ): array {
        $units = $this->unitAccess->availableUnits($user)
            ->when($unitId, fn (Collection $collection) => $collection->where('id', $unitId)->values());
        $unitIds = $units->modelKeys();
        // Sellers only see their own numbers (D-025); the unit queue is not theirs yet.
        $ownSellerIds = $this->sellerScope->applies($user) ? $this->sellerScope->sellerIds($user) : null;
        $leads = $this->unitAccess->scope(Lead::query(), $user)
            ->when($ownSellerIds !== null, fn (Builder $query) => $query->whereIn('vendedor_id', $ownSellerIds))
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $start)
            ->whereDate('data', '<=', $end)
            ->when($sellerId, fn (Builder $query) => $query->where('vendedor_id', $sellerId))
            ->get(['id', 'unidade_id', 'vendedor_id']);
        $appointments = $this->unitAccess->scope(Agendamento::query(), $user)
            ->when($ownSellerIds !== null, fn (Builder $query) => $query->whereIn('vendedor_id', $ownSellerIds))
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $start)
            ->whereDate('data', '<=', $end)
            ->when($sellerId, fn (Builder $query) => $query->where('vendedor_id', $sellerId))
            ->get(['id', 'unidade_id', 'vendedor_id']);
        $visits = $this->unitAccess->scope(Visita::query(), $user)
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $start)
            ->whereDate('data', '<=', $end)
            ->with(['matriculaAtiva:id,visita_id', 'lead:id,vendedor_id'])
            ->get(['id', 'unidade_id', 'lead_id', 'vendedor_id', 'status'])
            ->when($ownSellerIds !== null, fn ($collection) => $collection->filter(
                fn (Visita $visit): bool => in_array((int) ($visit->vendedor_id ?? $visit->lead?->vendedor_id), $ownSellerIds, true),
            ));

        $salesVisits = $visits->filter(fn (Visita $visit) => in_array($visit->status, [
            'Matriculado',
            'Matrícula',
        ], true) || $visit->matriculaAtiva !== null);
        $linkedLeadIds = $salesVisits->pluck('lead_id')->filter()->unique()->all();
        $historicalSales = $this->unitAccess->scope(Lead::query(), $user)
            ->when($ownSellerIds !== null, fn (Builder $query) => $query->whereIn('vendedor_id', $ownSellerIds))
            ->whereIn('unidade_id', $unitIds)
            ->whereHas('status', fn (Builder $query) => $query->where('nome', 'Matriculado'))
            // Rematrícula e quem já é aluno não contam como venda (D-066).
            ->whereNull('tipo_matricula')
            ->where(function (Builder $query) use ($start, $end): void {
                $query->where(function (Builder $dated) use ($start, $end): void {
                    $dated->whereNotNull('data_matricula')
                        ->whereDate('data_matricula', '>=', $start)
                        ->whereDate('data_matricula', '<=', $end);
                })->orWhere(function (Builder $undated) use ($start, $end): void {
                    $undated->whereNull('data_matricula')
                        ->whereDate('data', '>=', $start)
                        ->whereDate('data', '<=', $end);
                });
            })
            ->when($linkedLeadIds, fn (Builder $query) => $query->whereNotIn('id', $linkedLeadIds))
            ->when($sellerId, fn (Builder $query) => $query->where('vendedor_id', $sellerId))
            ->get(['id', 'unidade_id', 'vendedor_id'])
            ->map(fn (Lead $lead): array => [
                'unidade_id' => $lead->unidade_id,
                'vendedor_id' => $lead->vendedor_id,
            ]);

        $sales = $salesVisits
            ->map(fn (Visita $visit): array => [
                'unidade_id' => $visit->unidade_id,
                'vendedor_id' => $visit->vendedor_id ?? $visit->lead?->vendedor_id,
            ])
            ->concat($historicalSales);

        if ($sellerId !== null) {
            $sales = $sales->filter(fn (array $sale) => (int) $sale['vendedor_id'] === $sellerId);
        }

        // D-053: por unidade, a quantidade vem do Sponte. Por vendedor continua
        // a contagem do sistema, porque o Sponte não diz quem vendeu.
        $sponte = $sellerId === null && $ownSellerIds === null
            ? $this->sponteEnrollments->byUnit($unitIds, $start, $end)
            : [];

        $row = function (string $label, ?int $targetUnitId = null, ?int $targetSellerId = null) use (
            $sponte,
            $leads,
            $appointments,
            $visits,
            $sales,
        ): array {
            $matches = fn ($record): bool => ($targetUnitId === null || (int) $record->unidade_id === $targetUnitId)
                && ($targetSellerId === null || (int) $record->vendedor_id === $targetSellerId);
            $matchSale = fn (array $sale): bool => ($targetUnitId === null || (int) $sale['unidade_id'] === $targetUnitId)
                && ($targetSellerId === null || (int) $sale['vendedor_id'] === $targetSellerId);

            $fromSponte = $targetSellerId === null
                ? array_filter($sponte, fn (int $id): bool => $targetUnitId === null || $id === $targetUnitId, ARRAY_FILTER_USE_KEY)
                : [];
            $systemSales = $sales->filter($matchSale)
                ->reject(fn (array $sale): bool => isset($fromSponte[(int) $sale['unidade_id']]));

            return [
                'label' => $label,
                'unit_id' => $targetUnitId ?? 0,
                'seller_id' => $targetSellerId ?? 0,
                'leads' => $leads->filter($matches)->count(),
                'appointments' => $appointments->filter($matches)->count(),
                'visits' => $visits->filter($matches)->count(),
                'sales' => $systemSales->count() + array_sum(array_column($fromSponte, 'matriculas')),
                'rematriculas' => $fromSponte === [] ? null : array_sum(array_column($fromSponte, 'rematriculas')),
            ];
        };

        $sellers = Vendedor::query()
            ->whereIn('unidade_id', $unitIds)
            ->when($ownSellerIds !== null, fn (Builder $query) => $query->whereIn('id', $ownSellerIds))
            ->with('unidade:id,nome')
            ->orderBy('nome')
            ->get();

        $selectedUnit = $units->first();

        return [
            'all' => $row($unitId && $selectedUnit instanceof Unidade ? $selectedUnit->nome : 'Geral', $unitId),
            'byUnit' => $units->map(fn (Unidade $unit): array => $row($unit->nome, $unit->id))->values()->all(),
            'bySeller' => $sellers
                ->when($sellerId, fn (Collection $collection) => $collection
                    ->where('id', $sellerId))
                ->map(fn (Vendedor $seller): array => $row(
                    $seller->nome.' • '.$seller->unidade->nome,
                    $seller->unidade_id,
                    $seller->id,
                ))
                ->values()
                ->all(),
            'units' => $units,
            'sellers' => $sellers,
        ];
    }

    /**
     * Return the records counted as sales for one seller, including historical
     * matriculated leads that do not have a linked visit or enrollment row.
     *
     * @return array<int, array{
     *     id: string,
     *     lead_id: int|null,
     *     data: string|null,
     *     aluno: string|null,
     *     responsavel: string|null,
     *     status: string
     * }>
     */
    public function sellerSales(
        User $user,
        int $unitId,
        int $sellerId,
        string $start,
        string $end,
    ): array {
        $visits = $this->unitAccess->scope(Visita::query(), $user)
            ->where('unidade_id', $unitId)
            ->whereDate('data', '>=', $start)
            ->whereDate('data', '<=', $end)
            ->with([
                'matriculaAtiva:id,visita_id,status',
                'lead:id,vendedor_id,aluno,responsavel',
            ])
            ->orderBy('id')
            ->get(['id', 'lead_id', 'vendedor_id', 'data', 'aluno', 'responsavel', 'status'])
            ->filter(fn (Visita $visit): bool => in_array($visit->status, [
                'Matriculado',
                'Matrícula',
            ], true) || $visit->matriculaAtiva !== null);
        $linkedLeadIds = $visits->pluck('lead_id')->filter()->unique()->all();
        $sales = $visits
            ->filter(fn (Visita $visit): bool => (int) ($visit->vendedor_id ?? $visit->lead?->vendedor_id) === $sellerId)
            ->map(fn (Visita $visit): array => [
                'id' => 'visita-'.$visit->id,
                'lead_id' => $visit->lead_id ?? $visit->lead?->id,
                'data' => (string) $visit->data,
                'aluno' => $visit->aluno ?? $visit->lead?->aluno,
                'responsavel' => $visit->responsavel ?? $visit->lead?->responsavel,
                'status' => $visit->matriculaAtiva->status ?? $visit->status,
            ]);

        $historicalSales = $this->unitAccess->scope(Lead::query(), $user)
            ->where('unidade_id', $unitId)
            ->where('vendedor_id', $sellerId)
            ->whereHas('status', fn (Builder $query) => $query->where('nome', 'Matriculado'))
            // Rematrícula e quem já é aluno não contam como venda (D-066).
            ->whereNull('tipo_matricula')
            ->where(function (Builder $query) use ($start, $end): void {
                $query->where(function (Builder $dated) use ($start, $end): void {
                    $dated->whereNotNull('data_matricula')
                        ->whereDate('data_matricula', '>=', $start)
                        ->whereDate('data_matricula', '<=', $end);
                })->orWhere(function (Builder $undated) use ($start, $end): void {
                    $undated->whereNull('data_matricula')
                        ->whereDate('data', '>=', $start)
                        ->whereDate('data', '<=', $end);
                });
            })
            ->when($linkedLeadIds, fn (Builder $query) => $query->whereNotIn('id', $linkedLeadIds))
            ->orderByDesc('data_matricula')
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->get(['id', 'data', 'data_matricula', 'aluno', 'responsavel'])
            ->map(fn (Lead $lead): array => [
                'id' => 'lead-'.$lead->id,
                'lead_id' => $lead->id,
                'data' => (string) ($lead->data_matricula ?? $lead->data),
                'aluno' => $lead->aluno,
                'responsavel' => $lead->responsavel,
                'status' => 'Matriculado',
            ]);

        return $sales
            ->concat($historicalSales)
            ->sortByDesc('data')
            ->values()
            ->all();
    }

    /**
     * @return array{classes: int, capacity: int, occupied: int}
     */
    public function classSummary(User $user, ?int $unitId): array
    {
        $classes = $this->unitAccess->scope(Turma::query(), $user)
            ->when($unitId, fn (Builder $query) => $query->where('unidade_id', $unitId))
            ->withCount([
                'matriculas as active_matriculas_count' => fn (Builder $query) => $query
                    ->where('status', 'Ativa'),
            ])
            ->get(['id', 'capacidade']);

        return [
            'classes' => $classes->count(),
            'capacity' => $classes->sum('capacidade'),
            'occupied' => $classes->sum('active_matriculas_count'),
        ];
    }
}
