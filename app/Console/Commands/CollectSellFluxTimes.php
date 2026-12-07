<?php

namespace App\Console\Commands;

use App\Models\Unidade;
use App\Support\SellFlux\SellFluxClient;
use App\Support\SellFlux\SellFluxRequestFailed;
use App\Support\SellFlux\SellFluxTimeCollector;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * Coleta da SellFlux os horários da primeira resposta para o painel do gestor
 * (D-051). Cada unidade é independente; saída e log levam só contagens.
 */
class CollectSellFluxTimes extends Command
{
    protected $signature = 'sellflux:collect-times
        {--unidade= : Só esta unidade}
        {--dias= : Atendimentos abertos nos últimos N dias (padrão: SELLFLUX_TIMES_DAYS, 7)}
        {--limite= : Atendimentos lidos por unidade nesta rodada (padrão: SELLFLUX_TIMES_LIMIT, 300)}
        {--dry-run : Consulta a SellFlux, mas não grava nada}';

    protected $description = 'Coleta da SellFlux os horários da primeira resposta (sem o texto das conversas)';

    public function handle(SellFluxTimeCollector $collector): int
    {
        $days = (int) ($this->option('dias') ?? config('services.sellflux.times_days'));
        $limit = (int) ($this->option('limite') ?? config('services.sellflux.times_limit'));
        $dryRun = (bool) $this->option('dry-run');

        if ($days < 1 || $limit < 1) {
            $this->error('Os dias e o limite precisam ser maiores que zero.');

            return self::FAILURE;
        }

        $units = Unidade::query()
            ->where('ativo', true)
            ->whereNotNull('sellflux_token')
            ->when($this->option('unidade') !== null, fn ($query) => $query->whereKey($this->option('unidade')))
            ->orderBy('id')
            ->get();

        if ($units->isEmpty()) {
            $this->warn('Nenhuma unidade ativa com token da SellFlux.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info('Simulação: nada será gravado.');
        }

        $rows = [];
        $failed = false;

        foreach ($units as $unit) {
            [$situation, $counts] = $this->collectUnit($collector, $unit, $days, $limit, $dryRun);
            $failed = $failed || $situation === 'erro';

            $rows[] = [
                $unit->id,
                $situation,
                $counts['listados'] ?? 0,
                $counts['consultados'] ?? 0,
                $counts['novos'] ?? 0,
                $counts['adiados'] ?? 0,
                $counts['falhas'] ?? 0,
                $counts['atendentes_novos'] ?? 0,
            ];

            Log::info('sellflux:collect-times', [
                'unidade_id' => $unit->id,
                'situacao' => $situation,
                'dry_run' => $dryRun,
                ...$counts,
            ]);
        }

        $this->table(
            ['Unidade', 'Situação', 'Listados', 'Consultados', 'Novos', 'Para a próxima', 'Falhas', 'Atendentes novos'],
            $rows,
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: array<string, int>}
     */
    private function collectUnit(SellFluxTimeCollector $collector, Unidade $unit, int $days, int $limit, bool $dryRun): array
    {
        try {
            $token = $unit->sellfluxToken();
        } catch (DecryptException) {
            return ['erro', ['token_ilegivel' => 1]];
        }

        if (! is_string($token)) {
            return ['sem token', []];
        }

        try {
            return ['ok', $collector->collect($unit, new SellFluxClient($token), $days, $limit, $dryRun)];
        } catch (SellFluxRequestFailed $exception) {
            return ['erro', ['http_status' => (int) $exception->status]];
        }
    }
}
