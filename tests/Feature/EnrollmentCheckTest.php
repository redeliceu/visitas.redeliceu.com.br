<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\MatriculaConferencia;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * D-065: conferência da matrícula no Sponte.
 */
class EnrollmentCheckTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    private LeadStatus $talking;

    private LeadStatus $enrolled;

    private LeadStatus $lost;

    private User $alice;

    private Vendedor $aliceSeller;

    private Vendedor $brunoSeller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = Unidade::query()->create(['nome' => 'Colégio Centro']);
        $this->talking = LeadStatus::query()->create(['nome' => 'Em contato', 'ordem' => 1]);
        $this->enrolled = LeadStatus::query()->create(['nome' => 'Matriculado', 'ordem' => 2]);
        $this->lost = LeadStatus::query()->create(['nome' => 'Perdido', 'ordem' => 3]);
        $this->alice = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $this->alice->unidades()->attach($this->unit);
        $this->aliceSeller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'user_id' => $this->alice->id, 'nome' => 'Alice']);
        $this->brunoSeller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Bruno']);
    }

    public function test_becoming_enrolled_opens_one_check(): void
    {
        $lead = $this->lead($this->talking, $this->aliceSeller);
        $this->assertSame(0, MatriculaConferencia::query()->count());

        $lead->update(['status_id' => $this->enrolled->id]);
        $lead->update(['observacoes' => 'Assinou hoje.']);
        $created = $this->lead($this->enrolled, $this->aliceSeller);

        $this->assertSame(1, MatriculaConferencia::query()->where('lead_id', $lead->id)->count());
        $this->assertSame(MatriculaConferencia::PENDENTE, MatriculaConferencia::query()->where('lead_id', $created->id)->value('situacao'));
    }

    public function test_seller_sees_only_own_open_checks_of_enrolled_leads(): void
    {
        $own = $this->lead($this->enrolled, $this->aliceSeller, 'Família Alice');
        $this->lead($this->enrolled, $this->brunoSeller, 'Família Bruno');
        $gaveUp = $this->lead($this->enrolled, $this->aliceSeller, 'Família Desistiu');
        $gaveUp->update(['status_id' => $this->lost->id]);

        $this->actingAs($this->alice)
            ->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('matriculas/conferencia')
                ->has('pendentes', 1)
                ->where('pendentes.0.lead_id', $own->id)
                ->where('enrollmentChecks', 1));
    }

    public function test_seller_marks_in_sponte_and_it_moves_to_checked(): void
    {
        $lead = $this->lead($this->enrolled, $this->aliceSeller);
        $check = MatriculaConferencia::query()->where('lead_id', $lead->id)->sole();

        $this->actingAs($this->alice)
            ->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte'])
            ->assertRedirect();

        $check->refresh();
        $this->assertSame(MatriculaConferencia::NO_SPONTE, $check->situacao);
        $this->assertSame($this->alice->id, $check->conferido_por);

        $this->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pendentes', 0)
                ->where('conferidas.0.id', $check->id));

        // Já conferida não aceita outra baixa.
        $this->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte'])
            ->assertStatus(422);
    }

    public function test_not_in_sponte_needs_a_reason_and_stays_on_the_list(): void
    {
        $lead = $this->lead($this->enrolled, $this->aliceSeller);
        $check = MatriculaConferencia::query()->where('lead_id', $lead->id)->sole();

        $this->actingAs($this->alice)
            ->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'fora_do_sponte'])
            ->assertSessionHasErrors('motivo');

        $this->patch(route('matriculas.conferencia.update', $check), [
            'situacao' => 'fora_do_sponte',
            'motivo' => 'Ainda vai assinar',
        ])->assertRedirect();

        $this->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendentes.0.situacao', 'fora_do_sponte')
                ->where('pendentes.0.motivo', 'Ainda vai assinar'));

        // Depois, quando o aluno entra no Sponte, dá a baixa final.
        $this->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte'])->assertRedirect();
        $this->assertSame(MatriculaConferencia::NO_SPONTE, $check->fresh()->situacao);
    }

    public function test_seller_cannot_check_another_sellers_enrollment(): void
    {
        $lead = $this->lead($this->enrolled, $this->brunoSeller);
        $check = MatriculaConferencia::query()->where('lead_id', $lead->id)->sole();

        $this->actingAs($this->alice)
            ->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte'])
            ->assertNotFound();
    }

    public function test_manager_sees_the_whole_unit(): void
    {
        $this->lead($this->enrolled, $this->aliceSeller);
        $this->lead($this->enrolled, $this->brunoSeller);
        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->unit);

        $this->actingAs($manager)
            ->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page->has('pendentes', 2));
    }

    private function lead(LeadStatus $status, ?Vendedor $seller, string $name = 'Família Teste'): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'vendedor_id' => $seller?->id,
            'data' => now(),
            'responsavel' => $name,
            'status_id' => $status->id,
        ]);
    }
}
