<?php

namespace App\Support\Desafios;

use App\Models\Desafio;
use App\Models\DesafioResultado;
use App\Models\Unidade;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ranking do mês (R-52): soma dos pontos dos desafios congelados no mês.
 *
 * Desafios com "considerar vendedores" (missão geral) gravam um resultado por
 * vendedor e deixam os pontos da unidade na linha do melhor vendedor dela; as
 * demais linhas têm 0 ponto. Por isso as linhas com `vendedor_id` entram na
 * soma sem duplicar. Missão individual guarda o destaque em JSON, e o tipo
 * legado "melhor vendedor" fica de fora (R-31).
 */
class MonthlyRanking
{
    /**
     * @return list<array{unidade_id: int, nome: string, pontos: int, vitorias: int, posicao: int}>
     */
    public function build(CarbonInterface $month): array
    {
        // O mês é o de Brasília; congelado_em está em UTC.
        $local = CarbonImmutable::instance($month)->setTimezone(Desafio::FUSO);
        $start = $local->startOfMonth()->utc();
        $end = $local->endOfMonth()->utc();

        $results = DesafioResultado::query()
            ->whereNotNull('unidade_id')
            ->whereHas('desafio', fn (Builder $query) => $query
                ->whereNull('cancelado_em')
                ->whereBetween('congelado_em', [$start, $end])
                ->where('tipo', '!=', Desafio::TIPO_MELHOR_VENDEDOR))
            ->with('desafio:id,tipo')
            ->get(['desafio_id', 'unidade_id', 'posicao', 'pontos']);

        $byUnit = $results->groupBy('unidade_id');
        $rows = Unidade::query()
            ->where('ativo', true)
            ->orWhereIn('id', $byUnit->keys()->all())
            ->orderBy('nome')
            ->get(['id', 'nome'])
            ->map(fn (Unidade $unit): array => [
                'unidade_id' => $unit->id,
                'nome' => $unit->nome,
                'pontos' => (int) $byUnit->get($unit->id, collect())->sum('pontos'),
                // Vitória: 1º lugar numa missão geral ou meta batida numa individual (R-72).
                'vitorias' => $byUnit->get($unit->id, collect())
                    ->filter(fn (DesafioResultado $r): bool => $r->pontos > 0 && ($r->posicao === 1 || $r->desafio?->individual() === true))
                    ->count(),
            ])
            ->sort(fn (array $a, array $b): int => [$b['pontos'], $b['vitorias'], $a['nome']] <=> [$a['pontos'], $a['vitorias'], $b['nome']])
            ->values();

        $posicao = 0;
        $anterior = null;
        $ranking = [];

        foreach ($rows as $index => $row) {
            if ([$row['pontos'], $row['vitorias']] !== $anterior) {
                $posicao = $index + 1;
                $anterior = [$row['pontos'], $row['vitorias']];
            }

            $ranking[] = [...$row, 'posicao' => $posicao];
        }

        return $ranking;
    }
}
