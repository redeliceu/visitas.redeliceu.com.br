<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Campanha;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\MetaVendedor;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ManagerPanelTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    private User $manager;

    private Vendedor $seller;

    protected function setUp(): void
    {
        parent::setUp();

        // Quarta-feira: semana de 07 a 13/12; trecho anterior 30/11 a 02/12.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        $this->unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $this->manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $this->manager->unidades()->attach($this->unit);
        $this->seller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Vendedora']);
    }

    public function test_manager_home_shows_goal_numbers_team_rates_and_comparison(): void
    {
        $campaign = Campanha::query()->create([
            'unidade_id' => $this->unit->id,
            'inicio' => '2026-12-01',
            'fim' => '2026-12-28',
            'meta' => 8,
        ]);
        MetaVendedor::query()->create(['campanha_id' => $campaign->id, 'vendedor_id' => $this->seller->id, 'meta' => 4]);

        $scheduled = $this->lead('2026-12-07');
        $this->lead('2026-12-08');
        $this->lead('2026-12-01');
        $this->lead('2026-12-04'); // depois do trecho anterior comparado
        $visit = $this->visit($scheduled, '2026-12-08', 'Matriculado');
        $this->appointment($scheduled, '2026-12-08', 'Compareceu', $visit->id);
        $this->appointment(null, '2026-12-07', 'Não compareceu');
        $this->visit(null, '2026-12-07', 'Aguardando');

        $this->actingAs($this->manager)->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('painel-gestor')
                ->where('period.inicio', '2026-12-07')
                ->where('period.ate', '2026-12-09')
                ->where('period.anterior_fim', '2026-12-02')
                ->where('period.nav_proximo', null)
                ->where('goals.0.campanha.meta', 8)
                ->where('goals.0.campanha.realizado', 1)
                ->where('goals.0.campanha.faltam', 7)
                // 9 de 28 dias: esperado 3; restam 20 dias, 3 matrículas por semana.
                ->where('goals.0.campanha.esperado', 3)
                ->where('goals.0.campanha.matriculas_por_semana', 3)
                ->where('overall', ['leads' => 4, 'appointments' => 2, 'visits' => 2, 'sales' => 1, 'rematriculas' => null])
                ->where('leadSources', ['origens' => [['origem' => 'Manual', 'total' => 4]], 'sem_data' => 0])
                ->where('totals.current.leads', 2)
                ->where('totals.previous.leads', 1)
                ->where('team.0.agendou', ['feitos' => 1, 'total' => 2])
                ->where('team.0.compareceu', ['feitos' => 1, 'total' => 2])
                ->where('team.0.matriculou', ['feitos' => 1, 'total' => 2])
                ->where('team.0.meta', 4)
                ->where('team.0.progresso', 25)
                ->has('trend', 8));
    }

    public function test_period_filter_narrows_the_overall_funnel(): void
    {
        $this->lead('2026-11-10');
        $this->lead('2026-12-07');
        $this->visit(null, '2026-11-20', 'Matriculado');
        $this->visit(null, '2026-12-08', 'Aguardando');

        $this->actingAs($this->manager)
            ->get(route('painel-gestor', ['inicio' => '2026-11-01', 'fim' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters', ['inicio' => '2026-11-01', 'fim' => '2026-11-30'])
                ->where('overall', ['leads' => 1, 'appointments' => 0, 'visits' => 1, 'sales' => 1, 'rematriculas' => null])
                ->where('leadSources.origens', [['origem' => 'Manual', 'total' => 1]])
                // O desempenho segue na semana corrente.
                ->where('totals.current.leads', 1));

        $this->actingAs($this->manager)
            ->get(route('painel-gestor', ['inicio' => '2026-12-05', 'fim' => '2026-12-01']))
            ->assertSessionHasErrors('fim');
    }

    public function test_master_previews_the_panel_as_the_unit_manager(): void
    {
        $other = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->actingAs($master)
            ->get(route('painel-gestor', ['unidade_id' => $other->id, 'como' => 'gestor']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('painel-gestor')
                ->where('managerView', true)
                ->where('units', [['id' => $other->id, 'nome' => 'Unidade Sul']])
                ->has('goals', 1));

        // Sem unidade não há o que isolar.
        $this->actingAs($master)->get(route('painel-gestor', ['como' => 'gestor']))->assertNotFound();

        // Para o gestor o parâmetro não muda nada.
        $this->actingAs($this->manager)
            ->get(route('painel-gestor', ['como' => 'gestor']))
            ->assertInertia(fn (Assert $page) => $page->where('managerView', false));
    }

    public function test_manager_sees_this_week_and_what_is_left_of_each_goal(): void
    {
        $this->unit->forceFill(['meta_semanal' => 1, 'meta_mensal' => 5])->save();
        // Semana anterior (30/11 a 06/12) e semana atual (07 a 13/12).
        $this->visit(null, '2026-12-02', 'Matriculado');
        $this->visit(null, '2026-12-08', 'Matriculado');
        $this->appointment(null, '2026-12-07', 'Compareceu');
        $this->appointment(null, '2026-12-11', 'Agendado');
        $this->appointment(null, '2026-12-12', 'Cancelado');
        $this->appointment(null, '2026-12-14', 'Agendado');

        // Navegar pelo período não muda a semana corrente.
        $this->actingAs($this->manager)->get(route('painel-gestor', ['periodo' => 'mes', 'data' => '2026-11-15']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('week.agendamentos', 2)
                ->where('week.por_vir', 1)
                ->where('week.matriculas_anteriores', 1)
                ->where('week.anterior_inicio', '2026-11-30')
                ->where('goals.0.semana', ['meta' => 1, 'realizado' => 1, 'faltam' => 0])
                ->where('goals.0.mes', ['meta' => 5, 'realizado' => 2, 'faltam' => 3]));
    }

    public function test_monthly_view_overdue_returns_and_only_own_units(): void
    {
        $other = Unidade::query()->create(['nome' => 'Unidade Sul']);
        Lead::query()->create(['unidade_id' => $other->id, 'data' => '2026-12-08', 'responsavel' => 'Externa']);
        $this->lead('2026-11-02', ['status_id' => LeadStatus::query()->create(['nome' => 'Em contato'])->id, 'retorno_data' => '2026-12-01']);

        $this->actingAs($this->manager)->get(route('painel-gestor', ['periodo' => 'mes', 'data' => '2026-11-15']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('period.inicio', '2026-11-01')
                ->where('period.fim', '2026-11-30')
                ->where('period.parcial', false)
                ->where('period.nav_proximo', '2026-12-01')
                ->where('totals.current.leads', 1)
                ->where('team.0.retornos_atrasados', 1)
                ->missing('actions')
                ->has('goals', 1)
                ->where('goals.0.campanha', null)
                ->has('trend', 6));

        $this->get(route('painel-gestor', ['unidade_id' => $other->id]))->assertNotFound();
    }

    public function test_only_master_sets_conversion_goals_and_the_funnel_uses_them(): void
    {
        $other = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $goals = ['appointments' => 11, 'visits' => 70, 'sales' => 61.5];

        $this->actingAs($this->manager)
            ->put(route('campanhas.conversao.update', $this->unit), $goals)
            ->assertForbidden();

        $this->actingAs($master)
            ->put(route('campanhas.conversao.update', $this->unit), $goals)
            ->assertSessionHasNoErrors();
        $this->put(route('campanhas.conversao.update', $this->unit), ['sales' => 101])
            ->assertSessionHasErrors('sales');

        $this->get(route('painel-gestor', ['unidade_id' => $this->unit->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversionGoals.sales', 61.5)
                ->where('conversionGoalsDiffer', false));
        // Todas as unidades: só uma tem meta, então não há o que comparar.
        $this->get(route('painel-gestor'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversionGoals.sales', null)
                ->where('conversionGoalsDiffer', true));

        $this->put(route('campanhas.conversao.update', $this->unit), [...$goals, 'todas' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(61.5, $other->fresh()?->meta_conv_matricula);
    }

    public function test_sellers_cannot_open_the_manager_panel(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $user->unidades()->attach($this->unit);

        $this->actingAs($user)->get(route('painel-gestor'))->assertForbidden();
    }

    /** @param  array<string, mixed>  $extra */
    private function lead(string $date, array $extra = []): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'vendedor_id' => $this->seller->id,
            'data' => $date,
            'responsavel' => 'Família',
            ...$extra,
        ]);
    }

    private function appointment(?Lead $lead, string $date, string $status, ?int $visitId = null): Agendamento
    {
        return Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead?->id,
            'vendedor_id' => $this->seller->id,
            'visita_id' => $visitId,
            'data' => $date,
            'horario' => '09:00',
            'responsavel' => 'Família',
            'status' => $status,
        ]);
    }

    private function visit(?Lead $lead, string $date, string $status): Visita
    {
        return Visita::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead?->id,
            'vendedor_id' => $this->seller->id,
            'data' => $date,
            'horario' => '10:00',
            'responsavel' => 'Família',
            'aluno' => 'Aluno',
            'status' => $status,
        ]);
    }
}
