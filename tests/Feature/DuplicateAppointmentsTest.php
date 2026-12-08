<?php

namespace Tests\Feature;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\Unidade;
use App\Models\Visita;
use App\Support\LegacyLeadImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicateAppointmentsTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = Unidade::query()->create(['nome' => 'Centro']);
    }

    public function test_it_only_simulates_by_default(): void
    {
        $lead = $this->lead();
        $this->appointment($lead, 'Manual');
        $this->appointment($lead, LegacyLeadImportService::SOURCE_MANUAL);

        $this->artisan('agendamentos:limpar-duplicados')->expectsOutputToContain('Total: 1')->assertSuccessful();

        $this->assertDatabaseCount('agendamentos', 2);
    }

    public function test_it_removes_the_old_copy_and_keeps_the_imported_one(): void
    {
        $lead = $this->lead();
        $old = $this->appointment($lead, 'Manual');
        $kept = $this->appointment($lead, LegacyLeadImportService::SOURCE_MANUAL);
        $visit = Visita::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'agendamento_id' => $kept->id,
            'data' => '2026-11-10',
            'responsavel' => 'Responsável',
        ]);
        // A cópia antiga ainda aponta para a visita, que passou para a nova.
        $old->forceFill(['visita_id' => $visit->id])->save();
        $kept->forceFill(['visita_id' => $visit->id])->save();

        $this->artisan('agendamentos:limpar-duplicados --aplicar')->assertSuccessful();

        $this->assertSame([$kept->id], Agendamento::query()->pluck('id')->all());
        $this->assertSame($kept->id, $visit->refresh()->agendamento_id);
    }

    public function test_it_keeps_what_the_team_changed_and_unrelated_appointments(): void
    {
        $changed = $this->lead();
        $this->appointment($changed, 'Manual', ['status' => 'Cancelado']);
        $this->appointment($changed, LegacyLeadImportService::SOURCE_MANUAL);

        $converted = $this->lead();
        $old = $this->appointment($converted, 'Manual');
        $this->appointment($converted, LegacyLeadImportService::SOURCE_MANUAL);
        Visita::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $converted->id,
            'agendamento_id' => $old->id,
            'data' => '2026-11-10',
            'responsavel' => 'Responsável',
        ]);

        $otherDay = $this->lead();
        $this->appointment($otherDay, 'Manual', ['data' => '2026-11-11']);
        $this->appointment($otherDay, LegacyLeadImportService::SOURCE_MANUAL);

        // Irmãos: leads diferentes no mesmo dia e telefone.
        $this->appointment($this->lead(), 'Manual');
        $this->appointment($this->lead(), LegacyLeadImportService::SOURCE_MANUAL);

        $this->artisan('agendamentos:limpar-duplicados --aplicar')
            ->expectsOutputToContain('Total: 0')
            ->assertSuccessful();

        $this->assertDatabaseCount('agendamentos', 8);
    }

    private function lead(): Lead
    {
        return Lead::query()->create(['unidade_id' => $this->unit->id, 'responsavel' => 'Responsável']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function appointment(Lead $lead, string $source, array $overrides = []): Agendamento
    {
        return Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'data' => '2026-11-10',
            'horario' => '10:00:00',
            'responsavel' => 'Responsável',
            'status' => 'Agendado',
            'fonte' => $source,
            ...$overrides,
        ]);
    }
}
