<?php

namespace App\Http\Controllers;

use App\Console\Commands\ImportSchoolSpreadsheets;
use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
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
            'canSync' => in_array($user->role, [User::ROLE_MASTER, User::ROLE_GESTOR], true),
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

    /**
     * "Sincronizar agora": lê a planilha da unidade na hora, como a rodada
     * completa do agendamento. A planilha continua mandando (D-054).
     */
    public function sync(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $data = $request->validate(['unidade_id' => ['required', 'integer']]);
        abort_unless($this->unitAccess->availableUnits($user)->contains('id', (int) $data['unidade_id']), 404);
        $unit = Unidade::query()->findOrFail((int) $data['unidade_id']);
        abort_unless(filled($unit->planilha_google_id), 404);

        set_time_limit(180);
        $exitCode = Artisan::call('planilhas:importar-leads', ['--unidade' => $unit->id]);

        return match ($exitCode) {
            ImportSchoolSpreadsheets::BUSY => back()->with('warning', "A planilha de {$unit->nome} já está sendo sincronizada. Aguarde um instante."),
            0 => back()->with('success', "Planilha de {$unit->nome} sincronizada."),
            default => back()->with('warning', "A sincronização de {$unit->nome} encontrou um problema; veja o motivo abaixo."),
        };
    }
}
