<?php

namespace App\Http\Controllers;

use App\Models\MatriculaConferencia;
use App\Models\Unidade;
use App\Models\User;
use App\Support\EnrollmentCheckService;
use App\Support\SellerScope;
use App\Support\Sponte\EnrollmentSuggestions;
use App\Support\UnitAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Conferência da matrícula no Sponte (D-065): lista das leads em Matriculado
 * para o vendedor dar baixa dizendo se o aluno está ou não no Sponte.
 */
class MatriculaConferenciaController extends Controller
{
    private const CONFERIDAS_DIAS = 60;

    public function __construct(
        private readonly UnitAccess $unitAccess,
        private readonly SellerScope $sellerScope,
        private readonly EnrollmentCheckService $checks,
        private readonly EnrollmentSuggestions $suggestions,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $units = $this->unitAccess->availableUnits($user);
        $unitId = $this->unitAccess->selectedUnitId($request, $user, $units);
        $with = [
            'lead:id,unidade_id,vendedor_id,responsavel,aluno,telefone,telefone_secundario,email,nascimento,tipo_matricula,serie_id,data_matricula',
            'lead.unidade:id,nome',
            'lead.vendedor:id,nome',
            'lead.serie:id,nome',
            'conferidoPor:id,name',
        ];

        $open = $this->checks->open($user, $unitId)
            ->with($with)
            ->orderBy('matriculado_em')
            ->get();
        $done = $this->checks->query($user, $unitId)
            ->where('situacao', MatriculaConferencia::NO_SPONTE)
            ->where('conferido_em', '>=', now()->subDays(self::CONFERIDAS_DIAS))
            ->with($with)
            ->orderByDesc('conferido_em')
            ->get();

        // D-067: sugestão do contrato do Sponte, só para as pendentes.
        $suggest = EnrollmentSuggestions::enabled();

        return Inertia::render('matriculas/conferencia', [
            'sugestoesAtivas' => $suggest,
            'units' => $units->map(fn (Unidade $unit) => ['id' => $unit->id, 'nome' => $unit->nome]),
            'selectedUnitId' => $unitId,
            'pendentes' => $open->map(fn (MatriculaConferencia $check) => $this->row($check) + [
                'sugestoes' => $suggest ? $this->suggestions->forCheck($check) : [],
            ])->values(),
            'conferidas' => $done->map(fn (MatriculaConferencia $check) => $this->row($check))->values(),
            'motivos' => MatriculaConferencia::MOTIVOS,
            'diasAlerta' => MatriculaConferencia::DIAS_ALERTA,
            'conferidasDias' => self::CONFERIDAS_DIAS,
        ]);
    }

    public function update(Request $request, MatriculaConferencia $conferencia): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $lead = $conferencia->lead;
        abort_if($lead === null, 404);
        $this->sellerScope->ensureCanAccessLead($user, $lead);
        abort_if($this->sellerScope->applies($user) && $lead->vendedor_id === null, 404);
        abort_unless(in_array($conferencia->situacao, MatriculaConferencia::ABERTAS, true), 422, 'Esta matrícula já foi conferida.');

        $data = $request->validate([
            'situacao' => ['required', Rule::in([MatriculaConferencia::NO_SPONTE, MatriculaConferencia::FORA_DO_SPONTE])],
            'motivo' => [
                Rule::requiredIf($request->input('situacao') === MatriculaConferencia::FORA_DO_SPONTE),
                'nullable',
                Rule::in(MatriculaConferencia::MOTIVOS),
            ],
            'observacao' => ['nullable', 'string', 'max:500'],
            // Contrato escolhido na sugestão (D-067); precisa ser uma das sugestões.
            'sponte_contrato_id' => ['nullable', 'integer'],
        ]);
        $inSponte = $data['situacao'] === MatriculaConferencia::NO_SPONTE;
        $contract = $inSponte && isset($data['sponte_contrato_id']) ? (int) $data['sponte_contrato_id'] : null;

        if ($contract !== null) {
            $suggested = array_column($this->suggestions->forCheck($conferencia), 'contrato_id');
            abort_unless(EnrollmentSuggestions::enabled() && in_array($contract, $suggested, true), 422, 'Contrato não sugerido para esta matrícula.');
        }

        $conferencia->update([
            'situacao' => $data['situacao'],
            'motivo' => $inSponte ? null : $data['motivo'],
            'sponte_contrato_id' => $contract,
            'observacao' => $data['observacao'] ?? null,
            'conferido_por' => $user->id,
            'conferido_em' => now(),
        ]);

        return back()->with('success', $inSponte ? 'Matrícula conferida no Sponte.' : 'Anotado: aluno ainda fora do Sponte.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(MatriculaConferencia $check): array
    {
        $lead = $check->lead;
        $since = CarbonImmutable::parse($check->matriculado_em)->startOfDay();

        return [
            'id' => $check->id,
            'lead_id' => $check->lead_id,
            'responsavel' => $lead?->responsavel,
            'aluno' => $lead?->aluno,
            'telefone' => $lead?->telefone,
            'serie' => $lead?->serie?->nome,
            'unidade' => $lead?->unidade?->nome,
            'vendedor' => $lead?->vendedor?->nome,
            'situacao' => $check->situacao,
            'motivo' => $check->motivo,
            'observacao' => $check->observacao,
            'matriculado_em' => $check->matriculado_em->toDateString(),
            'dias' => (int) $since->diffInDays(CarbonImmutable::today()),
            'conferido_em' => $check->conferido_em?->toDateString(),
            'conferido_por' => $check->conferidoPor?->name,
            'sponte_contrato_id' => $check->sponte_contrato_id,
        ];
    }
}
