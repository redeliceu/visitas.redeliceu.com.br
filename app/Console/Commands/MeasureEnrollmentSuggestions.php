<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\SponteMatricula;
use App\Models\Unidade;
use App\Support\LeadStatuses;
use App\Support\Sponte\EnrollmentSuggestions;
use App\Support\Sponte\SponteKeys;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Medição da sugestão de matrícula (D-067), só com totais: quantas leads
 * em Matriculado encontrariam o contrato no Sponte, e por qual chave. Não
 * lista nomes, telefones nem contratos. Rodar depois do sponte:sincronizar.
 */
class MeasureEnrollmentSuggestions extends Command
{
    protected $signature = 'sponte:medir-sugestoes
        {--unidade= : ID de uma única unidade}
        {--desde= : Leads matriculadas a partir desta data (AAAA-MM-DD); padrão 1º de julho do ano anterior ao letivo}';

    protected $description = 'Mede, só com totais, quantas leads matriculadas encontrariam o contrato no Sponte';

    public function handle(EnrollmentSuggestions $suggestions): int
    {
        if (! SponteKeys::enabled()) {
            $this->error('Configure SPONTE_CHAVE_SEGREDO (o mesmo segredo da view de chaves).');

            return self::FAILURE;
        }

        $since = (string) ($this->option('desde') ?: ((int) config('services.sponte.ano_letivo') - 1).'-07-01');
        $units = Unidade::query()
            ->whereNotNull('sponte_banco')
            ->when($this->option('unidade'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('nome')
            ->get();
        $table = [];

        foreach ($units as $unit) {
            $contracts = SponteMatricula::query()->where('unidade_id', $unit->id);
            $leads = Lead::query()
                ->where('unidade_id', $unit->id)
                ->whereHas('status', fn (Builder $status) => $status->where('nome', LeadStatuses::MATRICULADO))
                ->whereNull('tipo_matricula')
                ->where(fn (Builder $query) => $query
                    ->whereDate('data_matricula', '>=', $since)
                    ->orWhere(fn (Builder $noDate) => $noDate->whereNull('data_matricula')->whereDate('updated_at', '>=', $since)))
                ->get();
            $counts = ['nome_nasc' => 0, 'contato' => 0, 'varios' => 0, 'nenhum' => 0];

            foreach ($leads as $lead) {
                $found = $suggestions->forLead($lead, CarbonImmutable::parse($lead->data_matricula ?? $lead->updated_at ?? now()));
                $key = match (true) {
                    $found === [] => 'nenhum',
                    count($found) > 1 => 'varios',
                    default => $found[0]['criterio'],
                };
                $counts[$key]++;
            }

            $total = $leads->count();
            $percent = fn (int $value): string => $total === 0 ? '—' : round(100 * $value / $total).'%';
            $table[] = [
                $unit->nome,
                (clone $contracts)->whereNotNull('chave_nome')->count().' / '.(clone $contracts)->count(),
                $total,
                $leads->whereNotNull('nascimento')->count(),
                $counts['nome_nasc'].' ('.$percent($counts['nome_nasc']).')',
                $counts['contato'].' ('.$percent($counts['contato']).')',
                $counts['varios'],
                $counts['nenhum'].' ('.$percent($counts['nenhum']).')',
            ];
        }

        $this->table(
            ['Unidade', 'Contratos c/ chave', 'Leads matric.', 'c/ nascimento', 'Nome+nasc.', 'Nome+contato', 'Vários', 'Nenhum'],
            $table,
        );
        $this->info("Leads matriculadas desde {$since}. Só totais; nada foi gravado.");

        return self::SUCCESS;
    }
}
