<?php

namespace App\Http\Controllers;

use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Linhas da Planilha Google que não entraram na última sincronização de cada
 * unidade, com o motivo, para a equipe comercial corrigir antes da próxima.
 */
class PlanilhaPendenciaController extends Controller
{
    public function __construct(private readonly UnitAccess $unitAccess) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $units = $this->unitAccess->availableUnits($user);
        $unitId = $this->unitAccess->selectedUnitId($request, $user, $units);

        $withSheet = Unidade::query()
            ->whereIn('id', $units->pluck('id'))
            ->when($unitId, fn ($query) => $query->whereKey($unitId))
            ->whereNotNull('planilha_google_id')
            ->where('planilha_google_id', '!=', '')
            ->orderBy('nome')
            ->get(['id', 'nome']);

        $latest = PlanilhaSincronizacao::query()
            ->whereIn('id', PlanilhaSincronizacao::query()
                ->selectRaw('MAX(id)')
                ->whereIn('unidade_id', $withSheet->pluck('id'))
                ->groupBy('unidade_id'))
            ->get()
            ->keyBy('unidade_id');

        return Inertia::render('planilha/pendencias', [
            'units' => $units->map(fn (Unidade $unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
            'selectedUnitId' => $unitId,
            'syncs' => $withSheet->map(function (Unidade $unit) use ($latest) {
                $sync = $latest->get($unit->id);

                return [
                    'unidade_id' => $unit->id,
                    'unidade' => $unit->nome,
                    'sincronizacao' => $sync instanceof PlanilhaSincronizacao ? [
                        'executada_em' => $sync->executada_em->toIso8601String(),
                        'situacao' => $sync->situacao,
                        'erro' => $sync->erro,
                        'criadas' => $sync->criadas,
                        'completadas' => $sync->completadas,
                        'linhas' => $sync->linhas_irregulares,
                    ] : null,
                ];
            })->values(),
        ]);
    }
}
