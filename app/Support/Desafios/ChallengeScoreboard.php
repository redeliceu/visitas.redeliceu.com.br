<?php

namespace App\Support\Desafios;

use App\Models\Desafio;
use App\Models\DesafioResultado;
use App\Models\Lead;
use App\Models\Matricula;
use App\Models\MatriculaAudit;
use App\Models\Unidade;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\LegacyLeadImportService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Apuração dos desafios entre unidades, conforme o Regulamento (D-043).
 * O placar é sempre recalculado a partir dos registros (R-40); nada é
 * acumulado em contador.
 *
 * @phpstan-type Registro array{id: int, em: string, vendedor_id: int|null, fonte: string}
 * @phpstan-type Linha array{key: string, unidade_id: int|null, vendedor_id: int|null, rotulo: string, meta: int|null, valor: int, alcancado_em: CarbonImmutable|null, chegou: bool, posicao: int, pontos: int, progresso: int, registros: list<Registro>}
 * @phpstan-type Placar array{rows: list<Linha>, terminou_em: CarbonImmutable|null, descartes: array<string, int>, sem_vendedor: int}
 */
class ChallengeScoreboard
{
    /** Fontes gravadas pelos importadores; visitas delas não contam (R-21). */
    /** Origem do registro: efetivado no sistema ou lead "Matriculado" da planilha/importação (R-15). */
    public const FONTE_SISTEMA = 'sistema';

    public const FONTE_PLANILHA = 'planilha';

    public const FONTES_IMPORTADAS = [
        LegacyLeadImportService::SOURCE_MANUAL,
        LegacyLeadImportService::SOURCE_SHEET,
    ];

    /**
     * @return array{
     *     rows: list<Linha>,
     *     terminou_em: CarbonImmutable|null,
     *     descartes: array<string, int>,
     *     sem_vendedor: int
     * }
     */
    public function compute(Desafio $desafio, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $inicio = CarbonImmutable::instance($desafio->inicio);
        $fim = CarbonImmutable::instance($desafio->fim);
        $janelaFim = $now->lessThan($fim) ? $now : $fim;
        $unitIds = array_values(array_map('intval', $desafio->unidade_ids));

        if ($now->lessThan($inicio)) {
            return $this->result($desafio, [], null, [], 0);
        }

        [$records, $descartes] = $desafio->contaVisitas()
            ? $this->visitRecords($desafio, $unitIds, $inicio, $fim, $now)
            : $this->enrollmentRecords($unitIds, $inicio, $janelaFim);

        $semVendedor = 0;
        if ($desafio->porVendedor()) {
            $semVendedor = $records->whereNull('vendedor_id')->count();
            $sellerIds = $records->pluck('vendedor_id')->filter()->unique()->values();
            $sellers = Vendedor::query()->with('unidade:id,nome')->findMany($sellerIds->all())->keyBy('id');
            $participants = $sellerIds->map(fn (int $sellerId): array => [
                'key' => 'v:'.$sellerId,
                'unidade_id' => $sellers->get($sellerId)?->unidade_id,
                'vendedor_id' => $sellerId,
                'rotulo' => trim(($sellers->get($sellerId)->nome ?? 'Vendedor').' · '.($sellers->get($sellerId)?->unidade->nome ?? '')),
                'meta' => null,
                'registros' => $records->where('vendedor_id', $sellerId)->values(),
            ]);
        } else {
            $units = Unidade::query()->findMany($unitIds)->keyBy('id');
            $participants = collect($unitIds)->map(fn (int $unitId): array => [
                'key' => 'u:'.$unitId,
                'unidade_id' => $unitId,
                'vendedor_id' => null,
                'rotulo' => $units->get($unitId)->nome ?? 'Unidade '.$unitId,
                'meta' => $desafio->metaDe($unitId),
                'registros' => $records->where('unidade_id', $unitId)->values(),
            ]);
        }

        $terminouEm = null;
        if ($desafio->isCorrida()) {
            $alvo = max(1, (int) $desafio->alvo);
            $reachTimes = $participants
                ->map(fn (array $p) => $p['registros']->count() >= $alvo ? $p['registros'][$alvo - 1]['em'] : null)
                ->filter()
                ->sort()
                ->values();
            $vagas = min($this->scoringSlots($desafio), count($unitIds));
            // A corrida termina quando não há mais pontos a distribuir (R-41).
            if ($vagas > 0 && $reachTimes->count() >= $vagas) {
                $terminouEm = CarbonImmutable::parse($reachTimes[$vagas - 1]);
                $limite = $terminouEm->toIso8601String();
                $participants = $participants->map(function (array $p) use ($limite): array {
                    $p['registros'] = $p['registros']->filter(fn (array $r): bool => $r['em'] <= $limite)->values();

                    return $p;
                });
            }
        }

        if ($desafio->individual() && $participants->isNotEmpty()) {
            // Missão individual termina antes do fim se todas baterem a meta (R-74).
            $reachTimes = $participants->map(fn (array $p) => $p['meta'] !== null && $p['registros']->count() >= $p['meta'] ? $p['registros'][$p['meta'] - 1]['em'] : null);
            if ($reachTimes->filter()->count() === $participants->count()) {
                $terminouEm = CarbonImmutable::parse($reachTimes->sort()->last());
            }
        }

        if ($terminouEm === null && $now->greaterThan($fim)) {
            $terminouEm = $fim;
        }

        return $this->result($desafio, $participants->all(), $terminouEm, $descartes, $semVendedor);
    }

    /**
     * Executa a apuração periódica (R-43): grava o término e, passada a janela
     * de conferência, congela o resultado oficial (R-42).
     */
    public function apurar(Desafio $desafio, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());

        if ($desafio->cancelado_em !== null || $desafio->congelado_em !== null || $now->lessThan($desafio->inicio)) {
            return false;
        }

        $placar = $this->compute($desafio, $now);
        $terminouEm = $placar['terminou_em'];

        if ($terminouEm === null || $now->lessThan($terminouEm->addHours(Desafio::JANELA_CONFERENCIA_HORAS))) {
            $novo = $terminouEm?->toDateTimeString();
            if ($desafio->terminou_em?->toDateTimeString() !== $novo) {
                $desafio->forceFill(['terminou_em' => $terminouEm])->save();
            }

            return false;
        }

        DB::transaction(function () use ($desafio, $placar, $now, $terminouEm): void {
            $locked = Desafio::query()->lockForUpdate()->findOrFail($desafio->id);
            if ($locked->congelado_em !== null || $locked->cancelado_em !== null) {
                return;
            }

            DesafioResultado::query()->where('desafio_id', $locked->id)->delete();
            foreach ($placar['rows'] as $row) {
                DesafioResultado::query()->create([
                    'desafio_id' => $locked->id,
                    'unidade_id' => $row['unidade_id'],
                    'vendedor_id' => $row['vendedor_id'],
                    'rotulo' => $row['rotulo'],
                    'posicao' => $row['posicao'],
                    'valor' => $row['valor'],
                    'pontos' => $row['pontos'],
                    'alcancado_em' => $row['alcancado_em'],
                    'registros' => $row['registros'],
                ]);
            }

            $locked->forceFill(['terminou_em' => $terminouEm, 'congelado_em' => $now])->save();
        });

        $desafio->refresh();

        return $desafio->congelado_em !== null;
    }

    /**
     * Placar oficial (congelado) no mesmo formato do provisório.
     *
     * @return list<Linha>
     */
    public function frozenRows(Desafio $desafio): array
    {
        $resultados = $desafio->resultados()->get();
        $max = max(1, (int) $resultados->max('valor'));

        return array_values($resultados->map(fn (DesafioResultado $r): array => [
            'key' => $r->vendedor_id ? 'v:'.$r->vendedor_id : 'u:'.$r->unidade_id,
            'unidade_id' => $r->unidade_id,
            'vendedor_id' => $r->vendedor_id,
            'rotulo' => $r->rotulo,
            'meta' => $desafio->metaDe($r->unidade_id),
            'valor' => $r->valor,
            'alcancado_em' => $r->alcancado_em ? CarbonImmutable::instance($r->alcancado_em) : null,
            'chegou' => $this->reached($desafio, $r->valor, $desafio->metaDe($r->unidade_id)),
            'posicao' => $r->posicao,
            'pontos' => $r->pontos,
            'progresso' => $this->progress($desafio, $r->valor, $max, $desafio->metaDe($r->unidade_id)),
            'registros' => array_values(array_map(fn (array $registro): array => [
                'id' => (int) $registro['id'],
                'em' => (string) $registro['em'],
                'vendedor_id' => isset($registro['vendedor_id']) ? (int) $registro['vendedor_id'] : null,
                'fonte' => (string) ($registro['fonte'] ?? self::FONTE_SISTEMA),
            ], $r->registros)),
        ])->all());
    }

    /**
     * Matrículas válidas pelas mesmas regras dos desafios (R-10 a R-14), para
     * blocos da arena fora de um desafio (ex.: "Tripulantes da semana").
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, array{id: int, em: string, unidade_id: int, vendedor_id: int|null, fonte: string}>
     */
    public function enrollments(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim): Collection
    {
        return $this->enrollmentRecords($unitIds, $inicio, $fim)[0];
    }

    public function scoringSlots(Desafio $desafio): int
    {
        if ($desafio->porVendedor()) {
            return 1;
        }

        return count(array_filter(Desafio::TABELA_PONTOS[$desafio->pontos] ?? [$desafio->pontos]));
    }

    /**
     * Matrículas efetivadas no sistema (R-10 a R-14).
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, array{id: int, em: string, unidade_id: int, vendedor_id: int|null, fonte: string}>, 1: array<string, int>}
     */
    private function enrollmentRecords(array $unitIds, CarbonImmutable $inicio, CarbonImmutable $janelaFim): array
    {
        $candidates = Matricula::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereBetween('created_at', [$inicio, $janelaFim])
            ->with(['visita:id,vendedor_id,lead_id', 'lead:id,vendedor_id'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'unidade_id', 'lead_id', 'visita_id', 'status', 'created_at']);

        $seen = [];
        $descartes = ['canceladas' => 0, 'duplicadas' => 0];
        $records = collect();

        foreach ($candidates as $enrollment) {
            if ($enrollment->status !== 'Ativa') {
                $descartes['canceladas']++;

                continue;
            }

            $aluno = $enrollment->lead_id ? 'l'.$enrollment->lead_id : 'v'.$enrollment->visita_id;
            if (isset($seen[$aluno])) {
                $descartes['duplicadas']++;

                continue;
            }
            $seen[$aluno] = true;

            $sellerId = $enrollment->visita->vendedor_id ?? $enrollment->lead?->vendedor_id;
            $records->push([
                'id' => $enrollment->id,
                'em' => CarbonImmutable::instance($enrollment->created_at)->toIso8601String(),
                'unidade_id' => (int) $enrollment->unidade_id,
                'vendedor_id' => $sellerId !== null ? (int) $sellerId : null,
                'fonte' => self::FONTE_SISTEMA,
            ]);
        }

        // Leads "Matriculado" vindas da planilha/importação, pela data de matrícula (R-15, D-046).
        // Lead com matrícula no sistema (direta ou pela visita) fica só com a do sistema.
        $planilha = Lead::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereHas('status', fn (Builder $query) => $query->where('nome', 'Matriculado'))
            ->where(fn (Builder $query) => $query
                ->whereBetween('data_matricula', [$inicio, $janelaFim])
                ->orWhere(fn (Builder $undated) => $undated
                    ->whereNull('data_matricula')
                    ->whereBetween('data', [$inicio, $janelaFim])))
            ->whereDoesntHave('matriculas')
            ->whereDoesntHave('visitas', fn (Builder $query) => $query->whereHas('matriculas'))
            ->get(['id', 'unidade_id', 'vendedor_id', 'data', 'data_matricula']);

        foreach ($planilha as $lead) {
            if (isset($seen['l'.$lead->id])) {
                $descartes['duplicadas']++;

                continue;
            }
            $seen['l'.$lead->id] = true;
            $quando = $lead->data_matricula ?? $lead->data;
            $records->push([
                'id' => $lead->id,
                'em' => CarbonImmutable::parse($quando)->toIso8601String(),
                'unidade_id' => (int) $lead->unidade_id,
                'vendedor_id' => $lead->vendedor_id !== null ? (int) $lead->vendedor_id : null,
                'fonte' => self::FONTE_PLANILHA,
            ]);
        }
        $records = $records->sortBy([['em', 'asc'], ['id', 'asc']])->values();

        // Reativadas durante o desafio, mas efetivadas antes dele (R-11).
        $descartes['reativadas_fora_do_periodo'] = MatriculaAudit::query()
            ->where('acao', 'Reativada')
            ->whereBetween('created_at', [$inicio, $janelaFim])
            ->whereHas('matricula', fn (Builder $query) => $query
                ->whereIn('unidade_id', $unitIds)
                ->where('created_at', '<', $inicio))
            ->distinct()
            ->count('matricula_id');

        return [$records, $descartes];
    }

    /**
     * Visitas lançadas no sistema (R-20 a R-23).
     *
     * @param  list<int>  $unitIds
     * @return array{0: Collection<int, array{id: int, em: string, unidade_id: int, vendedor_id: int|null, fonte: string}>, 1: array<string, int>}
     */
    private function visitRecords(Desafio $desafio, array $unitIds, CarbonImmutable $inicio, CarbonImmutable $fim, CarbonImmutable $now): array
    {
        $limiteLancamento = $fim->addHours(Desafio::JANELA_CONFERENCIA_HORAS);
        $limite = $now->lessThan($limiteLancamento) ? $now : $limiteLancamento;
        $ultimaData = ($now->lessThan($fim) ? $now : $fim)->toDateString();

        $base = fn (): Builder => Visita::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereDate('data', '>=', $inicio->toDateString())
            ->whereDate('data', '<=', $ultimaData);
        $importFilter = fn (Builder $query) => $query->whereNull('fonte')->orWhereNotIn('fonte', self::FONTES_IMPORTADAS);

        $records = $base()
            ->where($importFilter)
            ->whereBetween('created_at', [$inicio, $limite])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'unidade_id', 'vendedor_id', 'created_at'])
            ->map(fn (Visita $visit): array => [
                'id' => $visit->id,
                'em' => CarbonImmutable::instance($visit->created_at)->toIso8601String(),
                'unidade_id' => (int) $visit->unidade_id,
                'vendedor_id' => $visit->vendedor_id !== null ? (int) $visit->vendedor_id : null,
                'fonte' => self::FONTE_SISTEMA,
            ])
            ->values();

        $descartes = [
            'importadas' => $base()->whereIn('fonte', self::FONTES_IMPORTADAS)->count(),
            'lancadas_fora_do_prazo' => $base()
                ->where($importFilter)
                ->where(fn (Builder $query) => $query
                    ->where('created_at', '<', $inicio)
                    ->orWhere('created_at', '>', $limite))
                ->count(),
        ];

        return [$records, $descartes];
    }

    /**
     * @param  array<int, array{key: string, unidade_id: int|null, vendedor_id: int|null, rotulo: string, meta: int|null, registros: Collection<int, array{id: int, em: string, unidade_id: int, vendedor_id: int|null, fonte: string}>}>  $participants
     * @param  array<string, int>  $descartes
     * @return array{
     *     rows: list<Linha>,
     *     terminou_em: CarbonImmutable|null,
     *     descartes: array<string, int>,
     *     sem_vendedor: int
     * }
     */
    private function result(Desafio $desafio, array $participants, ?CarbonImmutable $terminouEm, array $descartes, int $semVendedor): array
    {
        $rows = collect($participants)->map(function (array $p) use ($desafio): array {
            $registros = $p['registros'];
            $valor = $registros->count();
            $chegou = $this->reached($desafio, $valor, $p['meta']);
            $linha = $desafio->individual() ? (int) $p['meta'] : max(1, (int) $desafio->alvo);
            $marco = $chegou ? $registros[$linha - 1]['em'] : ($registros->last()['em'] ?? null);

            return [
                'key' => $p['key'],
                'unidade_id' => $p['unidade_id'],
                'vendedor_id' => $p['vendedor_id'],
                'rotulo' => $p['rotulo'],
                'meta' => $p['meta'],
                'valor' => $valor,
                'alcancado_em' => $marco ? CarbonImmutable::parse($marco) : null,
                'chegou' => $chegou,
                'registros' => array_values($registros->map(fn (array $r): array => [
                    'id' => $r['id'],
                    'em' => $r['em'],
                    'vendedor_id' => $r['vendedor_id'],
                    'fonte' => $r['fonte'],
                ])->all()),
            ];
        });

        // Ordem: quem cruzou a chegada, maior valor (na individual, maior % da meta), quem chegou antes (R-44, R-73).
        $sorted = $rows->sort(function (array $a, array $b): int {
            if ($a['chegou'] !== $b['chegou']) {
                return $a['chegou'] ? -1 : 1;
            }
            if (! $a['chegou'] && $a['meta'] !== null && $b['meta'] !== null) {
                $ratio = ($b['valor'] * $a['meta']) <=> ($a['valor'] * $b['meta']);
                if ($ratio !== 0) {
                    return $ratio;
                }
            }
            if (! $a['chegou'] && $a['valor'] !== $b['valor']) {
                return $b['valor'] <=> $a['valor'];
            }
            $ta = $a['alcancado_em']?->getTimestamp() ?? PHP_INT_MAX;
            $tb = $b['alcancado_em']?->getTimestamp() ?? PHP_INT_MAX;

            return [$ta, $a['rotulo']] <=> [$tb, $b['rotulo']];
        })->values();

        $tabela = $desafio->porVendedor() ? [0, 0, 0] : (Desafio::TABELA_PONTOS[$desafio->pontos] ?? [$desafio->pontos, 0, 0]);
        $max = max(1, (int) $sorted->max('valor'));
        $posicao = 0;
        $anterior = null;
        $final = [];

        foreach ($sorted as $index => $row) {
            $assinatura = [$row['chegou'], $row['valor'], $row['meta'], $row['alcancado_em']?->getTimestamp()];
            if ($assinatura !== $anterior) {
                $posicao = $index + 1;
                $anterior = $assinatura;
            }

            $elegivel = $desafio->isCorrida() || $desafio->individual() ? $row['chegou'] : $row['valor'] > 0;
            $row['posicao'] = $posicao;
            // Na individual, toda escola que bate a própria meta leva os pontos da missão (R-72).
            $row['pontos'] = ! $elegivel ? 0 : ($desafio->individual() ? $desafio->pontos : ($tabela[$posicao - 1] ?? 0));
            $row['progresso'] = $this->progress($desafio, $row['valor'], $max, $row['meta']);
            $final[] = $row;
        }

        return [
            'rows' => $final,
            'terminou_em' => $terminouEm,
            'descartes' => $descartes,
            'sem_vendedor' => $semVendedor,
        ];
    }

    private function reached(Desafio $desafio, int $valor, ?int $meta): bool
    {
        if ($desafio->individual()) {
            return $meta !== null && $valor >= $meta;
        }

        return $desafio->isCorrida() && $valor >= max(1, (int) $desafio->alvo);
    }

    private function progress(Desafio $desafio, int $valor, int $max, ?int $meta = null): int
    {
        $base = match (true) {
            $desafio->individual() => max(1, (int) $meta),
            $desafio->isCorrida() => max(1, (int) $desafio->alvo),
            default => $max,
        };

        return (int) min(100, round($valor * 100 / $base));
    }
}
