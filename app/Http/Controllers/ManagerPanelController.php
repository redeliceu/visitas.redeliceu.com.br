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
        $data = $request->validate([
            'periodo' => ['nullable', Rule::in([ManagerPanelService::WEEK, ManagerPanelService::MONTH])],
            'data' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'data.before_or_equal' => 'Escolha uma data até hoje.',
        ]);

        return Inertia::render('painel-gestor', [
            'units' => $units->map(fn ($unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
            'selectedUnitId' => $unitId,
            ...$panel->build(
                $user,
                $units,
                $unitId,
                $data['periodo'] ?? ManagerPanelService::WEEK,
                CarbonImmutable::parse($data['data'] ?? now()->toDateString())->startOfDay(),
            ),
        ]);
    }
}
