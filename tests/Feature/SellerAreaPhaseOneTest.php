<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\UnitAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fase 1 da atualização do vendedor: D-060, D-061 e D-064.
 */
class SellerAreaPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $alpha;

    private Unidade $beta;

    private LeadStatus $status;

    private User $seller;

    private Vendedor $alphaSeller;

    private Vendedor $betaSeller;

    protected function setUp(): void
    {
        parent::setUp();

        // Ordem alfabética: Alpha antes de Beta.
        $this->beta = Unidade::query()->create(['nome' => 'Colégio Beta']);
        $this->alpha = Unidade::query()->create(['nome' => 'Colégio Alpha']);
        $this->status = LeadStatus::query()->create(['nome' => 'Em contato', 'ordem' => 1]);
        $this->seller = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $this->seller->unidades()->attach([$this->alpha->id, $this->beta->id]);
        $this->alphaSeller = Vendedor::query()->create([
            'unidade_id' => $this->alpha->id,
            'user_id' => $this->seller->id,
            'nome' => $this->seller->name,
        ]);
        $this->betaSeller = Vendedor::query()->create([
            'unidade_id' => $this->beta->id,
            'user_id' => $this->seller->id,
            'nome' => $this->seller->name,
        ]);
    }

    public function test_management_screens_are_for_manager_and_master_only(): void
    {
        foreach (['vendedores.index', 'painel-vendas', 'relatorios.index', 'relatorios.csv', 'relatorios.pdf'] as $route) {
            $this->actingAs($this->seller)->get(route($route))->assertForbidden();
        }

        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->alpha);

        $this->actingAs($manager)->get(route('vendedores.index'))->assertOk();
        $this->actingAs($manager)->get(route('relatorios.index'))->assertOk();
    }

    public function test_only_manager_and_master_delete_appointments_and_visits(): void
    {
        $appointment = $this->appointment($this->alpha, $this->alphaSeller, now()->toDateString());
        $visit = Visita::query()->create([
            'unidade_id' => $this->alpha->id,
            'vendedor_id' => $this->alphaSeller->id,
            'data' => now()->toDateString(),
            'responsavel' => 'Família Visita',
            'status' => 'Aguardando',
        ]);

        $this->actingAs($this->seller)->delete(route('agendamentos.destroy', $appointment))->assertForbidden();
        $this->actingAs($this->seller)->delete(route('visitas.destroy', $visit))->assertForbidden();
        $this->assertModelExists($appointment);
        $this->assertModelExists($visit);

        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->alpha);

        $this->actingAs($manager)->delete(route('agendamentos.destroy', $appointment))->assertRedirect();
        $this->actingAs($manager)->delete(route('visitas.destroy', $visit))->assertRedirect();
        $this->assertModelMissing($appointment);
        $this->assertModelMissing($visit);
    }

    public function test_seller_works_one_unit_at_a_time_and_the_last_one_is_remembered(): void
    {
        // Sem escolha: a primeira unidade em ordem alfabética, nunca "todas".
        $this->actingAs($this->seller)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedUnitId', $this->alpha->id));

        // Escolher grava na sessão e vale para as próximas telas.
        $this->get(route('agendamentos.index', ['unidade_id' => $this->beta->id]))
            ->assertSessionHas(UnitAccess::SELLER_UNIT_SESSION_KEY, $this->beta->id);

        $this->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedUnitId', $this->beta->id));

        $this->get(route('home'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('painel-vendedor')
                ->where('selectedUnitId', $this->beta->id));
    }

    public function test_manager_keeps_the_all_units_view(): void
    {
        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach([$this->alpha->id, $this->beta->id]);

        $this->actingAs($manager)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedUnitId', null));
    }

    public function test_unit_selector_shows_the_pending_items_of_each_unit(): void
    {
        $today = now()->toDateString();
        // Alpha: agendamento de hoje do vendedor + lead da fila.
        $this->appointment($this->alpha, $this->alphaSeller, $today);
        $this->lead($this->alpha, null);
        // Beta: retorno vencido do vendedor + duas leads da fila; agendamento de amanhã não conta.
        $this->lead($this->beta, $this->betaSeller, now()->subDays(2));
        $this->lead($this->beta, null);
        $this->lead($this->beta, null);
        $this->appointment($this->beta, $this->betaSeller, now()->addDay()->toDateString());
        // Retorno vencido de outro vendedor não conta.
        $other = Vendedor::query()->create(['unidade_id' => $this->beta->id, 'nome' => 'Outro']);
        $this->lead($this->beta, $other, now()->subDays(3));

        $this->actingAs($this->seller)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where("unitPendings.{$this->alpha->id}", 2)
                ->where("unitPendings.{$this->beta->id}", 3));
    }

    public function test_pending_counter_is_only_for_sellers_with_several_units(): void
    {
        $single = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $single->unidades()->attach($this->alpha);
        Vendedor::query()->create(['unidade_id' => $this->alpha->id, 'user_id' => $single->id, 'nome' => 'Único']);

        $this->actingAs($single)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('unitPendings', []));

        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach([$this->alpha->id, $this->beta->id]);

        $this->actingAs($manager)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('unitPendings', []));
    }

    public function test_units_synced_with_the_sheet_are_shared_with_the_pages(): void
    {
        $this->alpha->forceFill(['planilha_google_id' => 'planilha-alpha'])->save();

        config(['services.google_sheets.import_enabled' => false]);
        $this->actingAs($this->seller)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('sheetUnitIds', []));

        config(['services.google_sheets.import_enabled' => true]);
        $this->actingAs($this->seller)
            ->get(route('leads.index'))
            ->assertInertia(fn (Assert $page) => $page->where('sheetUnitIds', [$this->alpha->id]));
    }

    public function test_seller_cannot_create_a_lead_in_an_unlinked_unit(): void
    {
        $foreign = Unidade::query()->create(['nome' => 'Colégio Gama']);

        $this->actingAs($this->seller)
            ->post(route('leads.store'), [
                'unidade_id' => $foreign->id,
                'responsavel' => 'Família Gama',
                'status_id' => $this->status->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('leads', ['responsavel' => 'Família Gama']);
    }

    private function lead(Unidade $unit, ?Vendedor $seller, mixed $return = null): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $unit->id,
            'vendedor_id' => $seller?->id,
            'data' => now(),
            'responsavel' => 'Família '.fake()->lastName(),
            'status_id' => $this->status->id,
            'retorno_data' => $return,
        ]);
    }

    private function appointment(Unidade $unit, Vendedor $seller, string $date): Agendamento
    {
        return Agendamento::query()->create([
            'unidade_id' => $unit->id,
            'vendedor_id' => $seller->id,
            'data' => $date,
            'horario' => '10:00',
            'responsavel' => 'Família Agenda',
            'status' => 'Agendado',
        ]);
    }
}
