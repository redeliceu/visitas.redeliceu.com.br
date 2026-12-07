<?php

namespace App\Console\Commands;

use App\Models\Unidade;
use App\Support\SharedSheetRedistribution;
use App\Support\SheetCycles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Uso único depois de configurar os ciclos das unidades que dividem uma
 * planilha (D-052). Sem --aplicar apenas simula. Mostra só contagens e ids.
 */
class RedistributeSharedSheetLeads extends Command
{
    protected $signature = 'planilhas:redistribuir-leads
        {--aplicar : Grava as mudanças (faça backup antes)}';

    protected $description = 'Move para a unidade certa as leads da planilha compartilhada (simula por padrão)';

    public function handle(SharedSheetRedistribution $redistribution): int
    {
        $apply = (bool) $this->option('aplicar');
        $groups = Unidade::query()
            ->whereNotNull('planilha_google_id')
            ->orderBy('id')
            ->get()
            ->groupBy('planilha_google_id')
            ->filter(fn ($units): bool => $units->count() > 1)
            ->values();

        if ($groups->isEmpty()) {
            $this->warn('Nenhuma planilha é usada por mais de uma unidade.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->info('Simulação: nada será alterado.');
        }

        $failed = false;

        foreach ($groups as $units) {
            $names = $units->pluck('nome')->implode(' + ');
            $cycles = $units->flatMap(fn (Unidade $unit): array => SheetCycles::of($unit));

            if ($units->contains(fn (Unidade $unit): bool => SheetCycles::of($unit) === [])
                || $cycles->count() !== $cycles->unique()->count()) {
                $this->error("{$names}: marque os ciclos de cada unidade, sem repetir, antes de redistribuir.");
                $failed = true;

                continue;
            }

            $result = $redistribution->run($units, $apply);

            $this->line($names);
            $this->table(
                ['Unidade', 'Saem para a outra', 'Cópias removidas', 'Sem ciclo (ficam)'],
                $units->map(fn (Unidade $unit): array => [
                    $unit->id.' '.$unit->nome,
                    $result['unidades'][$unit->id]['movidas'],
                    $result['unidades'][$unit->id]['copias_removidas'],
                    $result['unidades'][$unit->id]['sem_ciclo'],
                ])->all(),
            );
            $this->line('Vendedores criados na unidade de destino: '.$result['vendedores_criados']);

            if ($result['revisar'] !== []) {
                $this->warn(count($result['revisar']).' lead(s) para revisar manualmente (ids): '.implode(', ', $result['revisar']));
            }

            Log::info('planilhas:redistribuir-leads', [
                'unidades' => $units->pluck('id')->all(),
                'aplicado' => $apply,
                'resultado' => $result,
            ]);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
