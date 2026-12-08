<?php

namespace Tests\Feature;

use App\Models\SponteMatricula;
use App\Models\Unidade;
use App\Models\User;
use App\Support\CommercialReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SponteEnrollmentsTest extends TestCase
{
    use RefreshDatabase;

    /** Arquivo SQLite que faz o papel da base de uma unidade. */
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = (string) tempnam(sys_get_temp_dir(), 'sponte-');
        config([
            'database.connections.sponte' => ['driver' => 'sqlite', 'database' => $this->base, 'prefix' => ''],
            'services.sponte.contagem_enabled' => true,
            'services.sponte.ano_letivo' => 2027,
            'services.sponte.situacoes' => ['Pré Matrícula'],
        ]);
        Schema::connection('sponte')->create('vw_visitas_matriculas', function (Blueprint $table) {
            $table->unsignedBigInteger('contrato_id');
            $table->unsignedBigInteger('aluno_id')->nullable();
            $table->date('data_matricula')->nullable();
            $table->date('data_inicio')->nullable();
            $table->string('tipo')->nullable();
            $table->string('situacao')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('sponte');
        @unlink($this->base);

        parent::tearDown();
    }

    public function test_counts_only_pre_enrollments_of_the_school_year_split_by_contract_type(): void
    {
        $unit = $this->unit();
        $this->contract(1, 10, '-1');
        $this->contract(2, 11, '-1', date: '2026-11-20');
        $this->contract(3, 11, '-1'); // mesmo aluno
        $this->contract(4, 12, '-2');
        $this->contract(5, 13, '-1', status: 'Vigente');
        $this->contract(6, 14, '-2', status: 'Cancelado');
        $this->contract(7, 15, '-1', start: '2026-01-26'); // ano letivo anterior
        $this->contract(8, 16, null);

        $this->artisan('sponte:sincronizar')
            ->expectsOutputToContain('2 matrícula(s), 1 rematrícula(s)')
            ->expectsOutputToContain('1 contrato(s) sem tipo')
            ->assertSuccessful();

        $report = $this->report('2026-10-01', '2026-10-31');
        $this->assertSame(2, $report['all']['sales']);
        $this->assertSame(1, $report['all']['rematriculas']);
        $this->assertSame(2, $report['byUnit'][0]['sales']);
        $this->assertNotNull($unit->refresh()->sponte_sincronizada_em);

        $outside = $this->report('2026-12-01', '2026-12-31');
        $this->assertSame(0, $outside['all']['sales']);
    }

    public function test_screens_keep_the_system_count_until_it_is_switched_on(): void
    {
        $this->unit();
        $this->contract(1, 10, '-1');
        $this->artisan('sponte:sincronizar')->assertSuccessful();
        config(['services.sponte.contagem_enabled' => false]);

        $report = $this->report('2026-10-01', '2026-10-31');

        $this->assertSame(0, $report['all']['sales']);
        $this->assertNull($report['all']['rematriculas']);
    }

    public function test_dry_run_writes_nothing_and_a_failure_keeps_the_last_copy(): void
    {
        $unit = $this->unit();
        $this->contract(1, 10, '-1');

        $this->artisan('sponte:sincronizar', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, SponteMatricula::query()->count());

        $this->artisan('sponte:sincronizar')->assertSuccessful();
        Schema::connection('sponte')->drop('vw_visitas_matriculas');

        $this->artisan('sponte:sincronizar')->assertFailed();

        $this->assertSame(1, SponteMatricula::query()->count());
        $this->assertSame('Não foi possível ler a base do Sponte.', $unit->refresh()->sponte_erro);
    }

    public function test_master_sets_the_unit_base_and_changing_it_discards_the_copy(): void
    {
        $unit = Unidade::query()->create(['nome' => 'Colégio Norte']);
        $other = Unidade::query()->create(['nome' => 'Colégio Sul']);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MASTER]));

        $this->put(route('admin.units.update', $unit), ['nome' => $unit->nome, 'sponte_banco' => 'norte_sponte'])
            ->assertSessionHasNoErrors();
        $this->put(route('admin.units.update', $other), ['nome' => $other->nome, 'sponte_banco' => 'norte_sponte'])
            ->assertSessionHasErrors('sponte_banco');
        $this->put(route('admin.units.update', $other), ['nome' => $other->nome, 'sponte_banco' => 'x; drop'])
            ->assertSessionHasErrors('sponte_banco');
        SponteMatricula::query()->create(['unidade_id' => $unit->id, 'contrato_id' => 1]);

        $this->put(route('admin.units.update', $unit), ['nome' => $unit->nome, 'sponte_banco' => 'outra_base'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, SponteMatricula::query()->count());
        $this->get(route('admin.units.index'))
            ->assertInertia(fn (Assert $page) => $page->where('units.0.sponte_banco', 'outra_base'));
    }

    private function unit(): Unidade
    {
        $unit = Unidade::query()->create(['nome' => 'Colégio Norte']);
        $unit->forceFill(['sponte_banco' => $this->base])->save();

        return $unit;
    }

    private function contract(
        int $id,
        int $student,
        ?string $type,
        string $status = 'Pré Matrícula',
        string $date = '2026-10-02',
        string $start = '2027-01-25',
    ): void {
        DB::connection('sponte')->table('vw_visitas_matriculas')->insert([
            'contrato_id' => $id,
            'aluno_id' => $student,
            'data_matricula' => $date,
            'data_inicio' => $start,
            'tipo' => $type,
            'situacao' => $status,
        ]);
    }

    /** @return array<string, mixed> */
    private function report(string $start, string $end): array
    {
        return app(CommercialReportService::class)->build(
            User::factory()->create(['role' => User::ROLE_MASTER]),
            null,
            $start,
            $end,
        );
    }
}
