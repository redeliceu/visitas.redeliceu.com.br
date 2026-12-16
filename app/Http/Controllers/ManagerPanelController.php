<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ManagerPanelService;
use App\Support\UnitAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela inicial do gestor de unidade (D-049); o master abre por /painel-gestor.
 */
class ManagerPanelController extends Controller
{
    public function __invoke(Request $request, UnitAccess $unitAccess, ManagerPanelService $panel): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $units = $unitAccess->availableUnits($user);
        $unitId = $unitAccess->selectedUnitId($request, $user, $units);
        // Master vendo a tela como o gestor de uma unidade: só ela, somente leitura.
        $managerView = $user->isMaster() && $request->query('como') === 'gestor';

        if ($managerView) {
            abort_if($unitId === null, 404);
            $units = $units->where('id', $unitId)->values();
        }

        $data = $request->validate([
            'periodo' => ['nullable', Rule::in([ManagerPanelService::WEEK, ManagerPanelService::MONTH])],
            'data' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Período da visão geral; sem ele, o acumulado até hoje.
            'inicio' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fim' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', ...($request->filled('inicio') ? ['after_or_equal:inicio'] : [])],
        ], [
            'data.before_or_equal' => 'Escolha uma data até hoje.',
            'inicio.before_or_equal' => 'Escolha uma data inicial até hoje.',
            'fim.before_or_equal' => 'Escolha uma data final até hoje.',
            'fim.after_or_equal' => 'A data final precisa ser igual ou depois da inicial.',
        ]);

        return Inertia::render('painel-gestor', [
            'units' => $units->map(fn ($unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
            'selectedUnitId' => $unitId,
            'managerView' => $managerView,
            'filters' => ['inicio' => $data['inicio'] ?? null, 'fim' => $data['fim'] ?? null],
            ...$panel->build(
                $user,
                $units,
                $unitId,
                $data['periodo'] ?? ManagerPanelService::WEEK,
                CarbonImmutable::parse($data['data'] ?? now()->toDateString())->startOfDay(),
                $data['inicio'] ?? null,
                $data['fim'] ?? null,
            ),
        ]);
    }
}
