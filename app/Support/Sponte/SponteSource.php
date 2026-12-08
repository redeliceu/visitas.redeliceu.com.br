<?php

namespace App\Support\Sponte;

use App\Models\Unidade;
use Illuminate\Support\Facades\DB;

/**
 * Leitura da view de matrículas na base de cada unidade (D-053). O usuário do
 * banco só tem SELECT na view (database/sql/sponte_view.sql).
 */
class SponteSource
{
    private const CONNECTION = 'sponte';

    /**
     * @return list<array{contrato_id: int, aluno_id: int|null, data_matricula: string|null, data_inicio: string|null, tipo: int|null, situacao: string|null}>
     */
    public function contracts(Unidade $unit, int $year): array
    {
        config(['database.connections.'.self::CONNECTION.'.database' => $unit->sponte_banco]);
        DB::purge(self::CONNECTION);

        try {
            $rows = DB::connection(self::CONNECTION)
                ->table((string) config('services.sponte.view'))
                ->whereBetween('data_inicio', ["{$year}-01-01", "{$year}-12-31"])
                ->get(['contrato_id', 'aluno_id', 'data_matricula', 'data_inicio', 'tipo', 'situacao']);
        } finally {
            DB::purge(self::CONNECTION);
        }

        $contracts = [];

        foreach ($rows as $row) {
            $contracts[] = [
                'contrato_id' => (int) $row->contrato_id,
                'aluno_id' => $row->aluno_id === null ? null : (int) $row->aluno_id,
                'data_matricula' => $row->data_matricula,
                'data_inicio' => $row->data_inicio,
                'tipo' => is_numeric($row->tipo) ? (int) $row->tipo : null,
                'situacao' => $row->situacao,
            ];
        }

        return $contracts;
    }
}
