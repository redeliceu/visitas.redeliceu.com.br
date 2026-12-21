<?php

namespace App\Console\Commands;

use App\Models\Desafio;
use App\Models\PlanilhaLinha;
use App\Models\Visita;
use App\Support\Desafios\ChallengeScoreboard;
use App\Support\SheetVisits;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Recalcula um desafio já encerrado com a regra da "Data Visita" (D-069). O
 * desafios:apurar não toca em resultado congelado; este comando regrava.
 *
 * Desafios anteriores ao retrato não têm a hora em que cada visita apareceu
 * na planilha: o prazo de 24 h usa o created_at da visita correspondente no
 * sistema. Visita da planilha sem correspondência conta e é listada para
 * revisão.
 */
class ReapurarDesafio extends Command
{
    protected $signature = 'desafios:reapurar
        {id : Id do desafio}
        {--dry-run : Mostra o antes e o depois sem gravar}';

    protected $description = 'Recalcula um desafio encerrado pela "Data Visita" da planilha e regrava o resultado oficial';

    public function handle(ChallengeScoreboard $scoreboard, SheetVisits $sheetVisits): int
    {
        $desafio = Desafio::query()->find($this->argument('id'));

        if ($desafio === null) {
            $this->error('Desafio não encontrado.');

            return self::FAILURE;
        }

        if ($desafio->cancelado_em !== null) {
            $this->error('Desafio cancelado: nada a recalcular.');

            return self::FAILURE;
        }

        $now = CarbonImmutable::now();
        if ($now->lessThanOrEqualTo($desafio->fim)) {
            $this->error('O desafio ainda não terminou; a apuração normal (desafios:apurar) cuida dele.');

            return self::FAILURE;
        }

        $unitIds = array_values(array_map('intval', $desafio->unidade_ids));
        $sheetUnits = $sheetVisits->sheetUnitIds($unitIds);
        $withoutSnapshot = array_values(array_diff($sheetUnits, PlanilhaLinha::query()->whereIn('unidade_id', $sheetUnits)->distinct()->pluck('unidade_id')->map(fn ($id): int => (int) $id)->all()));
        if ($withoutSnapshot !== []) {
            $this->error('Sem retrato da planilha para a(s) unidade(s) '.implode(', ', $withoutSnapshot).'. Rode antes: php artisan planilhas:importar-leads');

            return self::FAILURE;
        }

        $before = $desafio->congelado_em !== null ? $scoreboard->frozenRows($desafio) : $scoreboard->compute($desafio, $now)['rows'];

        $systemSeen = $this->systemVisitTimes($sheetUnits, CarbonImmutable::instance($desafio->inicio), CarbonImmutable::instance($desafio->fim));
        $unmatched = [];
        $placar = $scoreboard
            ->usingSeen(function (array $visit) use ($systemSeen, &$unmatched): ?CarbonImmutable {
                $seen = $visit['contato'] === null ? null : ($systemSeen[$visit['unidade_id'].'|'.$visit['data_visita'].'|'.$visit['contato']] ?? null);
                if ($seen === null) {
                    $unmatched[$visit['id']] = $visit;
                }

                return $seen;
            })
            ->compute($desafio, $now);

        $this->info("Desafio {$desafio->id}: {$desafio->titulo} ({$desafio->inicio->toDateString()} a {$desafio->fim->toDateString()})");
        $this->table(
            ['Participante', 'Antes', 'Base antes', 'Pontos antes', 'Depois', 'Base depois', 'Pontos depois'],
            $this->comparison($before, $placar['rows']),
        );

        if ($placar['descartes'] !== []) {
            $this->line('Descartes: '.collect($placar['descartes'])->map(fn (int $total, string $motivo): string => "{$motivo} {$total}")->implode('; '));
        }

        if ($unmatched !== []) {
            $this->warn('Visitas da planilha sem correspondência no sistema (contadas; conferir):');
            $this->table(
                ['Unidade', 'Linhas', 'Data Visita', 'Alunos'],
                collect($unmatched)->map(fn (array $visit): array => [
                    $visit['unidade_id'],
                    implode(', ', $visit['linhas']),
                    $visit['data_visita'],
                    implode(', ', $visit['alunos']),
                ])->values()->all(),
            );
        }

        if ($this->option('dry-run')) {
            $this->info('Simulação: nada foi gravado.');

            return self::SUCCESS;
        }

        $scoreboard->freeze($desafio, $placar, $now, replace: true);
        $this->info('Resultado oficial regravado.');

        return self::SUCCESS;
    }

    /**
     * Quando cada visita entrou no sistema, por unidade, data e contato.
     *
     * @param  list<int>  $unitIds
     * @return array<string, CarbonImmutable>
     */
    private function systemVisitTimes(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim): array
    {
        $times = [];

        Visita::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $inicio->toDateString())
            ->whereDate('data', '<=', $fim->toDateString())
            ->with('lead:id,telefone,telefone_secundario,email')
            ->get(['id', 'unidade_id', 'lead_id', 'data', 'telefone', 'telefone2', 'created_at'])
            ->each(function (Visita $visit) use (&$times): void {
                $date = CarbonImmutable::parse($visit->data)->toDateString();
                $created = CarbonImmutable::instance($visit->created_at);
                $contacts = array_unique(array_filter([
                    SheetVisits::phoneKey($visit->telefone),
                    SheetVisits::phoneKey($visit->telefone2),
                    SheetVisits::phoneKey($visit->lead?->telefone),
                    SheetVisits::phoneKey($visit->lead?->telefone_secundario),
                    SheetVisits::emailKey($visit->lead?->email),
                ]));

                foreach ($contacts as $contact) {
                    $key = $visit->unidade_id.'|'.$date.'|'.$contact;
                    if (! isset($times[$key]) || $created->lessThan($times[$key])) {
                        $times[$key] = $created;
                    }
                }
            });

        return $times;
    }

    /**
     * @param  list<array{key: string, rotulo: string, valor: int, base: int|null, pontos: int}>  $before
     * @param  list<array{key: string, rotulo: string, valor: int, base: int|null, pontos: int}>  $after
     * @return list<list<int|string>>
     */
    private function comparison(array $before, array $after): array
    {
        $old = collect($before)->keyBy('key');
        $new = collect($after)->keyBy('key');

        return array_values($new->keys()->merge($old->keys())->unique()->map(function (string $key) use ($old, $new): array {
            $a = $old->get($key);
            $b = $new->get($key);

            return [
                $b['rotulo'] ?? $a['rotulo'] ?? $key,
                $a['valor'] ?? '-',
                $a['base'] ?? '-',
                $a['pontos'] ?? '-',
                $b['valor'] ?? '-',
                $b['base'] ?? '-',
                $b['pontos'] ?? '-',
            ];
        })->all());
    }
}
