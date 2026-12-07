<?php

namespace App\Support;

use App\Models\SellfluxAtendente;
use App\Models\SellfluxAtendimento;
use Carbon\CarbonImmutable;

/**
 * Velocidade da primeira resposta nos atendimentos abertos no período: da
 * primeira mensagem do cliente até uma pessoa responder, em horas úteis
 * (D-051). Usa a mediana, para um caso fora da curva não distorcer o número.
 *
 * @phpstan-type Measure array{segundos: int|null, total: int}
 */
class AttendanceTimes
{
    /**
     * @param  list<int>  $unitIds
     * @return array{vendedores: array<int, Measure>, total: Measure, atendimentos: int, atualizado_em: string|null}
     */
    public function forPeriod(array $unitIds, string $start, string $end): array
    {
        $sellers = SellfluxAtendente::query()
            ->whereIn('unidade_id', $unitIds)
            ->where('situacao', SellfluxAtendente::ASSOCIADO)
            ->whereNotNull('vendedor_id')
            ->get(['unidade_id', 'sellflux_user_id', 'vendedor_id'])
            ->mapWithKeys(fn (SellfluxAtendente $item): array => [
                $item->getAttribute('unidade_id').':'.$item->getAttribute('sellflux_user_id') => (int) $item->vendedor_id,
            ]);

        $samples = [];
        $total = [];
        $count = 0;

        $attendances = SellfluxAtendimento::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereBetween('aberto_em', [
                CarbonImmutable::parse($start, BusinessHours::TIMEZONE)->startOfDay()->utc(),
                CarbonImmutable::parse($end, BusinessHours::TIMEZONE)->endOfDay()->utc(),
            ])
            ->lazyById();

        foreach ($attendances as $attendance) {
            $count++;

            if ($attendance->perguntado_em === null || $attendance->respondido_em === null) {
                continue;
            }

            $seconds = BusinessHours::secondsBetween(
                $attendance->perguntado_em->getTimestamp(),
                $attendance->respondido_em->getTimestamp(),
            );
            $total[] = $seconds;
            $sellerId = $sellers->get($attendance->unidade_id.':'.$attendance->sellflux_user_id);

            if ($sellerId !== null) {
                $samples[$sellerId][] = $seconds;
            }
        }

        $updatedAt = SellfluxAtendimento::query()->whereIn('unidade_id', $unitIds)->max('consultado_em');

        return [
            'vendedores' => array_map(fn (array $item): array => $this->measure($item), $samples),
            'total' => $this->measure($total),
            'atendimentos' => $count,
            'atualizado_em' => is_string($updatedAt) ? CarbonImmutable::parse($updatedAt, 'UTC')->toIso8601String() : null,
        ];
    }

    /**
     * @param  list<int>  $values
     * @return Measure
     */
    private function measure(array $values): array
    {
        $median = collect($values)->median();

        return ['segundos' => $median === null ? null : (int) round($median), 'total' => count($values)];
    }
}
