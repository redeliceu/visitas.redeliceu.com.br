<?php

namespace App\Console\Commands;

use App\Support\LeadStatuses;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ensaio da Fase 4 (D-066), só leitura: quantas leads vão de cada situação
 * antiga para a nova e com qual marcação. Rodar antes do `migrate`.
 */
class PreviewLeadStatusMigration extends Command
{
    protected $signature = 'leads:ensaio-situacoes';

    protected $description = 'Mostra quantas leads mudam de situação na migração das 6 situações (D-066), sem gravar nada';

    public function handle(): int
    {
        $rows = DB::table('leads')
            ->join('lead_status', 'lead_status.id', '=', 'leads.status_id')
            ->selectRaw('lead_status.nome as nome, COUNT(*) as total')
            ->groupBy('lead_status.nome')
            ->pluck('total', 'nome');

        $table = [];
        $total = 0;

        foreach ($rows as $name => $count) {
            $name = (string) $name;
            $target = $name === 'Atendendo' ? LeadStatuses::EM_CONTATO : (LeadStatuses::canonical($name) ?? $name);
            $flags = collect(LeadStatuses::flags($name))
                ->map(fn (bool|string $value, string $key): string => $key.' = '.(is_bool($value) ? ($value ? 'sim' : 'não') : $value))
                ->implode(', ');
            $table[] = [$name, $target, $flags === '' ? '—' : $flags, (int) $count];
            $total += (int) $count;
        }

        usort($table, fn (array $a, array $b): int => $b[3] <=> $a[3]);
        $this->table(['Situação atual', 'Vai para', 'Marcação', 'Leads'], $table);
        $this->info("Total: {$total} leads. Nada foi gravado.");

        $without = DB::table('leads')->whereNull('status_id')->count();
        if ($without > 0) {
            $this->warn("{$without} leads sem situação continuam sem situação.");
        }

        return self::SUCCESS;
    }
}
