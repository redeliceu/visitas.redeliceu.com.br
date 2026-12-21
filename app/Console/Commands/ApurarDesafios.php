<?php

namespace App\Console\Commands;

use App\Models\Desafio;
use App\Support\Desafios\ChallengeScoreboard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Apuração periódica dos desafios (D-043, R-43): grava o término e congela o
 * resultado oficial passada a janela de conferência. Um desafio com erro não
 * impede os demais.
 */
class ApurarDesafios extends Command
{
    protected $signature = 'desafios:apurar';

    protected $description = 'Apura os desafios entre unidades e congela os resultados oficiais';

    public function handle(ChallengeScoreboard $scoreboard): int
    {
        $congelados = 0;
        $falhas = 0;

        Desafio::query()
            ->whereNull('congelado_em')
            ->whereNull('cancelado_em')
            // `inicio` guarda a hora de parede de Brasília.
            ->where('inicio', '<=', now(Desafio::FUSO)->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->each(function (Desafio $desafio) use ($scoreboard, &$congelados, &$falhas): void {
                try {
                    if ($scoreboard->apurar($desafio)) {
                        $congelados++;
                    }
                } catch (Throwable $exception) {
                    $falhas++;
                    report($exception);
                }
            });

        $this->info("Desafios congelados: {$congelados}; falhas: {$falhas}.");
        Log::info('desafios:apurar', ['congelados' => $congelados, 'falhas' => $falhas]);

        return $falhas > 0 ? self::FAILURE : self::SUCCESS;
    }
}
