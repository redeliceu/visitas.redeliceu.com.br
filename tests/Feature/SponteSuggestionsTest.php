<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\MatriculaConferencia;
use App\Models\SponteMatricula;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Sponte\SponteKeys;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * D-067: sugestão do contrato do Sponte na conferência de matrícula (só sugere).
 */
class SponteSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    /** Arquivo SQLite que faz o papel da base de uma unidade. */
    private string $base;

    private Unidade $unit;

    private LeadStatus $enrolled;

    private User $alice;

    private Vendedor $aliceSeller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = (string) tempnam(sys_get_temp_dir(), 'sponte-');
        config([
            'database.connections.sponte' => ['driver' => 'sqlite', 'database' => $this->base, 'prefix' => ''],
            'services.sponte.ano_letivo' => 2027,
            'services.sponte.chave_segredo' => 'segredo-de-teste',
            'services.sponte.sugestoes_enabled' => true,
        ]);
        Schema::connection('sponte')->create('vw_visitas_matriculas', function (Blueprint $table) {
            $table->unsignedBigInteger('contrato_id');
            $table->unsignedBigInteger('aluno_id')->nullable();
            $table->date('data_matricula')->nullable();
            $table->date('data_inicio')->nullable();
            $table->string('tipo')->nullable();
            $table->string('situacao')->nullable();
        });
        // Faz o papel da view com hash (database/sql/sponte_view_chaves.sql).
        Schema::connection('sponte')->create('vw_visitas_matricula_chaves', function (Blueprint $table) {
            $table->unsignedBigInteger('contrato_id');
            foreach (['chave_nome_nasc', 'chave_nome', 'chave_tel1', 'chave_tel2', 'chave_email'] as $column) {
                $table->string($column)->nullable();
            }
        });

        $this->unit = Unidade::query()->create(['nome' => 'Colégio Norte']);
        $this->unit->forceFill(['sponte_banco' => $this->base])->save();
        LeadStatus::query()->create(['nome' => 'Em contato', 'ordem' => 1]);
        $this->enrolled = LeadStatus::query()->create(['nome' => 'Matriculado', 'ordem' => 2]);
        $this->alice = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $this->alice->unidades()->attach($this->unit);
        $this->aliceSeller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'user_id' => $this->alice->id, 'nome' => 'Alice']);
    }

    protected function tearDown(): void
    {
        DB::purge('sponte');
        @unlink($this->base);

        parent::tearDown();
    }

    public function test_keys_normalize_names_phones_and_emails(): void
    {
        $this->assertSame('ana', SponteKeys::firstName('  Ana Júlia Souza'));
        $this->assertSame('icaro', SponteKeys::firstName('ÍCARO'));
        $this->assertNull(SponteKeys::firstName('  '));
        $this->assertSame('1187654321', SponteKeys::phone('+55 (11) 98765-4321'));
        $this->assertSame('1187654321', SponteKeys::phone('(11) 8765-4321'));
        $this->assertNull(SponteKeys::phone('4321'));
        $this->assertSame('mae@exemplo.com', SponteKeys::email(' Mae@Exemplo.com '));
        $this->assertNotSame(SponteKeys::hash('ana'), SponteKeys::hash('ana|2019-03-04'));

        config(['services.sponte.chave_segredo' => '']);
        $this->assertNull(SponteKeys::hash('ana'));
    }

    public function test_sync_copies_the_keys_and_keeps_counting_without_the_keys_view(): void
    {
        $this->contract(1, ['Pedro', '2019-03-04', '11 98765-4321', null, null]);

        $this->artisan('sponte:sincronizar')->assertSuccessful();
        $this->assertSame(SponteKeys::hash('pedro|2019-03-04'), SponteMatricula::query()->value('chave_nome_nasc'));

        Schema::connection('sponte')->drop('vw_visitas_matricula_chaves');
        $this->artisan('sponte:sincronizar')->assertSuccessful();

        $this->assertSame(1, SponteMatricula::query()->count());
        $this->assertNull(SponteMatricula::query()->value('chave_nome_nasc'));
    }

    public function test_conference_suggests_the_contract_by_name_and_birth_or_by_contact(): void
    {
        $this->contract(1, ['Pedro', '2019-03-04', null, null, null]);
        $this->contract(2, ['Ana', '2018-01-01', null, '(11) 3333-4444', null]);
        $this->contract(3, ['Bia', null, null, null, null]);
        $this->contract(4, ['Caio', '2017-05-05', null, null, null], tipo: '-2');
        $this->artisan('sponte:sincronizar')->assertSuccessful();

        $byBirth = $this->enrolledLead('Pedro Henrique', '2019-03-04', '11 90000-0000');
        $byContact = $this->enrolledLead('Ana Clara', null, '11 3333-4444');
        $nameOnly = $this->enrolledLead('Bia', null, null);
        $reenrollment = $this->enrolledLead('Caio', '2017-05-05', null);

        $this->actingAs($this->alice)
            ->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sugestoesAtivas', true)
                ->has('pendentes', 4)
                ->where('pendentes', fn ($rows) => collect($rows)->keyBy('lead_id')->map(
                    fn ($row) => collect($row['sugestoes'])->map(fn ($item) => $item['contrato_id'].':'.$item['criterio'])->all(),
                )->all() === [
                    $byBirth->id => ['1:nome_nasc'],
                    $byContact->id => ['2:contato'],
                    // Só o nome não basta; rematrícula não casa com matrícula nova.
                    $nameOnly->id => [],
                    $reenrollment->id => [],
                ]));
    }

    public function test_seller_confirms_a_suggested_contract_only(): void
    {
        $this->contract(1, ['Pedro', '2019-03-04', null, null, null]);
        $this->artisan('sponte:sincronizar')->assertSuccessful();
        $lead = $this->enrolledLead('Pedro', '2019-03-04', null);
        $check = MatriculaConferencia::query()->where('lead_id', $lead->id)->sole();

        $this->actingAs($this->alice)
            ->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte', 'sponte_contrato_id' => 999])
            ->assertStatus(422);
        $this->assertSame(MatriculaConferencia::PENDENTE, $check->fresh()->situacao);

        $this->actingAs($this->alice)
            ->patch(route('matriculas.conferencia.update', $check), ['situacao' => 'no_sponte', 'sponte_contrato_id' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(MatriculaConferencia::NO_SPONTE, $check->fresh()->situacao);
        $this->assertSame(1, $check->fresh()->sponte_contrato_id);
        $this->assertSame($this->alice->id, $check->fresh()->conferido_por);

        // Contrato já usado não é sugerido para outra lead.
        $twin = $this->enrolledLead('Pedro', '2019-03-04', null);
        $this->actingAs($this->alice)
            ->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendentes.0.lead_id', $twin->id)
                ->where('pendentes.0.sugestoes', []));
    }

    public function test_suggestions_stay_off_until_switched_on(): void
    {
        config(['services.sponte.sugestoes_enabled' => false]);
        $this->contract(1, ['Pedro', '2019-03-04', null, null, null]);
        $this->artisan('sponte:sincronizar')->assertSuccessful();
        $this->enrolledLead('Pedro', '2019-03-04', null);

        $this->actingAs($this->alice)
            ->get(route('matriculas.conferencia'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sugestoesAtivas', false)
                ->where('pendentes.0.sugestoes', []));
    }

    public function test_measure_command_prints_only_totals(): void
    {
        $this->contract(1, ['Pedro', '2019-03-04', null, null, null]);
        $this->artisan('sponte:sincronizar')->assertSuccessful();
        $this->enrolledLead('Pedro Henrique', '2019-03-04', null);
        $this->enrolledLead('Zeca', null, null);

        $this->artisan('sponte:medir-sugestoes', ['--desde' => '2026-01-01'])
            ->expectsOutputToContain('Colégio Norte')
            ->expectsOutputToContain('Só totais')
            ->doesntExpectOutputToContain('Pedro')
            ->assertSuccessful();
    }

    /**
     * @param  array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: ?string}  $student  nome, nascimento, telefone, celular, e-mail
     */
    private function contract(int $id, array $student, string $tipo = '-1'): void
    {
        [$name, $birth, $phone, $mobile, $email] = $student;
        DB::connection('sponte')->table('vw_visitas_matriculas')->insert([
            'contrato_id' => $id,
            'aluno_id' => $id + 100,
            'data_matricula' => now()->toDateString(),
            'data_inicio' => '2027-01-25',
            'tipo' => $tipo,
            'situacao' => 'Pré Matrícula',
        ]);
        $first = SponteKeys::firstName($name);
        DB::connection('sponte')->table('vw_visitas_matricula_chaves')->insert([
            'contrato_id' => $id,
            'chave_nome_nasc' => $first !== null && $birth !== null ? SponteKeys::hash($first.'|'.$birth) : null,
            'chave_nome' => SponteKeys::hash($first),
            'chave_tel1' => SponteKeys::hash(SponteKeys::phone($phone)),
            'chave_tel2' => SponteKeys::hash(SponteKeys::phone($mobile)),
            'chave_email' => SponteKeys::hash(SponteKeys::email($email)),
        ]);
    }

    private function enrolledLead(string $student, ?string $birth, ?string $phone): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'vendedor_id' => $this->aliceSeller->id,
            'data' => now(),
            'data_matricula' => now(),
            'responsavel' => 'Família '.$student,
            'aluno' => $student,
            'nascimento' => $birth,
            'telefone' => $phone,
            'status_id' => $this->enrolled->id,
        ]);
    }
}
