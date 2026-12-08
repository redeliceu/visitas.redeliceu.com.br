<?php

namespace App\Support\Sponte;

use App\Models\SponteMatricula;
use App\Models\Unidade;
use Illuminate\Support\Collection;

/**
 * Quantidade de matrículas e rematrículas por unidade, pela cópia local do
 * Sponte (D-053).
 */
class SponteEnrollments
{
    /**
     * Só aparecem as unidades que já tiram a contagem do Sponte; as demais
     * continuam com a contagem do sistema.
     *
     * @param  array<int, int|string>  $unitIds
     * @return array<int, array{matriculas: int, rematriculas: int}>
     */
    public function byUnit(array $unitIds, string $start, string $end): array
    {
        if (! config('services.sponte.contagem_enabled')) {
            return [];
        }

        $synced = Unidade::query()
            ->whereIn('id', $unitIds)
            ->whereNotNull('sponte_banco')
            ->whereNotNull('sponte_sincronizada_em')
            ->pluck('id');

        if ($synced->isEmpty()) {
            return [];
        }

        $contracts = SponteMatricula::query()
            ->counted()
            ->whereIn('unidade_id', $synced)
            ->whereDate('data_matricula', '>=', $start)
            ->whereDate('data_matricula', '<=', $end)
            ->get(['unidade_id', 'contrato_id', 'aluno_id', 'tipo'])
            ->groupBy('unidade_id');

        $totals = [];

        foreach ($synced as $unitId) {
            $unitContracts = $contracts->get($unitId, collect());
            $totals[(int) $unitId] = [
                'matriculas' => $this->students($unitContracts, SponteMatricula::MATRICULA),
                'rematriculas' => $this->students($unitContracts, SponteMatricula::REMATRICULA),
            ];
        }

        return $totals;
    }

    /**
     * Um aluno com dois contratos do mesmo tipo conta uma vez.
     *
     * @param  Collection<int, SponteMatricula>  $contracts
     */
    private function students(Collection $contracts, int $type): int
    {
        return $contracts
            ->where('tipo', $type)
            ->unique(fn (SponteMatricula $item): string => $item->aluno_id === null
                ? 'c'.$item->contrato_id
                : 'a'.$item->aluno_id)
            ->count();
    }
}
