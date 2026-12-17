<?php

namespace App\Http\Controllers;

use App\Console\Commands\ImportSchoolSpreadsheets;
use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Models\User;
use App\Support\SheetPendingPdf;
use App\Support\UnitAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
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

        [$withSheet, $latest] = $this->latestSyncs($units, $unitId);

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
     * PDF com as linhas pendentes para encaminhar a quem corrige a planilha:
     * uma unidade (`unidade_id`) ou todas as que o usuário acessa e têm pendência.
     */
    public function pdf(Request $request): HttpResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $units = $this->unitAccess->availableUnits($user);
        $unitId = $this->unitAccess->selectedUnitId($request, $user, $units);
        [$withSheet, $latest] = $this->latestSyncs($units, $unitId);

        $pending = $withSheet
            ->map(function (Unidade $unit) use ($latest): ?array {
                $sync = $latest->get($unit->id);

                return $sync instanceof PlanilhaSincronizacao ? [
                    'unidade' => $unit->nome,
                    'executada_em' => $sync->executada_em,
                    'situacao' => $sync->situacao,
                    'erro' => $sync->erro,
                    'linhas' => $sync->linhas_irregulares,
                ] : null;
            })
            ->filter(fn (?array $unit): bool => $unit !== null
                && ($unit['linhas'] !== [] || $unit['situacao'] === PlanilhaSincronizacao::SITUACAO_ERRO))
            ->all();
        $pending = array_values($pending);

        $name = $unitId !== null && $withSheet->count() === 1
            ? 'pendencias_planilha_atendimento_'.Str::slug((string) $withSheet->first()->nome).'_'.now()->format('Y-m-d').'.pdf'
            : 'pendencias_planilha_atendimento_'.now()->format('Y-m-d').'.pdf';

        return response((new SheetPendingPdf)->generate($pending, now()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /**
     * Unidades com planilha e a última sincronização de cada uma.
     *
     * @param  Collection<int, Unidade>  $units
     * @return array{0: Collection<int, Unidade>, 1: Collection<int, PlanilhaSincronizacao>}
     */
    private function latestSyncs(Collection $units, ?int $unitId): array
    {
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

        return [$withSheet, $latest];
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
