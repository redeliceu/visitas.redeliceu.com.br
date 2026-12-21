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

    /**
     * Chaves com hash de cada contrato (D-067), pela view de chaves. Só é
     * lida quando há segredo configurado.
     *
     * @return array<int, array{chave_nome_nasc: ?string, chave_nome: ?string, chave_tel1: ?string, chave_tel2: ?string, chave_email: ?string}>
     */
    public function keys(Unidade $unit): array
    {
        config(['database.connections.'.self::CONNECTION.'.database' => $unit->sponte_banco]);
        DB::purge(self::CONNECTION);

        try {
            $rows = DB::connection(self::CONNECTION)
                ->table((string) config('services.sponte.chaves_view'))
                ->get(['contrato_id', 'chave_nome_nasc', 'chave_nome', 'chave_tel1', 'chave_tel2', 'chave_email']);
        } finally {
            DB::purge(self::CONNECTION);
        }

        $keys = [];
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        foreach ($rows as $row) {
            $keys[(int) $row->contrato_id] = [
                'chave_nome_nasc' => $text($row->chave_nome_nasc),
                'chave_nome' => $text($row->chave_nome),
                'chave_tel1' => $text($row->chave_tel1),
                'chave_tel2' => $text($row->chave_tel2),
                'chave_email' => $text($row->chave_email),
            ];
        }

        return $keys;
    }
}
