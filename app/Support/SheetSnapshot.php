<?php

namespace App\Support;

use App\Models\PlanilhaLinha;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Guarda o retrato das linhas da planilha de uma unidade (D-069). A cada
 * sincronização bem-sucedida o retrato inteiro é trocado; só a primeira vez
 * em que cada visita foi vista ("visita_vista_em") passa de um para o outro,
 * pela chave unidade + contato + data da visita.
 *
 * @phpstan-import-type SheetRow from LegacyLeadImportService
 */
class SheetSnapshot
{
    /**
     * @param  list<SheetRow>  $rows
     */
    public function replace(int $unitId, array $rows, CarbonInterface $now): void
    {
        DB::transaction(function () use ($unitId, $rows, $now): void {
            $seen = [];

            foreach (PlanilhaLinha::query()
                ->where('unidade_id', $unitId)
                ->whereNotNull('data_visita')
                ->whereNotNull('visita_vista_em')
                ->get(['contato', 'aluno', 'linha', 'data_visita', 'visita_vista_em']) as $old) {
                $key = self::visitKey($old->contato, $old->aluno, $old->linha, (string) $old->data_visita?->toDateString());
                $current = $seen[$key] ?? null;
                if ($current === null || $old->visita_vista_em->lessThan($current)) {
                    $seen[$key] = $old->visita_vista_em;
                }
            }

            PlanilhaLinha::query()->where('unidade_id', $unitId)->delete();

            $stamp = $now->toDateTimeString();
            $insert = array_map(fn (array $row): array => [
                'unidade_id' => $unitId,
                ...$row,
                'visita_vista_em' => $row['data_visita'] === null
                    ? null
                    : ($seen[self::visitKey($row['contato'], $row['aluno'], $row['linha'], $row['data_visita'])] ?? $now)->toDateTimeString(),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ], $rows);

            foreach (array_chunk($insert, 500) as $chunk) {
                PlanilhaLinha::query()->insert($chunk);
            }
        });
    }

    /**
     * Mesma visita de uma sincronização para a outra. Sem contato, o nome do
     * aluno (ou, sem ele, o número da linha) faz as vezes da família.
     */
    public static function visitKey(?string $contato, ?string $aluno, int $linha, string $dataVisita): string
    {
        $family = $contato !== null && $contato !== ''
            ? 'c:'.$contato
            : ($aluno !== null && trim($aluno) !== '' ? 'a:'.SheetCycles::normalize($aluno) : 'l:'.$linha);

        return $family.'|'.$dataVisita;
    }
}
