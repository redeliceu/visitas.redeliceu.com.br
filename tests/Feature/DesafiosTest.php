<?php

namespace Tests\Feature;

use App\Models\Campanha;
use App\Models\Desafio;
use App\Models\DesafioComentario;
use App\Models\DesafioResultado;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Matricula;
use App\Models\MatriculaAudit;
use App\Models\PlanilhaLinha;
use App\Models\PlanilhaSincronizacao;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\Desafios\ChallengeScoreboard;
use App\Support\Desafios\MonthlyRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DesafiosTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $norte;

    private Unidade $sul;

    private Unidade $leste;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00'));
        $this->norte = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $this->sul = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $this->leste = Unidade::query()->create(['nome' => 'Unidade Leste']);
    }

    public function test_only_enrollments_made_during_the_challenge_count_once_per_student(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);
        $lead = $this->lead($this->norte);

        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $antiga = $this->enroll($this->norte); // antes do desafio
        $antiga->update(['status' => 'Cancelada']);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->norte, $lead);
        $this->enroll($this->norte, $lead); // mesmo aluno: duplicada (R-13)
        $this->enroll($this->sul)->update(['status' => 'Cancelada']); // R-12
        // Antiga reativada durante o desafio: muda "data", mas não conta (R-11).
        $antiga->update(['status' => 'Ativa', 'data' => now()]);
        MatriculaAudit::query()->create(['matricula_id' => $antiga->id, 'acao' => 'Reativada', 'status' => 'Ativa']);

        $this->travelTo(Carbon::parse('2026-12-08 11:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Norte' => 1, 'Unidade Leste' => 0, 'Unidade Sul' => 0], $this->values($placar));
        $this->assertSame(1, $placar['descartes']['duplicadas']);
        $this->assertSame(1, $placar['descartes']['canceladas']);
        $this->assertSame(1, $placar['descartes']['reativadas_fora_do_periodo']);
        $this->assertSame(3, $placar['rows'][0]['pontos']);
        $this->assertSame(0, $placar['rows'][1]['pontos']);
    }

    public function test_imported_and_late_visits_do_not_count(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->visit($this->sul, '2026-12-08');
        $this->visit($this->sul, '2026-12-08');
        $this->visit($this->norte, '2026-12-08');
        $this->visit($this->norte, '2026-12-08', 'Planilha Google');
        $this->visit($this->norte, '2026-12-07', 'Importação histórica');
        $this->visit($this->leste, '2026-11-30'); // data fora do período

        $this->travelTo(Carbon::parse('2026-12-13 10:00:00')); // depois da janela de conferência
        $this->visit($this->norte, '2026-12-11');
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Sul' => 2, 'Unidade Norte' => 1, 'Unidade Leste' => 0], $this->values($placar));
        $this->assertSame(2, $placar['descartes']['importadas']);
        $this->assertSame(1, $placar['descartes']['lancadas_fora_do_prazo']);
        // 11/12 23:59:59 em Brasília, como instante UTC.
        $this->assertSame('2026-12-12 02:59:59', $placar['terminou_em']?->toDateTimeString());
    }

    public function test_race_ends_when_the_podium_is_full_and_scores_only_finishers(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CORRIDA, alvo: 2, pontos: 3);

        foreach ([['norte', '09:00'], ['sul', '09:10'], ['norte', '09:20'], ['sul', '09:30'], ['leste', '09:40'], ['leste', '09:50']] as [$unit, $time]) {
            $this->travelTo(Carbon::parse("2026-12-08 {$time}:00"));
            $this->enroll($this->{$unit});
        }

        $this->travelTo(Carbon::parse('2026-12-08 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame('2026-12-08 09:50:00', $placar['terminou_em']?->toDateTimeString());
        $this->assertSame(['Unidade Norte', 'Unidade Sul', 'Unidade Leste'], array_column($placar['rows'], 'rotulo'));
        $this->assertSame([3, 2, 1], array_column($placar['rows'], 'pontos'));
        app(ChallengeScoreboard::class)->apurar($desafio);
        $this->assertSame(Desafio::STATUS_APURACAO, $desafio->fresh()->status());
    }

    public function test_first_enrollment_race_ends_at_the_first_enrollment(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CORRIDA, alvo: 1, pontos: 1);

        $this->travelTo(Carbon::parse('2026-12-08 10:42:00'));
        $this->enroll($this->sul);
        $this->travelTo(Carbon::parse('2026-12-08 11:00:00'));
        $this->enroll($this->norte);
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame('Unidade Sul', $placar['rows'][0]['rotulo']);
        $this->assertSame([1, 0, 0], array_column($placar['rows'], 'pontos'));
        $this->assertSame(0, $placar['rows'][1]['valor'], 'Depois do término nada mais conta.');
    }

    public function test_result_is_frozen_after_the_review_window_and_feeds_the_monthly_ranking(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS, pontos: 3);
        $desafio->update(['fim' => '2026-12-08 10:00:00']);
        $this->travelTo(Carbon::parse('2026-12-08 09:30:00'));
        $this->enroll($this->leste);

        // Fim às 10:00 de Brasília (13:00 UTC): a conferência vai até 13:00 UTC do dia seguinte.
        $this->travelTo(Carbon::parse('2026-12-09 12:59:00'));
        $this->artisan('desafios:apurar')->assertSuccessful();
        $this->assertNull($desafio->fresh()->congelado_em, 'Ainda na janela de conferência.');

        $this->travelTo(Carbon::parse('2026-12-09 13:15:00'));
        $this->artisan('desafios:apurar')->assertSuccessful();
        $desafio->refresh();
        $this->assertNotNull($desafio->congelado_em);
        $this->assertSame(Desafio::STATUS_ENCERRADO, $desafio->status());

        // Nada muda depois de congelado.
        $this->enroll($this->norte);
        app(ChallengeScoreboard::class)->apurar($desafio);
        $this->assertSame(1, DesafioResultado::query()->where('desafio_id', $desafio->id)->where('posicao', 1)->count());
        $this->assertSame($this->leste->id, DesafioResultado::query()->where('posicao', 1)->value('unidade_id'));

        $ranking = app(MonthlyRanking::class)->build(now());
        $this->assertSame('Unidade Leste', $ranking[0]['nome']);
        $this->assertSame(3, $ranking[0]['pontos']);
        $this->assertSame(1, $ranking[0]['vitorias']);
    }

    public function test_monthly_ranking_sums_unit_points_of_challenges_that_consider_sellers(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 12:00:00'));
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_LEAD_VISITA, pontos: 5);
        $desafio->forceFill(['por_vendedor' => true, 'congelado_em' => now()])->save();

        $ana = Vendedor::query()->create(['unidade_id' => $this->leste->id, 'nome' => 'Ana']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Bia']);
        $caio = Vendedor::query()->create(['unidade_id' => $this->leste->id, 'nome' => 'Caio']);

        // Os pontos da unidade ficam na linha do melhor vendedor dela; as demais têm 0.
        foreach ([[$this->leste, $ana, 1, 5], [$this->norte, $bia, 2, 3], [$this->leste, $caio, 3, 0]] as [$unit, $seller, $position, $points]) {
            DesafioResultado::query()->create([
                'desafio_id' => $desafio->id,
                'unidade_id' => $unit->id,
                'vendedor_id' => $seller->id,
                'rotulo' => $seller->nome,
                'posicao' => $position,
                'valor' => 1,
                'pontos' => $points,
                'registros' => [],
            ]);
        }

        $ranking = collect(app(MonthlyRanking::class)->build(now()))->keyBy('unidade_id');

        $this->assertSame(5, $ranking[$this->leste->id]['pontos']);
        $this->assertSame(1, $ranking[$this->leste->id]['vitorias']);
        $this->assertSame(3, $ranking[$this->norte->id]['pontos']);
        $this->assertSame(0, $ranking[$this->norte->id]['vitorias']);
        $this->assertSame(0, $ranking[$this->sul->id]['pontos']);
        $this->assertSame(1, $ranking[$this->leste->id]['posicao']);
    }

    public function test_cancelling_an_enrollment_during_review_changes_the_winner(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CORRIDA, alvo: 1, pontos: 1);
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $errada = $this->enroll($this->norte);
        $this->travelTo(Carbon::parse('2026-12-08 11:00:00'));
        $this->enroll($this->sul);

        $this->travelTo(Carbon::parse('2026-12-08 15:00:00'));
        $errada->update(['status' => 'Cancelada']);
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame('Unidade Sul', $placar['rows'][0]['rotulo']);
        $this->assertSame('2026-12-08 11:00:00', $placar['terminou_em']?->toDateTimeString());
    }

    public function test_seller_challenge_uses_visit_seller_then_lead_seller_and_gives_no_unit_points(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MELHOR_VENDEDOR);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Bia']);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->norte, null, $ana);
        $this->enroll($this->norte, $this->lead($this->norte, $ana));
        $this->enroll($this->sul, null, $bia);
        $this->enroll($this->sul);

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Ana · Unidade Norte' => 2, 'Bia · Unidade Sul' => 1], $this->values($placar));
        $this->assertSame(1, $placar['sem_vendedor']);
        $this->assertSame([0, 0], array_column($placar['rows'], 'pontos'));
    }

    public function test_only_master_creates_and_a_today_start_begins_at_creation_time(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 14:30:00'));
        $gestor = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $payload = ['tipo' => Desafio::TIPO_CORRIDA, 'alvo' => 1, 'inicio' => '2026-12-07', 'fim' => '2026-12-07', 'pontos' => 1];

        $this->actingAs($gestor)->post(route('desafios.store'), $payload)->assertForbidden();
        $this->actingAs($master)->post(route('desafios.store'), $payload)->assertRedirect();

        $desafio = Desafio::query()->firstOrFail();
        $this->assertSame('Primeira matrícula', $desafio->titulo);
        // Hora de parede de Brasília (14:30 UTC = 11:30 BRT).
        $this->assertSame('2026-12-07 11:30:00', $desafio->inicio->toDateTimeString());
        $this->assertSame('2026-12-07 23:59:59', $desafio->fim->toDateTimeString());
        $this->assertEqualsCanonicalizing([$this->norte->id, $this->sul->id, $this->leste->id], $desafio->unidade_ids);

        $this->actingAs($master)->post(route('desafios.store'), [...$payload, 'inicio' => '2026-12-01'])
            ->assertSessionHasErrors('inicio');
    }

    public function test_weekly_crew_ties_share_the_position_and_streak_is_separate(): void
    {
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Bia']);
        $caio = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Caio']);

        // Segunda: Caio. Terça: Ana. Quarta: Ana e Bia.
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
        $this->enroll($this->sul, $this->lead($this->sul, $caio), $caio);
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $this->enroll($this->norte, $this->lead($this->norte, $ana), $ana);
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00'));
        $this->enroll($this->norte, $this->lead($this->norte, $ana), $ana);
        $this->enroll($this->sul, $this->lead($this->sul, $bia), $bia);
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00'));

        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->actingAs($master)->get(route('desafios.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('crew.0.nome', 'Ana')
                ->where('crew.0.posicao', 1)
                ->where('crew.0.empate', false)
                ->where('crew.0.sequencia', 2)
                // Bia e Caio têm 1 matrícula cada: dividem o 2º lugar.
                ->where('crew.1.nome', 'Bia')
                ->where('crew.1.posicao', 2)
                ->where('crew.1.empate', true)
                ->where('crew.1.sequencia', 1)
                ->where('crew.2.nome', 'Caio')
                ->where('crew.2.posicao', 2)
                ->where('crew.2.sequencia', 0)
                ->where('crew.2.ultima_matricula', '2026-12-07'));
    }

    public function test_everyone_sees_the_arena_and_can_comment_and_react(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);
        $vendedor = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $vendedor->unidades()->attach($this->norte);
        $outro = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $outro->unidades()->attach($this->sul);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->sul);

        $this->actingAs($vendedor)->get(route('desafios.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('desafios/index')
                ->has('challenges', 1)
                ->has('challenges.0.rows', 3)
                ->where('challenges.0.rows.0.rotulo', 'Unidade Sul')
                ->where('canManage', false));

        $this->actingAs($vendedor)->post(route('desafios.comentarios.store', $desafio), ['texto' => 'Bora, Norte!'])->assertRedirect();
        $this->actingAs($vendedor)->post(route('desafios.reacoes.store', $desafio), ['tipo' => 'foguete'])->assertRedirect();

        $this->actingAs($vendedor)->get(route('desafios.show', $desafio))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('desafios/show')
                ->has('comments', 1)
                ->where('reactions.0.total', 1)
                ->where('reactions.0.minha', true)
                ->where('audit', null));

        $this->actingAs($vendedor)->post(route('desafios.reacoes.store', $desafio), ['tipo' => 'foguete']);
        $this->assertSame(0, $desafio->reacoes()->count(), 'Reagir de novo desfaz a reação.');

        $comment = DesafioComentario::query()->firstOrFail();
        $this->actingAs($outro)->delete(route('desafios.comentarios.destroy', $comment))->assertForbidden();

        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->has('audit.rows', 3)
                ->where('audit.rows.0.registros.0.vendedor', 'Sem vendedor'));
        $this->actingAs($master)->delete(route('desafios.comentarios.destroy', $comment))->assertRedirect();
        $this->assertModelMissing($comment);
    }

    public function test_manager_receives_mission_numbers_only_for_own_units(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CORRIDA, 4);
        $desafio->update(['titulo' => 'Corrida até a Lua (4 matrículas)']);
        $gestor = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $gestor->unidades()->attach($this->norte);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->sul);
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $this->enroll($this->norte);

        $this->actingAs($gestor)->get(route('desafios.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('challenges.0.titulo', 'Corrida até a Lua')
                ->where('challenges.0.alvo', null)
                ->where('challenges.0.rows.0.valor', null)
                ->where('challenges.0.rows.0.meta', null)
                ->where('challenges.0.rows.0.progresso', 25)
                ->where('challenges.0.rows.1.unidade_id', $this->norte->id)
                ->where('challenges.0.rows.1.valor', 1)
                ->has('feed', 0));

        $this->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->where('challenge.rows.0.valor', null)
                ->has('lances', 0));

        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->where('challenge.alvo', 4)
                ->where('challenge.rows.0.valor', 1)
                ->has('lances', 2));
    }

    public function test_cancelled_challenge_gives_no_points(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CORRIDA, alvo: 1, pontos: 3);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $this->enroll($this->norte);

        $this->actingAs($master)->post(route('desafios.cancel', $desafio))->assertRedirect(route('desafios.index'));
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->artisan('desafios:apurar')->assertSuccessful();

        $this->assertNull($desafio->fresh()->congelado_em);
        $this->assertSame(0, app(MonthlyRanking::class)->build(now())[0]['pontos']);
    }

    public function test_individual_mission_scores_every_school_that_reaches_its_own_goal(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_META_UNIDADE, pontos: 3);
        $desafio->update(['metas' => [(string) $this->norte->id => 2, (string) $this->sul->id => 1, (string) $this->leste->id => 3]]);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->norte);
        $this->enroll($this->norte);
        $this->enroll($this->leste);

        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        // Norte bateu; Leste (1 de 3) fica à frente do Sul (0 de 1) pelo percentual.
        $this->assertSame(['Unidade Norte', 'Unidade Leste', 'Unidade Sul'], array_column($placar['rows'], 'rotulo'));
        $this->assertSame([2, 3, 1], array_column($placar['rows'], 'meta'));
        $this->assertSame([true, false, false], array_column($placar['rows'], 'chegou'));
        $this->assertSame([100, 33, 0], array_column($placar['rows'], 'progresso'));
        $this->assertSame([3, 0, 0], array_column($placar['rows'], 'pontos'));
        $this->assertNull($placar['terminou_em']);

        $this->enroll($this->sul);
        $placar = app(ChallengeScoreboard::class)->compute($desafio);
        $this->assertSame([3, 3, 0], array_column($placar['rows'], 'pontos'), 'Várias escolas pontuam na individual.');
        $this->assertSame(['Unidade Norte', 'Unidade Sul', 'Unidade Leste'], array_column($placar['rows'], 'rotulo'));
    }

    public function test_individual_mission_ends_early_when_every_school_reaches_its_goal_and_counts_as_wins(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_META_UNIDADE, pontos: 5);
        $desafio->update([
            'unidade_ids' => [$this->norte->id, $this->sul->id],
            'metas' => [(string) $this->norte->id => 1, (string) $this->sul->id => 1],
        ]);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->enroll($this->norte);
        $this->travelTo(Carbon::parse('2026-12-08 09:30:00'));
        $this->enroll($this->sul);

        $this->travelTo(Carbon::parse('2026-12-09 10:00:00'));
        $this->artisan('desafios:apurar')->assertSuccessful();
        $desafio->refresh();
        $this->assertSame('2026-12-08 09:30:00', $desafio->terminou_em?->toDateTimeString());
        $this->assertNotNull($desafio->congelado_em);

        $frozen = app(ChallengeScoreboard::class)->frozenRows($desafio);
        $this->assertSame([true, true], array_column($frozen, 'chegou'));
        $this->assertSame([1, 1], array_column($frozen, 'meta'));

        $ranking = collect(app(MonthlyRanking::class)->build(now()))->keyBy('nome');
        $this->assertSame(5, $ranking['Unidade Norte']['pontos']);
        $this->assertSame(5, $ranking['Unidade Sul']['pontos']);
        $this->assertSame(1, $ranking['Unidade Sul']['vitorias'], 'Meta batida conta como vitória.');
        $this->assertSame(0, $ranking['Unidade Leste']['pontos']);
    }

    public function test_master_sets_school_goals_and_launches_an_individual_mission(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 14:30:00'));
        $gestor = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $goals = ['metas' => [
            ['unidade_id' => $this->norte->id, 'semanal' => 4, 'mensal' => 15],
            ['unidade_id' => $this->sul->id, 'semanal' => 2, 'mensal' => null],
        ]];

        $this->actingAs($gestor)->put(route('desafios.metas.update'), $goals)->assertForbidden();
        $this->actingAs($master)->put(route('desafios.metas.update'), $goals)->assertRedirect();
        $this->assertSame(4, $this->norte->fresh()->meta_semanal);
        $this->assertSame(15, $this->norte->fresh()->meta_mensal);
        $this->assertNull($this->sul->fresh()->meta_mensal);

        Campanha::query()->create(['unidade_id' => $this->norte->id, 'inicio' => '2026-11-01', 'fim' => '2027-02-28', 'meta' => 120]);
        $this->actingAs($master)->get(route('desafios.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('goals.0.nome', 'Unidade Leste')
                ->where('goals.1.semanal', 4)
                ->where('goals.1.geral', 120)
                ->where('goals.1.geral_fim', '2027-02-28'));

        $this->actingAs($master)->post(route('desafios.store'), [
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'referencia' => 'semana',
            'metas' => [$this->norte->id => 4, $this->sul->id => 2, $this->leste->id => null],
            'inicio' => '2026-12-07',
            'fim' => '2026-12-13',
            'pontos' => 3,
        ])->assertRedirect();

        $desafio = Desafio::query()->firstOrFail();
        $this->assertSame('Meta da semana', $desafio->titulo);
        $this->assertTrue($desafio->individual());
        $this->assertEqualsCanonicalizing([$this->norte->id, $this->sul->id], $desafio->unidade_ids);
        $this->assertSame(4, $desafio->metaDe($this->norte->id));
        $this->assertNull($desafio->metaDe($this->leste->id));

        $this->actingAs($master)->post(route('desafios.store'), [
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'metas' => [$this->norte->id => 0],
            'inicio' => '2026-12-07',
            'fim' => '2026-12-13',
            'pontos' => 3,
        ])->assertSessionHasErrors('metas');

        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->where('challenge.modo', 'individual')
                ->has('challenge.rows', 2)
                ->where('challenge.rows.0.meta', 4));
    }

    public function test_individual_mission_can_measure_visits_instead_of_enrollments(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00'));
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $this->actingAs($master)->post(route('desafios.store'), [
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'metrica' => Desafio::METRICA_VISITAS,
            'referencia' => 'semana',
            'metas' => [$this->norte->id => 2, $this->sul->id => 1],
            'inicio' => '2026-12-07',
            'fim' => '2026-12-11',
            'pontos' => 3,
        ])->assertRedirect();
        $desafio = Desafio::query()->firstOrFail();
        $this->assertSame('Meta da semana · visitas', $desafio->titulo);
        $this->assertTrue($desafio->contaVisitas());

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->visit($this->norte, '2026-12-08');
        $this->visit($this->norte, '2026-12-08');
        $this->visit($this->sul, '2026-12-08', 'Planilha Google'); // importada não conta
        $this->enroll($this->sul); // matrícula gera visita manual: conta 1 visita

        $placar = app(ChallengeScoreboard::class)->compute($desafio);
        $this->assertSame(['Unidade Norte' => 2, 'Unidade Sul' => 1], $this->values($placar));
        $this->assertSame([3, 3], array_column($placar['rows'], 'pontos'));

        $this->actingAs($master)->post(route('desafios.store'), [
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'metrica' => 'leads',
            'metas' => [$this->norte->id => 2],
            'inicio' => '2026-12-08',
            'fim' => '2026-12-11',
            'pontos' => 3,
        ])->assertSessionHasErrors('metrica');

        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page->where('challenge.unidade', 'visitas'));
    }

    public function test_retroactive_mission_counts_records_since_the_start_of_the_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $this->enroll($this->norte); // antes do lançamento, dentro do mês
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
        $this->enroll($this->norte); // mês anterior: não conta

        $this->travelTo(Carbon::parse('2026-12-07 14:30:00'));
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $payload = [
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'referencia' => 'mes',
            'metas' => [$this->norte->id => 2],
            'inicio' => '2026-12-01',
            'fim' => '2026-12-31',
            'pontos' => 5,
        ];

        $this->actingAs($master)->post(route('desafios.store'), $payload)->assertSessionHasErrors('inicio');
        $this->actingAs($master)->post(route('desafios.store'), [...$payload, 'retroativo' => true, 'inicio' => '2026-11-01', 'fim' => '2026-11-30'])
            ->assertSessionHasErrors('fim');
        $this->actingAs($master)->post(route('desafios.store'), [...$payload, 'retroativo' => true])->assertRedirect();

        $desafio = Desafio::query()->firstOrFail();
        $this->assertSame('2026-12-01 00:00:00', $desafio->inicio->toDateTimeString());

        // Sem limite de dias: início bem antigo também é aceito.
        $this->actingAs($master)->post(route('desafios.store'), [...$payload, 'retroativo' => true, 'inicio' => '2026-01-01'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-01-01 00:00:00', Desafio::query()->latest('id')->firstOrFail()->inicio->toDateTimeString());

        $this->enroll($this->norte);
        $placar = app(ChallengeScoreboard::class)->compute($desafio);
        $this->assertSame(['Unidade Norte' => 2], $this->values($placar));
        $this->assertTrue($placar['rows'][0]['chegou']);
    }

    public function test_spreadsheet_leads_marked_as_enrolled_count_by_enrollment_date(): void
    {
        $matriculado = LeadStatus::query()->create(['nome' => 'Matriculado', 'ativo' => true, 'ordem' => 11]);
        $atendendo = LeadStatus::query()->create(['nome' => 'Em contato', 'ativo' => true, 'ordem' => 2]);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);

        $planilha = fn (array $extra): Lead => Lead::query()->create([
            'unidade_id' => $this->norte->id,
            'data' => '2026-11-20',
            'responsavel' => 'Família planilha',
            'aluno' => 'Aluno planilha',
            'status_id' => $matriculado->id,
            'origem' => 'Planilha Google',
            ...$extra,
        ]);
        $planilha(['data_matricula' => '2026-12-08 00:00:00', 'vendedor_id' => $ana->id]); // conta
        $planilha(['data_matricula' => '2026-12-01 00:00:00']); // antes do período
        $planilha(['data_matricula' => '2026-12-09 00:00:00', 'status_id' => $atendendo->id]); // não está matriculada
        $planilha(['data_matricula' => null, 'data' => '2026-12-09']); // sem data de matrícula: usa a data da lead

        // Lead com matrícula no sistema conta uma vez só, pela matrícula do sistema.
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $comSistema = $planilha(['data_matricula' => '2026-12-08 00:00:00']);
        $this->enroll($this->norte, $comSistema);

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Norte' => 3, 'Unidade Leste' => 0, 'Unidade Sul' => 0], $this->values($placar));
        $fontes = array_column($placar['rows'][0]['registros'], 'fonte');
        $this->assertSame(['planilha', 'sistema', 'planilha'], $fontes);
        $this->assertSame($ana->id, $placar['rows'][0]['registros'][0]['vendedor_id']);

        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->where('audit.rows.0.registros.0.fonte', 'planilha')
                ->where('audit.rows.0.registros.0.aluno', 'Aluno planilha'));
    }

    public function test_considering_sellers_ranks_sellers_and_the_best_seller_of_each_unit_scores_for_it(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);
        $desafio->update(['por_vendedor' => true]);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $caio = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Caio']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Bia']);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        foreach ([$ana, $ana, $ana, $caio, $caio] as $seller) {
            $this->enroll($this->norte, null, $seller);
        }
        $this->enroll($this->sul, null, $bia);

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Ana · Unidade Norte' => 3, 'Caio · Unidade Norte' => 2, 'Bia · Unidade Sul' => 1], $this->values($placar));
        // Só o melhor vendedor de cada unidade pontua por ela, pela posição entre as unidades.
        $this->assertSame([3, 0, 2], array_column($placar['rows'], 'pontos'));
    }

    public function test_conversion_ranks_by_converted_volume_with_rate_as_tiebreak_and_freezes_the_base(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_VISITA_MATRICULA);
        $desafio->update(['por_vendedor' => true]);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Bia']);
        $caio = Vendedor::query()->create(['unidade_id' => $this->leste->id, 'nome' => 'Caio']);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        // Ana: 2 de 4 · Bia: 1 de 1 · Caio: 1 de 2 (mesmo volume que Bia, taxa menor).
        foreach (['Matriculado', 'Matriculado', 'Aguardando', 'Aguardando'] as $status) {
            $this->visit($this->norte, '2026-12-08', 'Planilha Google', null, $ana)->update(['status' => $status]);
        }
        $this->visit($this->sul, '2026-12-08', 'Manual', null, $bia)->update(['status' => 'Matriculado']);
        $this->visit($this->leste, '2026-12-08', 'Manual', null, $caio)->update(['status' => 'Matriculado']);
        $this->visit($this->leste, '2026-12-08', 'Manual', null, $caio);

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Ana · Unidade Norte' => 2, 'Bia · Unidade Sul' => 1, 'Caio · Unidade Leste' => 1], $this->values($placar));
        $this->assertSame([4, 1, 2], array_column($placar['rows'], 'base'));
        $this->assertSame([50.0, 100.0, 50.0], array_column($placar['rows'], 'taxa'));
        $this->assertSame([3, 2, 1], array_column($placar['rows'], 'pontos'));

        $this->travelTo(Carbon::parse('2026-12-13 03:00:00'));
        $this->assertTrue(app(ChallengeScoreboard::class)->apurar($desafio));
        $congelado = app(ChallengeScoreboard::class)->frozenRows($desafio->fresh());
        $this->assertSame([4, 1, 2], array_column($congelado, 'base'));
    }

    public function test_lead_to_visit_conversion_counts_leads_that_became_visits_for_units_without_sellers(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_LEAD_VISITA);
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));

        $comVisita = $this->lead($this->norte);
        $this->lead($this->norte);
        $this->lead($this->sul);
        $this->visit($this->norte, '2026-12-08', 'Planilha Google', $comVisita);

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Norte' => 1, 'Unidade Leste' => 0, 'Unidade Sul' => 0], $this->values($placar));
        $this->assertSame(2, $placar['rows'][0]['base']);
        $this->assertSame(50.0, $placar['rows'][0]['taxa']);
    }

    public function test_lead_to_visit_conversion_by_seller_breaks_ties_by_rate(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_LEAD_VISITA);
        $desafio->update(['por_vendedor' => true]);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $bia = Vendedor::query()->create(['unidade_id' => $this->sul->id, 'nome' => 'Bia']);
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));

        $this->visit($this->norte, '2026-12-08', 'Manual', $this->lead($this->norte, $ana));
        $this->lead($this->norte, $ana);
        $this->lead($this->norte, $ana);
        $this->visit($this->sul, '2026-12-08', 'Manual', $this->lead($this->sul, $bia));

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Bia · Unidade Sul', 'Ana · Unidade Norte'], array_column($placar['rows'], 'rotulo'));
        $this->assertSame([100.0, 33.3], array_column($placar['rows'], 'taxa'));
    }

    public function test_individual_mission_with_sellers_only_highlights_the_standout_of_each_school(): void
    {
        $desafio = Desafio::query()->create([
            'titulo' => 'Meta com destaque',
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'inicio' => '2026-12-07 08:00:00',
            'fim' => '2026-12-11 23:59:59',
            'pontos' => 3,
            'unidade_ids' => [$this->norte->id],
            'metas' => [$this->norte->id => 2],
            'metrica' => Desafio::METRICA_MATRICULAS,
            'por_vendedor' => true,
            'disputa' => Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA,
        ]);
        $ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $caio = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Caio']);
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));

        $this->enroll($this->norte, null, $ana);
        $this->enroll($this->norte, null, $caio);
        $this->visit($this->norte, '2026-12-08', 'Manual', null, $caio);

        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertCount(1, $placar['rows']);
        $this->assertSame(2, $placar['rows'][0]['valor']);
        $this->assertTrue($placar['rows'][0]['chegou']);
        $this->assertSame(3, $placar['rows'][0]['pontos']);
        // As visitas das matrículas contam como base: Ana 1 de 1; Caio 1 de 2.
        $this->assertSame('Ana', $placar['rows'][0]['destaque']['nome']);
        $this->assertSame(100.0, $placar['rows'][0]['destaque']['taxa']);
    }

    public function test_master_launches_missions_considering_sellers_and_conversion_types(): void
    {
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $payload = ['inicio' => '2026-12-07', 'fim' => '2026-12-11', 'pontos' => 3];

        $this->actingAs($master)->post(route('desafios.store'), [
            ...$payload,
            'tipo' => Desafio::TIPO_CONVERSAO_LEAD_VISITA,
            'por_vendedor' => true,
        ])->assertRedirect();

        $this->actingAs($master)->post(route('desafios.store'), [
            ...$payload,
            'tipo' => Desafio::TIPO_META_UNIDADE,
            'metas' => [$this->norte->id => 3],
            'por_vendedor' => true,
            'disputa' => Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA,
        ])->assertRedirect();

        $this->actingAs($master)->post(route('desafios.store'), [
            ...$payload,
            'tipo' => Desafio::TIPO_MELHOR_VENDEDOR,
        ])->assertSessionHasErrors('tipo');

        $geral = Desafio::query()->where('tipo', Desafio::TIPO_CONVERSAO_LEAD_VISITA)->firstOrFail();
        $this->assertTrue($geral->por_vendedor);
        $this->assertNull($geral->disputa);
        $this->assertStringContainsString('vendedores', $geral->titulo);

        $individual = Desafio::query()->where('tipo', Desafio::TIPO_META_UNIDADE)->firstOrFail();
        $this->assertTrue($individual->comDestaque());
        $this->assertSame(Desafio::DISPUTA_CONVERSAO_VISITA_MATRICULA, $individual->disputaDestaque());
    }

    public function test_brasilia_challenge_dates_reach_the_screen_as_brasilia_instants(): void
    {
        $desafio = $this->brasiliaChallenge();
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
        $this->actingAs($master)->get(route('desafios.show', $desafio))
            ->assertInertia(fn (Assert $page) => $page
                ->where('challenge.inicio', '2026-12-17T03:00:00+00:00')
                ->where('challenge.fim', '2026-12-20T02:59:59+00:00'));
    }

    public function test_system_enrollments_count_by_brasilia_time(): void
    {
        $desafio = $this->brasiliaChallenge();

        $this->travelTo(Carbon::parse('2026-12-17 01:00:00')); // 16/12 22:00 em Brasília: antes
        $this->enroll($this->norte);
        $this->travelTo(Carbon::parse('2026-12-20 01:00:00')); // 19/12 22:00 em Brasília: dentro
        $this->enroll($this->sul);

        $this->travelTo(Carbon::parse('2026-12-21 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Sul' => 1, 'Unidade Leste' => 0, 'Unidade Norte' => 0], $this->values($placar));
        $this->assertSame('2026-12-20 02:59:59', $placar['terminou_em']?->toDateTimeString());
    }

    public function test_spreadsheet_enrollment_dates_on_the_first_and_last_day_count(): void
    {
        $matriculado = LeadStatus::query()->create(['nome' => 'Matriculado', 'ativo' => true, 'ordem' => 11]);
        $desafio = $this->brasiliaChallenge();
        foreach (['2026-12-16', '2026-12-17', '2026-12-19', '2026-12-20'] as $date) {
            Lead::query()->create(['unidade_id' => $this->norte->id, 'data' => '2026-11-20', 'responsavel' => 'Família', 'status_id' => $matriculado->id, 'data_matricula' => $date]);
        }

        $this->travelTo(Carbon::parse('2026-12-21 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(2, $this->values($placar)['Unidade Norte']);
        // Data sem hora: meia-noite de Brasília.
        $this->assertSame('2026-12-17T03:00:00+00:00', $placar['rows'][0]['registros'][0]['em']);
    }

    public function test_challenge_is_active_until_midnight_in_brasilia(): void
    {
        $desafio = $this->brasiliaChallenge();

        $this->assertSame(Desafio::STATUS_AGENDADO, $desafio->status(Carbon::parse('2026-12-17 02:59:00')));
        $this->assertSame(Desafio::STATUS_ATIVO, $desafio->status(Carbon::parse('2026-12-17 03:00:00')));
        $this->assertSame(Desafio::STATUS_ATIVO, $desafio->status(Carbon::parse('2026-12-20 01:00:00'))); // 19/12 22:00
        $this->assertSame(Desafio::STATUS_APURACAO, $desafio->status(Carbon::parse('2026-12-20 03:00:00'))); // 20/12 00:00
    }

    public function test_challenge_created_at_10pm_in_brasilia_accepts_today_as_start(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 01:00:00')); // 19/12 22:00 em Brasília
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->actingAs($master)->post(route('desafios.store'), [
            'tipo' => Desafio::TIPO_MAIS_MATRICULAS, 'inicio' => '2026-12-19', 'fim' => '2026-12-19', 'pontos' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $desafio = Desafio::query()->latest('id')->firstOrFail();
        $this->assertSame('2026-12-19 22:00:00', $desafio->inicio->toDateTimeString());
        $this->assertSame(Desafio::STATUS_ATIVO, $desafio->status());
    }

    public function test_challenge_frozen_on_december_31_at_10pm_in_brasilia_counts_for_december(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);
        $desafio->forceFill(['congelado_em' => '2027-01-01 01:00:00'])->save(); // 31/12 22:00 em Brasília
        DesafioResultado::query()->create(['desafio_id' => $desafio->id, 'unidade_id' => $this->norte->id, 'rotulo' => 'Unidade Norte', 'posicao' => 1, 'valor' => 1, 'pontos' => 3, 'registros' => []]);

        $dezembro = collect(app(MonthlyRanking::class)->build(Carbon::parse('2027-01-01 01:00:00')))->keyBy('nome');
        $janeiro = collect(app(MonthlyRanking::class)->build(Carbon::parse('2027-01-01 12:00:00')))->keyBy('nome');

        $this->assertSame(3, $dezembro['Unidade Norte']['pontos']);
        $this->assertSame(0, $janeiro['Unidade Norte']['pontos']);
    }

    public function test_sheet_error_at_the_deadline_extends_it_to_the_first_successful_import(): void
    {
        // Prazo do desafio de 17 a 19/12: 20/12 23:59:59 em Brasília (21/12 02:59:59 UTC).
        $desafio = $this->sheetVisitsChallenge();
        $this->sync($this->norte, '2026-12-18 17:42:00', PlanilhaSincronizacao::SITUACAO_ERRO);
        $this->sync($this->norte, '2026-12-21 12:55:00', PlanilhaSincronizacao::SITUACAO_OK);
        $this->sync($this->norte, '2026-12-21 13:10:00', PlanilhaSincronizacao::SITUACAO_OK);
        $this->sheetLine($this->norte, 303, '111', '2026-12-19', '2026-12-21 12:55:00'); // vista na primeira importação ok
        $this->sheetLine($this->norte, 345, '222', '2026-12-19', '2026-12-21 13:10:00'); // vista numa importação posterior

        $this->travelTo(Carbon::parse('2026-12-22 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(1, $this->values($placar)['Unidade Norte']);
        $this->assertSame(1, $placar['descartes']['lancadas_fora_do_prazo']);
    }

    public function test_sheet_error_without_a_successful_import_yet_has_no_deadline(): void
    {
        $desafio = $this->sheetVisitsChallenge();
        $this->sync($this->norte, '2026-12-18 17:42:00', PlanilhaSincronizacao::SITUACAO_ERRO);
        $this->sheetLine($this->norte, 303, '111', '2026-12-19', '2026-12-22 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-22 12:00:00'));

        $this->assertSame(1, $this->values(app(ChallengeScoreboard::class)->compute($desafio))['Unidade Norte']);
    }

    public function test_sheet_error_resolved_before_the_deadline_keeps_the_24_hour_limit(): void
    {
        $desafio = $this->sheetVisitsChallenge();
        $this->sync($this->norte, '2026-12-18 17:42:00', PlanilhaSincronizacao::SITUACAO_ERRO);
        $this->sync($this->norte, '2026-12-20 10:00:00', PlanilhaSincronizacao::SITUACAO_OK);
        $this->sheetLine($this->norte, 303, '111', '2026-12-19', '2026-12-21 05:00:00');

        $this->travelTo(Carbon::parse('2026-12-22 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(0, $this->values($placar)['Unidade Norte']);
        $this->assertSame(1, $placar['descartes']['lancadas_fora_do_prazo']);
    }

    public function test_unit_without_sheet_errors_keeps_the_24_hour_limit(): void
    {
        $desafio = $this->sheetVisitsChallenge();
        // Erro só em outra unidade não estende o prazo desta.
        $this->sync($this->sul, '2026-12-18 17:42:00', PlanilhaSincronizacao::SITUACAO_ERRO);
        $this->sync($this->norte, '2026-12-19 10:00:00', PlanilhaSincronizacao::SITUACAO_OK);
        $this->sheetLine($this->norte, 303, '111', '2026-12-19', '2026-12-21 02:30:00'); // dentro
        $this->sheetLine($this->norte, 345, '222', '2026-12-19', '2026-12-21 03:30:00'); // depois

        $this->travelTo(Carbon::parse('2026-12-22 12:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(1, $this->values($placar)['Unidade Norte']);
        $this->assertSame(1, $placar['descartes']['lancadas_fora_do_prazo']);
    }

    private function sheetVisitsChallenge(): Desafio
    {
        $this->norte->forceFill(['planilha_google_id' => 'planilha-norte'])->save();
        $this->sul->forceFill(['planilha_google_id' => 'planilha-sul'])->save();
        $desafio = $this->brasiliaChallenge();
        $desafio->update(['tipo' => Desafio::TIPO_MAIS_VISITAS]);

        return $desafio;
    }

    private function sync(Unidade $unit, string $at, string $situacao): void
    {
        PlanilhaSincronizacao::query()->create([
            'unidade_id' => $unit->id,
            'executada_em' => $at,
            'situacao' => $situacao,
            'erro' => $situacao === PlanilhaSincronizacao::SITUACAO_ERRO ? 'A planilha não contém a coluna obrigatória "Hora Visita".' : null,
            'criadas' => 0,
            'completadas' => 0,
            'linhas_irregulares' => [],
        ]);
    }

    private function sheetLine(Unidade $unit, int $linha, string $contato, string $dataVisita, string $vista): void
    {
        PlanilhaLinha::query()->create([
            'unidade_id' => $unit->id,
            'linha' => $linha,
            'contato' => $contato,
            'data_contato' => '2026-12-10',
            'data_visita' => $dataVisita,
            'status' => 'Em contato',
            'visita_vista_em' => $vista,
        ]);
    }

    private function brasiliaChallenge(): Desafio
    {
        return Desafio::query()->create([
            'titulo' => 'Teste Brasília',
            'tipo' => Desafio::TIPO_MAIS_MATRICULAS,
            'inicio' => '2026-12-17 00:00:00',
            'fim' => '2026-12-19 23:59:59',
            'pontos' => 3,
            'unidade_ids' => [$this->norte->id, $this->sul->id, $this->leste->id],
        ]);
    }

    private function challenge(string $tipo, ?int $alvo = null, int $pontos = 3): Desafio
    {
        return Desafio::query()->create([
            'titulo' => 'Teste',
            'tipo' => $tipo,
            'alvo' => $alvo,
            'inicio' => '2026-12-07 08:00:00',
            'fim' => '2026-12-11 23:59:59',
            'pontos' => $pontos,
            'unidade_ids' => [$this->norte->id, $this->sul->id, $this->leste->id],
        ]);
    }

    private function lead(Unidade $unit, ?Vendedor $seller = null): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $unit->id,
            'vendedor_id' => $seller?->id,
            'data' => now(),
            'responsavel' => 'Família teste',
        ]);
    }

    private function visit(Unidade $unit, string $date, ?string $fonte = 'Manual', ?Lead $lead = null, ?Vendedor $seller = null): Visita
    {
        return Visita::query()->create([
            'unidade_id' => $unit->id,
            'lead_id' => $lead?->id,
            'vendedor_id' => $seller?->id,
            'data' => $date,
            'responsavel' => 'Família teste',
            'status' => 'Aguardando',
            'fonte' => $fonte,
        ]);
    }

    private function enroll(Unidade $unit, ?Lead $lead = null, ?Vendedor $seller = null): Matricula
    {
        $visit = $this->visit($unit, now()->toDateString(), 'Manual', $lead, $seller);

        return Matricula::query()->create([
            'unidade_id' => $unit->id,
            'lead_id' => $lead?->id,
            'visita_id' => $visit->id,
            'data' => now(),
            'status' => 'Ativa',
        ]);
    }

    /**
     * @param  array{rows: list<array{rotulo: string, valor: int}>}  $placar
     * @return array<string, int>
     */
    private function values(array $placar): array
    {
        return collect($placar['rows'])->mapWithKeys(fn (array $row): array => [$row['rotulo'] => $row['valor']])->all();
    }
}
