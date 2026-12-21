<?php

namespace Tests\Feature;

use App\Models\Desafio;
use App\Models\DesafioResultado;
use App\Models\Lead;
use App\Models\Matricula;
use App\Models\PlanilhaLinha;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\Desafios\ChallengeScoreboard;
use App\Support\Desafios\SheetRefresher;
use App\Support\SheetSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Visitas e conversões pela "Data Visita" da planilha (D-069).
 */
class ConversaoDataVisitaTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $norte;

    private Unidade $sul;

    private Vendedor $ana;

    private Vendedor $bia;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00'));
        $this->norte = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $this->sul = Unidade::query()->create(['nome' => 'Unidade Sul']);
        $this->norte->forceFill(['planilha_google_id' => 'planilha-norte'])->save();
        $this->sul->forceFill(['planilha_google_id' => 'planilha-sul'])->save();
        $this->ana = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Ana']);
        $this->bia = Vendedor::query()->create(['unidade_id' => $this->norte->id, 'nome' => 'Bia']);
        // A apuração não baixa planilhas nos testes, salvo quando o teste pede.
        $this->refresherReturns(true);
    }

    public function test_visit_counts_by_visit_date_with_any_status_and_once_per_family_visit(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);

        $this->line($this->norte, 2, '111', '2026-12-01', '2026-12-08', status: 'Agendado'); // contato antes, visita dentro
        $this->line($this->norte, 3, '222', '2026-12-08', '2026-12-05'); // visita antes
        $this->line($this->norte, 4, '333', '2026-12-08', '2026-12-15'); // visita depois
        $this->line($this->norte, 5, '444', '2026-12-02', '2026-12-09', aluno: 'Irmão 1');
        $this->line($this->norte, 6, '444', '2026-12-02', '2026-12-09', aluno: 'Irmão 2'); // mesma visita: 1
        $this->line($this->norte, 7, '555', '2026-12-02', '2026-12-09');
        $this->line($this->norte, 8, '555', '2026-12-02', '2026-12-10'); // outra data: 2
        $this->line($this->norte, 9, null, '2026-12-02', '2026-12-09');
        $this->line($this->norte, 10, null, '2026-12-02', '2026-12-09'); // sem contato: cada uma conta
        $this->line($this->sul, 2, '666', '2026-12-08', null); // só contato

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Norte' => 6, 'Unidade Sul' => 0], $this->values($placar));
        $registros = collect($placar['rows'][0]['registros']);
        $this->assertSame([ChallengeScoreboard::FONTE_LINHA], $registros->pluck('fonte')->unique()->values()->all());
        $this->assertSame('Irmão 1, Irmão 2 · linha 5, 6', $registros->firstWhere('id', PlanilhaLinha::query()->where('linha', 6)->value('id'))['aluno']);
        $this->assertArrayNotHasKey('importadas', $placar['descartes']);
    }

    public function test_visit_launched_up_to_24_hours_after_the_end_counts_in_brasilia_time(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);

        // Fim: 11/12 23:59:59 em Brasília; prazo: 12/12 23:59:59 em Brasília (13/12 02:59:59 UTC).
        $this->line($this->sul, 2, '111', '2026-12-01', '2026-12-11', seen: '2026-12-13 02:30:00');
        $this->line($this->sul, 3, '222', '2026-12-01', '2026-12-11', seen: '2026-12-13 03:30:00');

        $this->travelTo(Carbon::parse('2026-12-14 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Unidade Sul' => 1, 'Unidade Norte' => 0], $this->values($placar));
        $this->assertSame(1, $placar['descartes']['lancadas_fora_do_prazo']);
        // Lançada depois do dia: fica no fim do dia da visita.
        $this->assertSame('2026-12-12T02:59:59+00:00', $placar['rows'][0]['registros'][0]['em']);
    }

    public function test_visit_removed_from_the_sheet_stops_counting(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);
        $row = ['linha' => 2, 'data_contato' => '2026-12-01', 'data_visita' => '2026-12-08', 'vendedor_id' => null, 'contato' => '111', 'aluno' => 'Pedro', 'status' => 'Em contato'];

        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        app(SheetSnapshot::class)->replace($this->norte->id, [$row], now());
        $this->assertSame(1, $this->values(app(ChallengeScoreboard::class)->compute($desafio))['Unidade Norte']);

        // Data corrigida para fora do período.
        app(SheetSnapshot::class)->replace($this->norte->id, [[...$row, 'data_visita' => '2026-12-14']], now());
        $this->assertSame(0, $this->values(app(ChallengeScoreboard::class)->compute($desafio))['Unidade Norte']);

        app(SheetSnapshot::class)->replace($this->norte->id, [$row], now());
        app(SheetSnapshot::class)->replace($this->norte->id, [], now());
        $this->assertSame(0, $this->values(app(ChallengeScoreboard::class)->compute($desafio))['Unidade Norte']);
    }

    public function test_lead_to_visit_rate_uses_contacts_united_with_visits_and_never_exceeds_100(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_LEAD_VISITA);

        $this->line($this->norte, 2, '111', '2026-12-08', '2026-12-08');
        $this->line($this->norte, 3, '111', '2026-12-08', '2026-12-10'); // mesma família, duas visitas
        $this->line($this->norte, 4, '222', '2026-12-01', '2026-12-09'); // contato antes do período
        $this->line($this->norte, 5, '333', '2026-12-09', null); // contato sem visita
        $this->line($this->norte, 6, '333', '2026-12-09', null); // irmão: mesma família
        $this->line($this->norte, 7, '444', '2026-12-09', '2026-12-20'); // visita fora: só contato
        // Sul: todas as famílias visitaram duas vezes; a taxa fica em 100%.
        $this->line($this->sul, 2, '555', '2026-12-08', '2026-12-08');
        $this->line($this->sul, 3, '555', '2026-12-08', '2026-12-09');

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);
        $rows = collect($placar['rows'])->keyBy('rotulo');

        $this->assertSame(3, $rows['Unidade Norte']['valor']);
        $this->assertSame(5, $rows['Unidade Norte']['base']);
        $this->assertSame(60.0, $rows['Unidade Norte']['taxa']);
        $this->assertSame(2, $rows['Unidade Sul']['valor']);
        $this->assertSame(100.0, $rows['Unidade Sul']['taxa']);
    }

    public function test_visit_to_enrollment_counts_siblings_once_and_uses_sheet_status_or_system_enrollment(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_CONVERSAO_VISITA_MATRICULA);

        $this->line($this->norte, 2, '111', '2026-12-01', '2026-12-08', status: 'Matriculado', aluno: 'Irmão 1');
        $this->line($this->norte, 3, '111', '2026-12-01', '2026-12-08', status: 'Em contato', aluno: 'Irmão 2');
        $this->line($this->sul, 2, '11988887777', '2026-12-01', '2026-12-09');
        $this->line($this->sul, 3, '11977776666', '2026-12-01', '2026-12-09');
        $lead = Lead::query()->create(['unidade_id' => $this->sul->id, 'responsavel' => 'Família', 'telefone' => '(11) 98888-7777', 'data' => now()]);
        $visit = Visita::query()->create(['unidade_id' => $this->sul->id, 'lead_id' => $lead->id, 'data' => '2026-12-09', 'responsavel' => 'Família', 'status' => 'Aguardando']);
        Matricula::query()->create(['unidade_id' => $this->sul->id, 'lead_id' => $lead->id, 'visita_id' => $visit->id, 'data' => '2026-12-10', 'status' => 'Ativa']);

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);
        $rows = collect($placar['rows'])->keyBy('rotulo');

        $this->assertSame([1, 1], [$rows['Unidade Norte']['valor'], $rows['Unidade Norte']['base']]);
        $this->assertSame([1, 2], [$rows['Unidade Sul']['valor'], $rows['Unidade Sul']['base']]);
    }

    public function test_most_visits_by_seller_uses_the_attendant_of_the_bottom_line(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);
        $desafio->update(['por_vendedor' => true]);

        $this->line($this->norte, 2, '111', '2026-12-01', '2026-12-08', $this->bia);
        $this->line($this->norte, 3, '111', '2026-12-01', '2026-12-08', $this->ana); // mais de baixo: Ana
        $this->line($this->norte, 4, '222', '2026-12-01', '2026-12-08', $this->bia);
        $this->line($this->norte, 5, '333', '2026-12-01', '2026-12-08'); // sem atendente: só a unidade

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertSame(['Ana · Unidade Norte' => 1, 'Bia · Unidade Norte' => 1], $this->values($placar));
        $this->assertSame(1, $placar['sem_vendedor']);
    }

    public function test_individual_visit_mission_counts_sheet_visits_and_ends_early_by_visit_date(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_META_UNIDADE);
        $desafio->update(['metrica' => Desafio::METRICA_VISITAS, 'metas' => [$this->norte->id => 2, $this->sul->id => 1]]);
        // Importada da planilha no sistema: não conta mais pelo sistema, só pela linha.
        Visita::query()->create(['unidade_id' => $this->norte->id, 'data' => '2026-12-08', 'responsavel' => 'X', 'status' => 'Aguardando', 'fonte' => 'Planilha Google']);

        $this->line($this->norte, 2, '111', '2026-12-01', '2026-12-08', seen: '2026-12-08 13:00:00');
        $this->line($this->norte, 3, '222', '2026-12-01', '2026-12-09', seen: '2026-12-09 14:00:00');
        $this->line($this->sul, 2, '333', '2026-12-01', '2026-12-08', seen: '2026-12-09 20:00:00'); // vista no dia seguinte

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $placar = app(ChallengeScoreboard::class)->compute($desafio);

        $this->assertEquals(['Unidade Norte' => 2, 'Unidade Sul' => 1], $this->values($placar));
        // Termina quando a última escola bate a meta: 09/12, 11:00 em Brasília (14:00 UTC).
        $this->assertSame('2026-12-09 14:00:00', $placar['terminou_em']?->toDateTimeString());
        $this->assertSame('2026-12-09T02:59:59+00:00', collect($placar['rows'])->firstWhere('rotulo', 'Unidade Sul')['registros'][0]['em']);
    }

    public function test_freeze_waits_for_the_launch_deadline_and_for_every_sheet_to_sync(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);
        $this->line($this->norte, 2, '111', '2026-12-01', '2026-12-09');

        // Ainda antes de 12/12 23:59:59 em Brasília (13/12 02:59:59 UTC).
        $this->travelTo(Carbon::parse('2026-12-13 01:00:00'));
        $this->assertFalse(app(ChallengeScoreboard::class)->apurar($desafio));

        $this->travelTo(Carbon::parse('2026-12-13 04:00:00'));
        $this->refresherReturns(false);
        $this->assertFalse(app(ChallengeScoreboard::class)->apurar($desafio));
        $this->assertNull($desafio->fresh()->congelado_em);

        $this->refresherReturns(true);
        $this->assertTrue(app(ChallengeScoreboard::class)->apurar($desafio));
        $this->assertSame(1, DesafioResultado::query()->where('unidade_id', $this->norte->id)->value('valor'));
    }

    public function test_sheet_read_failure_prevents_freezing(): void
    {
        $this->app->forgetInstance(SheetRefresher::class);
        $this->app->offsetUnset(SheetRefresher::class);
        config(['services.google_sheets.credentials' => storage_path('app/private/nao-existe.json')]);
        $desafio = $this->challenge(Desafio::TIPO_MAIS_MATRICULAS);

        $this->travelTo(Carbon::parse('2026-12-14 10:00:00'));
        $this->assertFalse(app(ChallengeScoreboard::class)->apurar($desafio));
        $this->assertNull($desafio->fresh()->congelado_em);
    }

    public function test_reapurar_shows_before_and_after_and_only_writes_without_dry_run(): void
    {
        $desafio = $this->challenge(Desafio::TIPO_MAIS_VISITAS);
        $desafio->forceFill(['terminou_em' => '2026-12-11 23:59:59', 'congelado_em' => '2026-12-13 00:00:00'])->save();
        foreach ([$this->norte, $this->sul] as $unit) {
            DesafioResultado::query()->create(['desafio_id' => $desafio->id, 'unidade_id' => $unit->id, 'rotulo' => $unit->nome, 'posicao' => 1, 'valor' => 0, 'pontos' => 0, 'registros' => []]);
        }

        // O retrato foi criado depois do desafio: vale o created_at da visita no sistema.
        $this->line($this->norte, 2, '11911111111', '2026-12-01', '2026-12-09', seen: '2026-12-21 10:00:00');
        $this->line($this->norte, 3, '11922222222', '2026-12-01', '2026-12-10', seen: '2026-12-21 10:00:00', aluno: 'Sem par');
        $this->line($this->norte, 4, '11933333333', '2026-12-01', '2026-12-10', seen: '2026-12-21 10:00:00');
        $this->line($this->sul, 2, '11944444444', '2026-12-01', null); // sul sem visitas, mas com retrato
        $this->systemVisit($this->norte, '2026-12-09', '(11) 91111-1111', '2026-12-09 15:00:00');
        $this->systemVisit($this->norte, '2026-12-10', '(11) 93333-3333', '2026-12-15 15:00:00'); // lançada fora do prazo

        $this->travelTo(Carbon::parse('2026-12-21 12:00:00'));
        $this->artisan('desafios:reapurar', ['id' => $desafio->id, '--dry-run' => true])
            ->expectsOutputToContain('Sem par')
            ->expectsOutputToContain('Simulação')
            ->assertSuccessful();
        $this->assertSame(0, DesafioResultado::query()->where('unidade_id', $this->norte->id)->value('valor'));

        $this->artisan('desafios:reapurar', ['id' => $desafio->id])->assertSuccessful();
        $this->assertSame(2, DesafioResultado::query()->where('unidade_id', $this->norte->id)->value('valor'));
        $this->assertSame(3, DesafioResultado::query()->where('unidade_id', $this->norte->id)->value('pontos'));
        $this->assertSame('2026-12-13 00:00:00', $desafio->fresh()->congelado_em?->toDateTimeString());
    }

    public function test_manager_panel_counts_visits_by_visit_date_and_line_attendant(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00'));
        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->norte);
        // No sistema a visita está com a data do contato; não conta.
        Visita::query()->create(['unidade_id' => $this->norte->id, 'vendedor_id' => $this->bia->id, 'data' => '2026-12-08', 'responsavel' => 'X', 'status' => 'Aguardando', 'fonte' => 'Planilha Google']);

        $this->line($this->norte, 2, '111', '2026-11-20', '2026-12-08', $this->ana, status: 'Matriculado');
        $this->line($this->norte, 3, '111', '2026-11-20', '2026-12-08', $this->ana); // irmão
        $this->line($this->norte, 4, '222', '2026-12-08', '2026-12-09', $this->bia);
        $this->line($this->norte, 5, '333', '2026-12-08', '2026-11-30', $this->bia); // semana anterior

        $this->actingAs($manager)->get(route('painel-gestor'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('totals.current.visits', 2)
                ->where('totals.previous.visits', 1)
                ->where('team.0.nome', 'Ana')
                ->where('team.0.visits', 1)
                ->where('team.0.matriculou.feitos', 1)
                ->where('team.1.visits', 1)
                ->where('teamTotal.matriculou.total', 2));
    }

    private function refresherReturns(bool $ok): void
    {
        $this->app->instance(SheetRefresher::class, new class($ok) extends SheetRefresher
        {
            public function __construct(private readonly bool $ok) {}

            public function refresh(array $unitIds): bool
            {
                return $this->ok;
            }
        });
    }

    private function challenge(string $tipo): Desafio
    {
        return Desafio::query()->create([
            'titulo' => 'Teste',
            'tipo' => $tipo,
            'inicio' => '2026-12-07 00:00:00',
            'fim' => '2026-12-11 23:59:59',
            'pontos' => 3,
            'unidade_ids' => [$this->norte->id, $this->sul->id],
        ]);
    }

    private function line(
        Unidade $unit,
        int $linha,
        ?string $contato,
        ?string $dataContato,
        ?string $dataVisita,
        ?Vendedor $seller = null,
        string $status = 'Em contato',
        ?string $seen = null,
        ?string $aluno = null,
    ): PlanilhaLinha {
        return PlanilhaLinha::query()->create([
            'unidade_id' => $unit->id,
            'linha' => $linha,
            'contato' => $contato,
            'data_contato' => $dataContato,
            'data_visita' => $dataVisita,
            'vendedor_id' => $seller?->id,
            'status' => $status,
            'aluno' => $aluno,
            'visita_vista_em' => $dataVisita === null ? null : ($seen ?? $dataVisita.' 12:00:00'),
        ]);
    }

    private function systemVisit(Unidade $unit, string $date, string $phone, string $createdAt): Visita
    {
        $visit = Visita::query()->create(['unidade_id' => $unit->id, 'data' => $date, 'responsavel' => 'X', 'telefone' => $phone, 'status' => 'Aguardando', 'fonte' => 'Planilha Google']);
        $visit->forceFill(['created_at' => $createdAt])->save();

        return $visit;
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
