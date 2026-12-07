<?php

namespace App\Support;

use App\Models\Ciclo;
use App\Models\Unidade;
use Illuminate\Support\Str;

/**
 * Ciclos atendidos por unidade quando colégios da mesma gestão dividem uma
 * planilha (D-052). O ciclo vem da coluna Ciclo; sem ela, da Turma.
 */
class SheetCycles
{
    /** @var array<string, int> */
    private array $cycles = [];

    public function __construct()
    {
        foreach (Ciclo::query()->get(['id', 'nome']) as $cycle) {
            $this->cycles[self::normalize($cycle->nome)] = $cycle->id;
        }
    }

    /**
     * Ciclo deduzido do nome da turma. "Prontidão" e valores desconhecidos
     * ficam sem ciclo.
     */
    public function fromSeries(?string $series): ?int
    {
        $key = self::normalize((string) $series);

        $name = match (true) {
            preg_match('/^(bercario|maternal|pre(i|ii|1|2)?$)/', $key) === 1 => 'Educação Infantil',
            preg_match('/^[1-5]ano/', $key) === 1 => 'Ensino Fundamental I',
            preg_match('/^[6-9]ano/', $key) === 1 => 'Ensino Fundamental II',
            preg_match('/^[1-3](serie|em|ensinomedio)/', $key) === 1 => 'Ensino Médio',
            default => null,
        };

        return $name === null ? null : ($this->cycles[self::normalize($name)] ?? null);
    }

    /**
     * @return list<int> vazio quando a unidade importa a planilha inteira
     */
    public static function of(Unidade $unit): array
    {
        return array_map('intval', $unit->planilha_ciclos ?? []);
    }

    /** Mesma comparação usada para casar colunas, nomes e catálogos da planilha. */
    public static function normalize(string $value): string
    {
        $normalized = mb_strtolower(Str::ascii(trim($value)));
        $normalized = preg_replace('/(?<=\d)o(?=\s|$)/u', '', $normalized);
        $normalized = preg_replace('/[^a-z0-9]+/u', '', (string) $normalized);
        $normalized = preg_replace('/^0+([1-9]\d*)/', '$1', (string) $normalized);

        return $normalized ?? '';
    }
}
