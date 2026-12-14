<?php

namespace App\Http\Controllers;

use App\Models\Campanha;
use App\Models\Unidade;
use App\Models\User;
use App\Support\CommercialReportService;
use App\Support\GoalProgress;
use App\Support\SellerPanelService;
use App\Support\SellerScope;
use App\Support\UnitAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        UnitAccess $unitAccess,
        CommercialReportService $reportService,
        SellerScope $sellerScope,
        SellerPanelService $sellerPanel,
    ): Response {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        // D-049: o gestor tem painel próprio como tela inicial.
        if ($user->role === User::ROLE_GESTOR) {
            return app()->call(ManagerPanelController::class, ['request' => $request]);
        }

        $units = $unitAccess->availableUnits($user);
        $unitId = $unitAccess->selectedUnitId($request, $user, $units);

        if ($sellerScope->applies($user)) {
            return Inertia::render('painel-vendedor', [
                'units' => $units->map(fn ($unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
                'selectedUnitId' => $unitId,
                ...$sellerPanel->build($user, $unitId),
            ]);
        }
        // Filtro de período dos indicadores; sem ele, o acumulado até hoje.
        $period = $request->validate([
            'inicio' => ['nullable', 'date_format:Y-m-d'],
            'fim' => ['nullable', 'date_format:Y-m-d', ...($request->filled('inicio') ? ['after_or_equal:inicio'] : [])],
        ], [
            'fim.after_or_equal' => 'A data final precisa ser igual ou depois da inicial.',
        ]);
        $start = $period['inicio'] ?? null;
        $end = $period['fim'] ?? null;
        $today = now()->toDateString();
        $report = $reportService->build($user, $unitId, $start ?? '2000-01-01', $end ?? $today);
        $campaigns = $unitAccess->scope(Campanha::query(), $user)
            ->whereIn('unidade_id', $units->modelKeys())
            ->when($unitId, fn ($query) => $query->where('unidade_id', $unitId))
            ->with(['unidade:id,nome', 'metasVendedores.vendedor:id,nome'])
            ->orderBy('inicio')
            ->get()
            ->map(function (Campanha $campaign) use ($reportService, $user, $today, $start, $end): array {
                [$filterStart, $filterEnd] = [$start, $end];
                $numbers = GoalProgress::showsNumbers($user);
                $start = $campaign->inicio?->toDateString();
                $end = min($campaign->fim?->toDateString() ?? $today, $today);
                $summary = $start && $start <= $end
                    ? $reportService->build($user, $campaign->unidade_id, $start, $end)['all']
                    : ['leads' => 0, 'appointments' => 0, 'visits' => 0, 'sales' => 0];
                // O ritmo segue o filtro de datas: vendas e esperado só no trecho
                // filtrado da campanha. Sem filtro, do início da campanha até hoje.
                $expectedSales = null;
                $paceDifference = null;
                $paceStatus = null;
                $paceSales = null;
                $paceStart = null;
                $paceEnd = null;

                if ($campaign->meta !== null && $campaign->meta > 0 && $campaign->inicio && $campaign->fim) {
                    $campaignStart = $campaign->inicio->toDateString();
                    $paceStart = max($campaignStart, $filterStart ?? $campaignStart);
                    $paceEnd = min($end, $filterEnd ?? $end);

                    if ($today < $campaignStart) {
                        $expectedSales = 0;
                        $paceStatus = 'not_started';
                    } elseif ($paceStart > $paceEnd) {
                        $paceStatus = 'outside';
                    } else {
                        $periodDays = $campaign->inicio->diffInDays($campaign->fim) + 1;
                        $windowDays = CarbonImmutable::parse($paceStart)->diffInDays(CarbonImmutable::parse($paceEnd)) + 1;
                        $expectedSales = (int) ceil($campaign->meta * $windowDays / $periodDays);
                        $paceSales = $paceStart === $campaignStart && $paceEnd === $end
                            ? (int) $summary['sales']
                            : (int) $reportService->build($user, $campaign->unidade_id, $paceStart, $paceEnd)['all']['sales'];
                        $paceDifference = $paceSales - $expectedSales;
                        $paceStatus = $paceDifference >= 0 ? 'on_track' : 'behind';
                    }
                }

                return [
                    'id' => $campaign->id,
                    'unidade_id' => $campaign->unidade_id,
                    'unidade' => $campaign->unidade,
                    'inicio' => $campaign->inicio?->toDateString(),
                    'fim' => $campaign->fim?->toDateString(),
                    'meta' => $numbers ? $campaign->meta : null,
                    'has_goal' => (int) $campaign->meta > 0,
                    'progresso' => GoalProgress::percent((int) $summary['sales'], $campaign->meta),
                    'sales' => $numbers ? $summary['sales'] : null,
                    'leads' => $summary['leads'],
                    'appointments' => $summary['appointments'],
                    'visits' => $summary['visits'],
                    'expected_sales' => $numbers ? $expectedSales : null,
                    'pace_difference' => $numbers ? $paceDifference : null,
                    'pace_status' => $paceStatus,
                    'pace_sales' => $numbers ? $paceSales : null,
                    'pace_inicio' => $paceSales === null ? null : $paceStart,
                    'pace_fim' => $paceSales === null ? null : $paceEnd,
                ];
            });

        return Inertia::render('home', [
            'units' => $units->map(fn ($unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
            'selectedUnitId' => $unitId,
            'filters' => ['inicio' => $start, 'fim' => $end],
            'metrics' => $report['all'],
            'unitRows' => $report['byUnit'],
            'sheetEnrollments' => Unidade::enrollmentsOnSheet($units->modelKeys(), $start, $end ?? $today),
            'campaigns' => $campaigns,
        ]);
    }
}
