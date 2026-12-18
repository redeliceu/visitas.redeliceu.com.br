<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\MatriculaConferencia;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\CommercialReportService;
use App\Support\LeadStatusConversion;
use App\Support\LeadStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D-066 (Fase 4 do vendedor): seis situações de lead com marcações.
 */
class SixLeadStatusesTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = Unidade::query()->create(['nome' => 'Colégio Centro']);
    }

    public function test_conversion_moves_old_statuses_to_six_with_flags_and_no_side_effects(): void
    {
        $old = [];
        foreach (['Novo', 'Atendendo', 'Em Negociação', 'Agendado', 'Compareceu', 'Follow-up', 'Perdido', 'Sem Interesse', 'Não Responde', 'Rematrícula', 'Matriculado', 'Aluno'] as $order => $name) {
            $old[$name] = LeadStatus::query()->create(['nome' => $name, 'ordem' => $order + 1, 'ativo' => true]);
        }
        $leads = [];
        foreach (array_keys($old) as $name) {
            $leads[$name] = Lead::query()->create([
                'unidade_id' => $this->unit->id,
                'data' => now(),
                'responsavel' => 'Família '.$name,
                'status_id' => $old[$name]->id,
            ]);
        }
        $appointment = Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $leads['Agendado']->id,
            'lead_status_anterior_id' => $old['Em Negociação']->id,
            'data' => now()->addDay()->toDateString(),
            'horario' => '10:00',
            'responsavel' => 'Família Agendado',
            'status' => 'Agendado',
        ]);
        $checksBefore = MatriculaConferencia::query()->count();
        $historiesBefore = $leads['Aluno']->statusHistories()->count();

        LeadStatusConversion::run();

        $this->assertSame(LeadStatuses::ALL, LeadStatus::query()->where('ativo', true)->orderBy('ordem')->pluck('nome')->all());
        $this->assertFalse(LeadStatus::query()->where('nome', 'Em Negociação')->value('ativo'));
        $this->assertSame('Em contato', $old['Atendendo']->fresh()->nome);
        $this->assertSame('Visita agendada', $old['Agendado']->fresh()->nome);

        $status = fn (string $name): string => $leads[$name]->fresh()->status->nome;
        $this->assertSame('Em contato', $status('Follow-up'));
        $this->assertSame('Em contato', $status('Em Negociação'));
        $this->assertTrue($leads['Em Negociação']->fresh()->negociando);
        $this->assertSame('Em contato', $status('Não Responde'));
        $this->assertTrue($leads['Não Responde']->fresh()->nao_responde);
        $this->assertSame('Matriculado', $status('Rematrícula'));
        $this->assertSame('rematricula', $leads['Rematrícula']->fresh()->tipo_matricula);
        $this->assertSame('aluno', $leads['Aluno']->fresh()->tipo_matricula);
        $this->assertSame('Perdido', $status('Sem Interesse'));
        $this->assertSame('Sem interesse', $leads['Sem Interesse']->fresh()->motivo_perda);
        $this->assertNull($leads['Matriculado']->fresh()->tipo_matricula);

        // Cancelar o agendamento devolve uma situação ativa.
        $this->assertSame($old['Atendendo']->id, $appointment->fresh()->lead_status_anterior_id);
        // Sem efeitos colaterais: nenhuma conferência nova nem histórico novo.
        $this->assertSame($checksBefore, MatriculaConferencia::query()->count());
        $this->assertSame($historiesBefore, $leads['Aluno']->statusHistories()->count());
    }

    public function test_flags_only_live_in_their_status(): void
    {
        $statuses = $this->sixStatuses();
        $lead = Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'data' => now(),
            'responsavel' => 'Família',
            'status_id' => $statuses['Em contato']->id,
            'negociando' => true,
            'nao_responde' => true,
        ]);
        $this->assertTrue($lead->fresh()->negociando);

        $lead->update(['status_id' => $statuses['Perdido']->id, 'motivo_perda' => 'Preço']);
        $lead->refresh();
        $this->assertFalse($lead->negociando);
        $this->assertFalse($lead->nao_responde);
        $this->assertSame('Preço', $lead->motivo_perda);

        $lead->update(['status_id' => $statuses['Em contato']->id]);
        $this->assertNull($lead->fresh()->motivo_perda);
    }

    public function test_loss_reason_is_optional_and_must_be_from_the_list(): void
    {
        $statuses = $this->sixStatuses();
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $lead = Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'data' => now(),
            'responsavel' => 'Família',
            'status_id' => $statuses['Em contato']->id,
        ]);
        $payload = ['unidade_id' => $this->unit->id, 'responsavel' => 'Família', 'status_id' => $statuses['Perdido']->id];

        $this->actingAs($master)->put(route('leads.update', $lead), $payload + ['motivo_perda' => 'Qualquer'])
            ->assertSessionHasErrors('motivo_perda');
        $this->put(route('leads.update', $lead), $payload)->assertSessionHasNoErrors();
        $this->assertSame($statuses['Perdido']->id, $lead->fresh()->status_id);
        $this->assertNull($lead->fresh()->motivo_perda);
    }

    public function test_reenrollments_do_not_count_as_sales(): void
    {
        $statuses = $this->sixStatuses();
        $seller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Ana']);
        foreach ([null, LeadStatuses::TIPO_REMATRICULA, LeadStatuses::TIPO_ALUNO] as $type) {
            Lead::query()->create([
                'unidade_id' => $this->unit->id,
                'vendedor_id' => $seller->id,
                'data' => now(),
                'data_matricula' => now(),
                'responsavel' => 'Família',
                'status_id' => $statuses['Matriculado']->id,
                'tipo_matricula' => $type,
            ]);
        }
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $report = app(CommercialReportService::class)->build($master, $this->unit->id, now()->toDateString(), now()->toDateString());

        $this->assertSame(1, (int) $report['all']['sales']);
    }

    public function test_preview_command_lists_the_moves_without_writing(): void
    {
        $negotiating = LeadStatus::query()->create(['nome' => 'Em Negociação', 'ativo' => true]);
        Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'data' => now(),
            'responsavel' => 'Família',
            'status_id' => $negotiating->id,
        ]);

        $this->artisan('leads:ensaio-situacoes')
            ->expectsOutputToContain('Em contato')
            ->expectsOutputToContain('Nada foi gravado')
            ->assertSuccessful();

        $this->assertSame($negotiating->id, Lead::query()->value('status_id'));
    }

    /**
     * @return array<string, LeadStatus>
     */
    private function sixStatuses(): array
    {
        $statuses = [];
        foreach (LeadStatuses::ALL as $order => $name) {
            $statuses[$name] = LeadStatus::query()->create(['nome' => $name, 'ordem' => $order + 1, 'ativo' => true]);
        }

        return $statuses;
    }
}
