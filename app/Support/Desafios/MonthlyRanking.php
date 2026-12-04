<?php

namespace App\Support\Desafios;

use App\Models\Desafio;
use App\Models\DesafioResultado;
use App\Models\Unidade;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ranking do mês (R-52): soma dos pontos dos desafios congelados no mês.
 */
class MonthlyRanking
{
    /**
     * @return list<array{unidade_id: int, nome: string, pontos: int, vitorias: int, posicao: int}>
     */
    public function build(CarbonInterface $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        $results = DesafioResultado::query()
            ->whereNotNull('unidade_id')
            ->whereNull('vendedor_id')
            ->whereHas('desafio', fn (Builder $query) => $query
                ->whereNull('cancelado_em')
                ->whereBetween('congelado_em', [$start, $end])
                ->where('tipo', '!=', Desafio::TIPO_MELHOR_VENDEDOR))
            ->get(['unidade_id', 'posicao', 'pontos']);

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
                'vitorias' => $byUnit->get($unit->id, collect())->where('posicao', 1)->where('pontos', '>', 0)->count(),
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
