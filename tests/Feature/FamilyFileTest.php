<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadHistory;
use App\Models\LeadStatus;
use App\Models\Turma;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\LeadStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fase 2 da área do vendedor: ficha da família.
 */
class FamilyFileTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    private User $seller;

    private Vendedor $sellerRecord;

    /** @var array<string, LeadStatus> */
    private array $statuses = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = Unidade::query()->create(['nome' => 'Colégio Centro']);
        foreach (['Novo', 'Em contato', 'Visita agendada', 'Compareceu', 'Matriculado', 'Perdido'] as $order => $name) {
            $this->statuses[$name] = LeadStatus::query()->create(['nome' => $name, 'ordem' => $order + 1]);
        }
        $this->seller = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $this->seller->unidades()->attach($this->unit);
        $this->sellerRecord = Vendedor::query()->create([
            'unidade_id' => $this->unit->id,
            'user_id' => $this->seller->id,
            'nome' => $this->seller->name,
        ]);
    }

    public function test_file_shows_stage_open_appointment_timeline_and_classes(): void
    {
        $lead = $this->lead('Visita agendada', $this->sellerRecord);
        $appointment = Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'vendedor_id' => $this->sellerRecord->id,
            'data' => now()->addDay()->toDateString(),
            'horario' => '10:30',
            'responsavel' => $lead->responsavel,
            'status' => 'Agendado',
        ]);
        Turma::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Infantil 4 A', 'periodo' => 'Tarde', 'capacidade' => 20]);

        $this->actingAs($this->seller)
            ->getJson(route('leads.ficha', $lead))
            ->assertOk()
            ->assertJsonPath('stage', LeadStage::AGENDADO)
            ->assertJsonPath('stageLabel', 'Visita agendada')
            ->assertJsonPath('openAppointment.id', $appointment->id)
            ->assertJsonPath('openAppointment.horario', '10:30')
            ->assertJsonPath('classes.0.nome', 'Infantil 4 A')
            ->assertJsonPath('classes.0.vagas', 20)
            ->assertJsonPath('form.responsavel', 'Família Teste')
            ->assertJsonCount(5, 'path')
            ->assertJsonFragment(['tipo' => 'agendamento'])
            ->assertJsonFragment(['tipo' => 'situacao']);
    }

    public function test_seller_cannot_open_the_file_of_another_sellers_lead(): void
    {
        $other = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Outra vendedora']);
        $lead = $this->lead('Novo', $other);

        $this->actingAs($this->seller)->getJson(route('leads.ficha', $lead))->assertNotFound();

        // Lead da fila (sem vendedor) abre; o botão Assumir só aparece com
        // o recurso ligado (config/visitas.php).
        $queue = $this->lead('Novo', null);
        $this->actingAs($this->seller)
            ->getJson(route('leads.ficha', $queue))
            ->assertOk()
            ->assertJsonPath('canClaim', false);
        config(['visitas.lead_claim' => true]);
        $this->actingAs($this->seller)
            ->getJson(route('leads.ficha', $queue))
            ->assertJsonPath('canClaim', true);
    }

    public function test_first_contact_moves_a_new_lead_to_in_contact(): void
    {
        $lead = $this->lead('Novo', $this->sellerRecord);

        $this->actingAs($this->seller)
            ->post(route('leads.follow-ups.store', $lead), [
                'texto' => 'Conversamos pela SellFlux.',
                'marcar_em_contato' => true,
            ])
            ->assertRedirect();

        $this->assertSame($this->statuses['Em contato']->id, $lead->fresh()->status_id);
        $this->assertDatabaseHas('lead_status_histories', [
            'lead_id' => $lead->id,
            'from_status_id' => $this->statuses['Novo']->id,
            'to_status_id' => $this->statuses['Em contato']->id,
        ]);
    }

    public function test_contact_without_the_flag_or_past_new_keeps_the_status(): void
    {
        $new = $this->lead('Novo', $this->sellerRecord);
        $scheduled = $this->lead('Visita agendada', $this->sellerRecord);

        $this->actingAs($this->seller)
            ->post(route('leads.follow-ups.store', $new), ['texto' => 'Anotação'])
            ->assertRedirect();
        $this->actingAs($this->seller)
            ->post(route('leads.follow-ups.store', $scheduled), ['texto' => 'Anotação', 'marcar_em_contato' => true])
            ->assertRedirect();

        $this->assertSame($this->statuses['Novo']->id, $new->fresh()->status_id);
        $this->assertSame($this->statuses['Visita agendada']->id, $scheduled->fresh()->status_id);
    }

    public function test_visit_without_enrollment_is_offered_for_enrollment(): void
    {
        $lead = $this->lead('Compareceu', $this->sellerRecord);
        $visit = Visita::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'vendedor_id' => $this->sellerRecord->id,
            'data' => now()->toDateString(),
            'responsavel' => $lead->responsavel,
            'status' => 'Em Atendimento',
        ]);

        $this->actingAs($this->seller)
            ->getJson(route('leads.ficha', $lead))
            ->assertJsonPath('stage', LeadStage::VISITOU)
            ->assertJsonPath('enrollableVisit.id', $visit->id);
    }

    public function test_timeline_shows_changed_dates_in_brazilian_format(): void
    {
        $lead = $this->lead('Novo', $this->sellerRecord);
        LeadHistory::query()->create([
            'lead_id' => $lead->id,
            'user_id' => null,
            'changes' => [['field' => 'Data de matrícula', 'old' => null, 'new' => '2026-12-02 00:00:00']],
            'created_at' => now(),
        ]);

        $this->actingAs($this->seller)
            ->getJson(route('leads.ficha', $lead))
            ->assertJsonFragment(['texto' => 'Data de matrícula: — → 02/12/2026']);
    }

    public function test_statuses_are_grouped_in_six_stages(): void
    {
        $this->assertSame(LeadStage::CONTATO, LeadStage::forStatus('Em Negociação'));
        $this->assertSame(LeadStage::CONTATO, LeadStage::forStatus('Follow-up'));
        $this->assertSame(LeadStage::PERDIDO, LeadStage::forStatus('Sem Interesse'));
        $this->assertSame(LeadStage::PERDIDO, LeadStage::forStatus('Não Responde'));
        $this->assertSame(LeadStage::MATRICULADO, LeadStage::forStatus('Rematrícula'));
        $this->assertSame(LeadStage::NOVO, LeadStage::forStatus(null));
        $this->assertSame(['Visita agendada', 'Agendado'], LeadStage::statusesFor(LeadStage::AGENDADO));
    }

    private function lead(string $status, ?Vendedor $seller): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'vendedor_id' => $seller?->id,
            'data' => now(),
            'responsavel' => 'Família Teste',
            'status_id' => $this->statuses[$status]->id,
        ]);
    }
}
