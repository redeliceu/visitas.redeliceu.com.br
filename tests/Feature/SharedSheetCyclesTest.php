<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Ciclo;
use App\Models\Lead;
use App\Models\Serie;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\LegacyLeadImportService;
use App\Support\SheetCycles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class SharedSheetCyclesTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $younger;

    private Unidade $older;

    /** @var array<string, int> */
    private array $cycles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Educação Infantil', 'Ensino Fundamental I', 'Ensino Fundamental II', 'Ensino Médio'] as $name) {
            $this->cycles[$name] = Ciclo::query()->create(['nome' => $name])->id;
        }

        $this->younger = $this->unit('Escola Menor', ['Educação Infantil', 'Ensino Fundamental I']);
        $this->older = $this->unit('Escola Maior', ['Ensino Fundamental II', 'Ensino Médio']);
    }

    public function test_series_define_the_cycle_and_prontidao_does_not(): void
    {
        $cycles = new SheetCycles;

        $this->assertSame($this->cycles['Educação Infantil'], $cycles->fromSeries('Maternal II'));
        $this->assertSame($this->cycles['Educação Infantil'], $cycles->fromSeries('Pré I'));
        $this->assertSame($this->cycles['Ensino Fundamental I'], $cycles->fromSeries('5º ano'));
        $this->assertSame($this->cycles['Ensino Fundamental II'], $cycles->fromSeries('6 ano'));
        $this->assertSame($this->cycles['Ensino Médio'], $cycles->fromSeries('1 Série'));
        $this->assertNull($cycles->fromSeries('Prontidão'));
        $this->assertNull($cycles->fromSeries(null));
    }

    public function test_each_unit_imports_only_its_cycles(): void
    {
        $path = $this->spreadsheet([
            ['Ana', '11900000001', 'Ensino Fundamental I', ''],
            ['Bia', '11900000002', '', '7 ano'],
            ['Caio', '11900000003', '', ''],
        ]);
        $importer = app(LegacyLeadImportService::class);

        $result = $importer->importFile($path, $this->younger->id, fillOnly: true);

        $this->assertSame(['Ana'], Lead::query()->where('unidade_id', $this->younger->id)->pluck('aluno')->all());
        $this->assertSame(1, $result['other_unit']);
        // Sem ciclo e sem turma, mas sem STATUS "Em Negociação": não é pendência.
        $this->assertCount(0, $result['failed_rows']);

        $importer->importFile($path, $this->older->id, fillOnly: true);

        $this->assertSame(['Bia'], Lead::query()->where('unidade_id', $this->older->id)->pluck('aluno')->all());
    }

    public function test_rows_with_no_interest_never_become_pending(): void
    {
        $path = $this->spreadsheet([
            ['Caio', '11900000003', '', '', 'Sem Interesse'],
            ['Eva', '', 'Ensino Fundamental I', '', 'Sem Interesse'],
        ]);

        $result = app(LegacyLeadImportService::class)->importFile($path, $this->younger->id, fillOnly: true);

        $this->assertSame([], $result['failed_details']);
        $this->assertSame([], $result['failed_rows']);
    }

    public function test_only_negotiation_requires_student_cycle_and_series_and_scheduled_requires_a_date(): void
    {
        $path = $this->spreadsheet([
            ['Caio', '11900000003', '', '', 'Em Negociação'],
            ['', '11900000004', 'Ensino Fundamental I', '', 'Em Negociação'],
            ['Dani', '11900000005', 'Ensino Fundamental I', '', 'Agendado'],
            ['Eva', '11900000006', 'Ensino Fundamental I', '', 'Atendendo'],
        ]);

        $result = app(LegacyLeadImportService::class)->importFile($path, $this->younger->id, fillOnly: true);
        $motivos = array_column($result['failed_details'], 'motivo');

        $this->assertContains('Sem Ciclo e sem Turma reconhecida; preencha na planilha para definir de qual colégio é a lead', $motivos);
        $this->assertContains('Status Em Negociação sem Nome do Aluno; preencha na planilha', $motivos);
        $this->assertContains('Status Em Negociação sem Turma reconhecida; preencha na planilha', $motivos);
        $this->assertContains('Status Agendado sem Data Agendamento; preencha na planilha', $motivos);
        $this->assertCount(4, $motivos);
    }

    public function test_a_lead_still_in_the_other_unit_is_not_duplicated(): void
    {
        $this->lead($this->younger, 'Bia', '11900000002', 'Ensino Fundamental II');
        $path = $this->spreadsheet([['Bia', '11900000002', 'Ensino Fundamental II', '']]);

        $result = app(LegacyLeadImportService::class)->importFile($path, $this->older->id, fillOnly: true);

        $this->assertSame(0, $result['created']);
        $this->assertCount(1, $result['failed_rows']);
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_filling_the_sheet_lets_an_old_copy_without_cycle_be_fixed(): void
    {
        $copy = $this->lead($this->younger, 'Bia', '11900000002', 'Ensino Fundamental II');
        $right = $this->lead($this->older, 'Bia', '11900000002', 'Ensino Fundamental II');
        $copy->forceFill(['ciclo_id' => null])->save();
        $right->forceFill(['ciclo_id' => null])->save();
        $path = $this->spreadsheet([['Bia', '11900000002', 'Ensino Fundamental II', '']]);
        $importer = app(LegacyLeadImportService::class);

        $importer->importFile($path, $this->younger->id, fillOnly: true);
        $importer->importFile($path, $this->older->id, fillOnly: true);
        $this->artisan('planilhas:redistribuir-leads', ['--aplicar' => true])->assertSuccessful();

        $this->assertNull($copy->fresh());
        $this->assertSame($this->cycles['Ensino Fundamental II'], $right->fresh()?->ciclo_id);
    }

    public function test_redistribution_simulates_then_moves_and_removes_copies(): void
    {
        // Importada nas duas unidades: a cópia da unidade errada sai.
        $copy = $this->lead($this->younger, 'Bia', '11900000002', 'Ensino Fundamental II');
        $right = $this->lead($this->older, 'Bia', '11900000002', 'Ensino Fundamental II');
        // Só na unidade errada: muda de unidade, com vendedor e agendamento.
        $seller = Vendedor::query()->create(['unidade_id' => $this->younger->id, 'nome' => 'Vendedora']);
        $moved = $this->lead($this->younger, 'Davi', '11900000004', 'Ensino Médio', $seller->id);
        $appointment = Agendamento::query()->create([
            'unidade_id' => $this->younger->id, 'lead_id' => $moved->id, 'vendedor_id' => $seller->id,
            'data' => '2026-12-01', 'horario' => '10:00:00', 'responsavel' => 'Resp', 'status' => 'Agendado',
            'fonte' => LegacyLeadImportService::SOURCE_SHEET,
        ]);

        $this->artisan('planilhas:redistribuir-leads')->assertSuccessful();

        $this->assertSame(3, Lead::query()->count());
        $this->assertSame($this->younger->id, $moved->fresh()?->unidade_id);

        $this->artisan('planilhas:redistribuir-leads', ['--aplicar' => true])->assertSuccessful();

        $this->assertNull($copy->fresh());
        $this->assertNotNull($right->fresh());
        $this->assertSame($this->older->id, $moved->fresh()?->unidade_id);
        $this->assertSame($this->older->id, $appointment->fresh()?->unidade_id);
        $newSeller = Vendedor::query()->where('unidade_id', $this->older->id)->sole();
        $this->assertSame($newSeller->id, $moved->fresh()?->vendedor_id);
        $this->assertSame($newSeller->id, $appointment->fresh()?->vendedor_id);
    }

    public function test_redistribution_keeps_what_the_team_worked_on(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MASTER]);
        $worked = $this->lead($this->younger, 'Bia', '11900000002', 'Ensino Fundamental II');
        $other = $this->lead($this->older, 'Bia', '11900000002', 'Ensino Fundamental II');

        foreach ([$worked, $other] as $lead) {
            $lead->editHistories()->create(['user_id' => $user->id, 'changes' => [], 'created_at' => now()]);
        }

        $this->artisan('planilhas:redistribuir-leads', ['--aplicar' => true])
            ->expectsOutputToContain('revisar manualmente')
            ->assertSuccessful();

        $this->assertNotNull($worked->fresh());
        $this->assertNotNull($other->fresh());
    }

    public function test_units_sharing_a_sheet_cannot_repeat_a_cycle(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MASTER]);

        $this->actingAs($user)
            ->put("/admin/units/{$this->older->id}", [
                'nome' => $this->older->nome,
                'planilha_google' => 'https://docs.google.com/spreadsheets/d/planilha-compartilhada-0001',
                'planilha_ciclos' => [$this->cycles['Educação Infantil']],
            ])
            ->assertSessionHasErrors('planilha_ciclos');
    }

    /**
     * @param  list<string>  $cycles
     */
    private function unit(string $name, array $cycles): Unidade
    {
        $unit = Unidade::query()->create(['nome' => $name]);
        $unit->forceFill([
            'planilha_google_id' => 'planilha-compartilhada-0001',
            'planilha_ciclos' => array_map(fn (string $cycle): int => $this->cycles[$cycle], $cycles),
        ])->save();

        return $unit;
    }

    private function lead(Unidade $unit, string $student, string $phone, string $cycle, ?int $sellerId = null): Lead
    {
        return Lead::query()->create([
            'unidade_id' => $unit->id,
            'vendedor_id' => $sellerId,
            'responsavel' => 'Responsável '.$student,
            'aluno' => $student,
            'telefone' => $phone,
            'ciclo_id' => $this->cycles[$cycle],
            'origem' => LegacyLeadImportService::SOURCE_SHEET,
        ]);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4?: string}>  $students
     */
    private function spreadsheet(array $students): string
    {
        Serie::query()->firstOrCreate(['nome' => '7 ano']);
        $headers = [
            'STATUS', 'Data', 'Atendente', 'Canal MKT', 'Canal Contato', 'Nome Responsável', 'Celular 1 Responsável (Mãe)',
            'E-Mail Responsável', 'Nome do Aluno', 'Data Nascimento', 'Idade', 'Ciclo', 'Turma', 'Turno', 'Data Agendamento',
            'Hora Agendada', 'Data Visita', 'Hora Visita', 'Data Retorno', 'Desconto (%)', 'Celular 2 Responsável (Pai)',
            'Data Matricula', 'Comentário',
        ];
        $rows = [$headers];

        foreach ($students as $entry) {
            [$student, $phone, $cycle, $series] = $entry;
            $row = array_fill_keys($headers, '');
            $row['STATUS'] = $entry[4] ?? '';
            $row['Nome Responsável'] = 'Responsável '.$student;
            $row['Celular 1 Responsável (Mãe)'] = $phone;
            $row['Nome do Aluno'] = $student;
            $row['Ciclo'] = $cycle;
            $row['Turma'] = $series;
            $rows[] = array_values($row);
        }

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = (string) tempnam(sys_get_temp_dir(), 'ciclos').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    protected function tearDown(): void
    {
        foreach (glob(sys_get_temp_dir().'/cic*.xlsx') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }
}
