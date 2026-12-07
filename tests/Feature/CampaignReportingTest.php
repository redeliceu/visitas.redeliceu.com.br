<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Campanha;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Matricula;
use App\Models\Turma;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CampaignReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_master_defines_goals_and_sellers_see_only_the_percentage(): void
    {
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $otherUnit = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $user = User::factory()->create(['role' => User::ROLE_MASTER]);
        $gestor = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $gestor->unidades()->attach($unit);
        $seller = Vendedor::query()->create([
            'unidade_id' => $unit->id,
            'nome' => 'Vendedor Norte',
        ]);
        $otherSeller = Vendedor::query()->create([
            'unidade_id' => $otherUnit->id,
            'nome' => 'Vendedor Sul',
        ]);

        $this->actingAs($user)
            ->post(route('campanhas.store'), [
                'unidade_id' => $unit->id,
                'inicio' => '2026-10-01',
                'fim' => '2026-10-31',
                'meta' => 80,
            ])
            ->assertSessionHasNoErrors();
        $campaign = Campanha::query()->sole();

        $this->post(route('campanhas.metas.store', $campaign), [
            'vendedor_id' => $seller->id,
            'meta' => 20,
        ])->assertSessionHasNoErrors();

        $this->post(route('campanhas.metas.store', $campaign), [
            'vendedor_id' => $otherSeller->id,
            'meta' => 30,
        ])->assertSessionHasErrors('vendedor_id');

        $this->get(route('campanhas.index', ['unidade_id' => $unit->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('campanhas/index')
                ->has('units', 1)
                ->where('units.0.campaign.meta', 80)
                ->where('units.0.sellers.0.meta', 20));

        $this->actingAs($gestor)->put(route('campanhas.update', $campaign), [
            'unidade_id' => $unit->id,
            'inicio' => '2026-10-01',
            'fim' => '2026-10-31',
            'meta' => 1,
        ])->assertForbidden();
        $this->post(route('campanhas.metas.store', $campaign), ['vendedor_id' => $seller->id, 'meta' => 1])
            ->assertForbidden();

        // D-049: o gestor vê os números da própria unidade, no menu Metas e no painel.
        $this->get(route('campanhas.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('units', 1)
                ->where('units.0.campaign.meta', 80)
                ->where('units.0.summary.sales', 0)
                ->where('units.0.sellers.0.meta', 20)
                ->where('units.0.sellers.0.sales', 0));

        $this->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('painel-gestor')
                ->where('goals.0.campanha.meta', 80));

        $attendant = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $attendant->unidades()->attach($unit);
        $seller->update(['user_id' => $attendant->id]);

        $this->actingAs($attendant)->get(route('campanhas.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('units.0.campaign.meta', null)
                ->where('units.0.campaign.progresso', 0)
                ->where('units.0.summary.sales', null)
                ->where('units.0.sellers.0.meta', null)
                ->where('units.0.sellers.0.sales', null)
                ->where('units.0.sellers.0.progresso', 0));
        $this->actingAs($gestor);

        $this->get(route('campanhas.index', ['unidade_id' => $otherUnit->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('metas_vendedores', [
            'campanha_id' => $campaign->id,
            'vendedor_id' => $seller->id,
            'meta' => 20,
        ]);
    }

    public function test_reports_count_each_funnel_stage_and_deduplicate_linked_enrollments(): void
    {
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $otherUnit = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $user = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $user->unidades()->attach($unit);
        $seller = Vendedor::query()->create([
            'unidade_id' => $unit->id,
            'nome' => 'Vendedor Norte',
        ]);
        $leadStatus = LeadStatus::query()->create(['nome' => 'Matriculado']);
        $lead = Lead::query()->create([
            'unidade_id' => $unit->id,
            'vendedor_id' => $seller->id,
            'data' => '2026-10-29 10:00:00',
            'responsavel' => 'Família Norte',
            'status_id' => $leadStatus->id,
        ]);
        Agendamento::query()->create([
            'unidade_id' => $unit->id,
            'lead_id' => $lead->id,
            'vendedor_id' => $seller->id,
            'data' => '2026-10-29',
            'horario' => '10:00',
            'responsavel' => 'Família Norte',
            'status' => 'Compareceu',
        ]);
        $visit = Visita::query()->create([
            'unidade_id' => $unit->id,
            'lead_id' => $lead->id,
            'vendedor_id' => $seller->id,
            'data' => '2026-10-29',
            'horario' => '10:30',
            'responsavel' => 'Família Norte',
            'status' => 'Matriculado',
        ]);
        $class = Turma::query()->create([
            'unidade_id' => $unit->id,
            'nome' => '1º ano',
            'periodo' => 'Manhã',
            'capacidade' => 20,
            'sala' => '1',
        ]);
        Matricula::query()->create([
            'unidade_id' => $unit->id,
            'lead_id' => $lead->id,
            'visita_id' => $visit->id,
            'turma_id' => $class->id,
            'data' => '2026-10-29 10:45:00',
            'status' => 'Ativa',
        ]);
        Lead::query()->create([
            'unidade_id' => $otherUnit->id,
            'data' => '2026-10-29 10:00:00',
            'responsavel' => 'Família externa',
        ]);

        $query = [
            'inicio' => '2026-10-29',
            'fim' => '2026-10-29',
        ];
        $this->actingAs($user)
            ->get(route('relatorios.index', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('relatorios/index')
                ->where('report.all.leads', 1)
                ->where('report.all.appointments', 1)
                ->where('report.all.visits', 1)
                ->where('report.all.sales', 1)
                ->where('report.bySeller.0.seller_id', $seller->id));

        $this->get(route('relatorios.csv', $query))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertSee('Unidade Norte');

        $this->get(route('relatorios.pdf', $query))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertSee('%PDF-1.4', false);
    }

    public function test_dashboard_and_reports_do_not_expose_unassigned_units(): void
    {
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $otherUnit = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $user = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $user->unidades()->attach($unit);
        Lead::query()->create([
            'unidade_id' => $unit->id,
            'data' => '2026-10-29 10:00:00',
            'responsavel' => 'Visível',
        ]);
        Lead::query()->create([
            'unidade_id' => $otherUnit->id,
            'data' => '2026-10-29 10:00:00',
            'responsavel' => 'Restrito',
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('painel-gestor')
                ->has('goals', 1));

        $this->get(route('relatorios.index', [
            'unidade_id' => $otherUnit->id,
            'inicio' => '2026-10-29',
            'fim' => '2026-10-29',
        ]))->assertNotFound();
    }

    public function test_dashboard_reports_unit_pace_against_the_campaign_goal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 12:00:00'));
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $user = User::factory()->create(['role' => User::ROLE_MASTER]);
        $campaign = Campanha::query()->create([
            'unidade_id' => $unit->id,
            'inicio' => '2026-11-01',
            'fim' => '2026-11-10',
            'meta' => 20,
        ]);
        $enrolledStatus = LeadStatus::query()->create(['nome' => 'Matriculado']);
        Lead::query()->create([
            'unidade_id' => $unit->id,
            'responsavel' => 'Família matriculada',
            'status_id' => $enrolledStatus->id,
            'data' => '2026-11-03 10:00:00',
            'data_matricula' => '2026-11-03 10:00:00',
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('home')
                ->missing('classSummary')
                ->where('campaigns.0.id', $campaign->id)
                ->where('campaigns.0.expected_sales', 6)
                ->where('campaigns.0.pace_difference', -5)
                ->where('campaigns.0.pace_status', 'behind'));

        // O ritmo acompanha o filtro: só o dia da matrícula pede 2 e teve 1.
        $this->get(route('home', ['inicio' => '2026-11-03', 'fim' => '2026-11-03']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campaigns.0.pace_inicio', '2026-11-03')
                ->where('campaigns.0.pace_sales', 1)
                ->where('campaigns.0.expected_sales', 2)
                ->where('campaigns.0.pace_difference', -1)
                ->where('campaigns.0.sales', 1));

        $this->get(route('home', ['inicio' => '2026-10-01', 'fim' => '2026-10-31']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campaigns.0.pace_status', 'outside')
                ->where('campaigns.0.pace_difference', null));
    }

    public function test_dashboard_indicators_can_be_filtered_by_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $user = User::factory()->create(['role' => User::ROLE_MASTER]);
        foreach (['2026-10-05', '2026-11-02', '2026-11-10'] as $date) {
            Lead::query()->create(['unidade_id' => $unit->id, 'data' => "{$date} 10:00:00", 'responsavel' => 'Família']);
        }

        $this->actingAs($user)->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('metrics.leads', 3)
                ->where('filters.inicio', null));

        $this->get(route('home', ['inicio' => '2026-11-01', 'fim' => '2026-11-02']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('metrics.leads', 1)
                ->where('unitRows.0.leads', 1)
                ->where('filters.inicio', '2026-11-01'));

        $this->get(route('home', ['fim' => '2026-10-31']))
            ->assertInertia(fn (Assert $page) => $page->where('metrics.leads', 1));

        $this->get(route('home', ['inicio' => '2026-11-10', 'fim' => '2026-11-01']))
            ->assertSessionHasErrors('fim');
    }

    public function test_attendance_role_can_view_campaign_metrics_but_cannot_change_goals(): void
    {
        $unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $user = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $user->unidades()->attach($unit);
        $campaign = Campanha::query()->create([
            'unidade_id' => $unit->id,
            'inicio' => '2026-10-01',
            'fim' => '2026-10-31',
            'meta' => 100,
        ]);
        $seller = Vendedor::query()->create([
            'unidade_id' => $unit->id,
            'nome' => 'Vendedor Norte',
        ]);

        $this->actingAs($user)
            ->get(route('campanhas.index'))
            ->assertOk();

        $this->post(route('campanhas.metas.store', $campaign), [
            'vendedor_id' => $seller->id,
            'meta' => 10,
        ])->assertForbidden();
    }
}
