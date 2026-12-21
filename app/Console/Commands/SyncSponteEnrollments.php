<?php

namespace App\Console\Commands;

use App\Models\SponteMatricula;
use App\Models\Unidade;
use App\Support\Sponte\SponteKeys;
use App\Support\Sponte\SponteSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncSponteEnrollments extends Command
{
    protected $signature = 'sponte:sincronizar
        {--unidade= : ID de uma única unidade}
        {--dry-run : Só mostra os totais, sem gravar}';

    protected $description = 'Copia da base de cada unidade os contratos do ano letivo (matrículas e rematrículas do Sponte)';

    public function handle(SponteSource $source): int
    {
        $units = Unidade::query()
            ->whereNotNull('sponte_banco')
            ->when($this->option('unidade'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('nome')
            ->get();

        if ($units->isEmpty()) {
            $this->warn('Nenhuma unidade com banco do Sponte cadastrado.');

            return self::SUCCESS;
        }

        $year = (int) config('services.sponte.ano_letivo');
        $dryRun = (bool) $this->option('dry-run');
        $failed = false;

        foreach ($units as $unit) {
            try {
                $contracts = $source->contracts($unit, $year);
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
                $this->markFailure($unit, 'Não foi possível ler a base do Sponte.', $dryRun);

                continue;
            }

            // Base vazia de repente indica problema na origem: mantém o que havia.
            if ($contracts === [] && SponteMatricula::query()->where('unidade_id', $unit->id)->exists()) {
                $failed = true;
                $this->markFailure($unit, 'A base do Sponte não devolveu nenhum contrato.', $dryRun);

                continue;
            }

            $this->printTotals($unit, $contracts, $year);
            $contracts = $this->withKeys($source, $unit, $contracts);

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($unit, $contracts): void {
                SponteMatricula::query()->where('unidade_id', $unit->id)->delete();

                foreach (array_chunk($contracts, 500) as $chunk) {
                    SponteMatricula::query()->insert(array_map(
                        fn (array $contract): array => ['unidade_id' => $unit->id, ...$contract],
                        $chunk,
                    ));
                }

                $unit->forceFill(['sponte_sincronizada_em' => now(), 'sponte_erro' => null])->save();
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Junta as chaves com hash (D-067). Falha na view de chaves não impede a
     * contagem: os contratos seguem sem chave e a conferência fica manual.
     *
     * @param  list<array<string, mixed>>  $contracts
     * @return list<array<string, mixed>>
     */
    private function withKeys(SponteSource $source, Unidade $unit, array $contracts): array
    {
        if (! SponteKeys::enabled()) {
            return $contracts;
        }

        try {
            $keys = $source->keys($unit);
        } catch (Throwable $exception) {
            report($exception);
            $this->warn("{$unit->nome}: chaves de conferência indisponíveis (view de chaves).");

            return $contracts;
        }

        $empty = ['chave_nome_nasc' => null, 'chave_nome' => null, 'chave_tel1' => null, 'chave_tel2' => null, 'chave_email' => null];
        $this->line('  chaves: '.count($keys).' contratos');

        return array_map(
            fn (array $contract): array => $contract + ($keys[$contract['contrato_id']] ?? $empty),
            $contracts,
        );
    }

    private function markFailure(Unidade $unit, string $message, bool $dryRun): void
    {
        $this->error("{$unit->nome}: {$message}");

        if (! $dryRun) {
            $unit->forceFill(['sponte_erro' => $message])->save();
        }
    }

    /**
     * Totais para conferir com o relatório do próprio Sponte.
     *
     * @param  list<array{contrato_id: int, aluno_id: int|null, data_matricula: string|null, data_inicio: string|null, tipo: int|null, situacao: string|null}>  $contracts
     */
    private function printTotals(Unidade $unit, array $contracts, int $year): void
    {
        $counted = collect($contracts)
            ->whereIn('situacao', (array) config('services.sponte.situacoes'));
        $students = fn (int $type): int => $counted
            ->where('tipo', $type)
            ->unique(fn (array $item): string => $item['aluno_id'] === null ? 'c'.$item['contrato_id'] : 'a'.$item['aluno_id'])
            ->count();
        $untyped = $counted->whereNull('tipo')->count();

        $this->info(sprintf(
            '%s (ano letivo %d): %d matrícula(s), %d rematrícula(s), %d contrato(s) lido(s).',
            $unit->nome,
            $year,
            $students(SponteMatricula::MATRICULA),
            $students(SponteMatricula::REMATRICULA),
            count($contracts),
        ));

        if ($untyped > 0) {
            $this->warn("{$unit->nome}: {$untyped} contrato(s) sem tipo ficam fora da conta. Rode \"php artisan enrollments --all\" na aplicação do Sponte.");
        }
    }
}
