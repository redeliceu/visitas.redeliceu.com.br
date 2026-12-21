<?php

namespace App\Support\Desafios;

use App\Models\Unidade;
use Illuminate\Support\Facades\Artisan;

/**
 * Lê de novo a planilha das unidades antes de congelar um desafio (D-069),
 * para que o resultado oficial use o retrato mais recente. Uma unidade que
 * falhe (download, leitura ou sincronização já em andamento) impede o
 * congelamento: a apuração tenta de novo na próxima rodada.
 */
class SheetRefresher
{
    /** @var array<int, true> unidades já lidas nesta execução */
    private array $refreshed = [];

    /**
     * @param  list<int>  $unitIds
     */
    public function refresh(array $unitIds): bool
    {
        $units = Unidade::query()
            ->whereIn('id', $unitIds)
            ->where('ativo', true)
            ->whereNotNull('planilha_google_id')
            ->orderBy('id')
            ->pluck('id');

        foreach ($units as $unitId) {
            if (isset($this->refreshed[(int) $unitId])) {
                continue;
            }

            if (Artisan::call('planilhas:importar-leads', ['--unidade' => (int) $unitId]) !== 0) {
                return false;
            }

            $this->refreshed[(int) $unitId] = true;
        }

        return true;
    }
}
