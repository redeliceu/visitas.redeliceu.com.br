<?php

namespace App\Support;

use App\Models\Matricula;
use App\Models\PlanilhaLinha;
use App\Models\Unidade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Visitas contadas pela "Data Visita" da planilha (D-069), a partir do retrato
 * das linhas (planilha_linhas). Qualquer STATUS conta. Mesma família na mesma
 * visita conta 1: mesma unidade, mesmo contato (telefone ou e-mail) e mesma
 * data. Linha sem telefone e sem e-mail conta sozinha. Se as linhas da mesma
 * visita têm atendentes diferentes, vale a mais de baixo.
 *
 * @phpstan-type VisitaPlanilha array{id: int, unidade_id: int, vendedor_id: int|null, data_visita: string, vista_em: CarbonImmutable|null, familia: string, contato: string|null, linhas: list<int>, alunos: list<string>, matriculado: bool}
 * @phpstan-type ContatoPlanilha array{id: int, unidade_id: int, vendedor_id: int|null, data_contato: string, familia: string}
 */
class SheetVisits
{
    public const TIMEZONE = 'America/Sao_Paulo';

    /**
     * Unidades com planilha cadastrada: para elas, a planilha é a fonte das visitas.
     *
     * @param  list<int>  $unitIds
     * @return list<int>
     */
    public function sheetUnitIds(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        return array_values(array_map('intval', Unidade::query()
            ->whereIn('id', $unitIds)
            ->whereNotNull('planilha_google_id')
            ->pluck('id')
            ->all()));
    }

    /**
     * Visitas com "Data Visita" entre $from e $to (inclusive), já sem as
     * repetidas da mesma família, em ordem de data e de quando foram vistas.
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, VisitaPlanilha>
     */
    public function visits(array $unitIds, string $from, string $to): Collection
    {
        if ($unitIds === [] || $from > $to) {
            return collect();
        }

        $rows = PlanilhaLinha::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereNotNull('data_visita')
            ->whereDate('data_visita', '>=', $from)
            ->whereDate('data_visita', '<=', $to)
            ->orderBy('unidade_id')
            ->orderBy('linha')
            ->orderBy('id')
            ->get();

        return $rows
            ->groupBy(fn (PlanilhaLinha $row): string => $this->family($row).'|'.$row->data_visita?->toDateString())
            ->map(function (Collection $group): array {
                /** @var Collection<int, PlanilhaLinha> $group */
                $bottom = $group->last();
                $seen = $group->pluck('visita_vista_em')->filter()->min();

                return [
                    'id' => (int) $bottom->id,
                    'unidade_id' => (int) $bottom->unidade_id,
                    'vendedor_id' => $this->bottomSeller($group),
                    'data_visita' => (string) $bottom->data_visita?->toDateString(),
                    'vista_em' => $seen === null ? null : CarbonImmutable::instance($seen),
                    'familia' => $this->family($bottom),
                    'contato' => $bottom->contato,
                    'linhas' => array_values($group->pluck('linha')->map(fn ($linha): int => (int) $linha)->all()),
                    'alunos' => array_values($group->pluck('aluno')->filter()->map(fn ($aluno): string => (string) $aluno)->all()),
                    'matriculado' => $group->contains(fn (PlanilhaLinha $row): bool => SheetCycles::normalize((string) $row->status) === SheetCycles::normalize(LeadStatuses::MATRICULADO)),
                ];
            })
            ->sortBy([
                ['data_visita', 'asc'],
                fn (array $a, array $b): int => [$a['vista_em']?->getTimestamp() ?? 0, $a['id']] <=> [$b['vista_em']?->getTimestamp() ?? 0, $b['id']],
            ])
            ->values();
    }

    /**
     * Famílias com "Data do contato" entre $from e $to, uma por família.
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, ContatoPlanilha>
     */
    public function contacts(array $unitIds, string $from, string $to): Collection
    {
        if ($unitIds === [] || $from > $to) {
            return collect();
        }

        return PlanilhaLinha::query()
            ->whereIn('unidade_id', $unitIds)
            ->whereNotNull('data_contato')
            ->whereDate('data_contato', '>=', $from)
            ->whereDate('data_contato', '<=', $to)
            ->orderBy('unidade_id')
            ->orderBy('linha')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (PlanilhaLinha $row): string => $this->family($row))
            ->map(function (Collection $group): array {
                /** @var Collection<int, PlanilhaLinha> $group */
                $bottom = $group->last();

                return [
                    'id' => (int) $bottom->id,
                    'unidade_id' => (int) $bottom->unidade_id,
                    'vendedor_id' => $this->bottomSeller($group),
                    'data_contato' => (string) $group->min(fn (PlanilhaLinha $row): string => (string) $row->data_contato?->toDateString()),
                    'familia' => $this->family($bottom),
                ];
            })
            ->values();
    }

    /**
     * Visita convertida em matrícula: STATUS "Matriculado" em alguma linha da
     * mesma visita ou matrícula ativa no sistema para o mesmo contato, feita a
     * partir da data da visita.
     *
     * @param  Collection<int, VisitaPlanilha>  $visits
     * @return Collection<int, VisitaPlanilha>
     */
    public function withSystemEnrollments(Collection $visits): Collection
    {
        $pending = $visits->filter(fn (array $visit): bool => ! $visit['matriculado'] && $visit['contato'] !== null);
        if ($pending->isEmpty()) {
            return $visits;
        }

        $enrolledSince = [];
        Matricula::query()
            ->whereIn('unidade_id', $pending->pluck('unidade_id')->unique()->all())
            ->where('status', 'Ativa')
            ->with(['lead:id,telefone,telefone_secundario,email', 'visita:id,lead_id,telefone,telefone2', 'visita.lead:id,telefone,telefone_secundario,email'])
            ->get(['id', 'unidade_id', 'lead_id', 'visita_id', 'data', 'created_at'])
            ->each(function (Matricula $enrollment) use (&$enrolledSince): void {
                $lead = $enrollment->lead ?? $enrollment->visita?->lead;
                $contacts = array_filter([
                    self::phoneKey($lead?->telefone),
                    self::phoneKey($lead?->telefone_secundario),
                    self::emailKey($lead?->email),
                    self::phoneKey($enrollment->visita?->telefone),
                    self::phoneKey($enrollment->visita?->telefone2),
                ]);
                $date = CarbonImmutable::parse($enrollment->data ?? $enrollment->created_at)->toDateString();

                foreach ($contacts as $contact) {
                    $key = $enrollment->unidade_id.'|'.$contact;
                    $enrolledSince[$key] = isset($enrolledSince[$key]) ? max($enrolledSince[$key], $date) : $date;
                }
            });

        return $visits->map(function (array $visit) use ($enrolledSince): array {
            $since = $visit['contato'] === null ? null : ($enrolledSince[$visit['unidade_id'].'|'.$visit['contato']] ?? null);
            $visit['matriculado'] = $visit['matriculado'] || ($since !== null && $since >= $visit['data_visita']);

            return $visit;
        });
    }

    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/u', '', (string) $phone);

        return is_string($digits) && $digits !== '' ? $digits : null;
    }

    public static function emailKey(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' ? $email : null;
    }

    /** A família da linha: unidade + contato; sem contato, a própria linha. */
    private function family(PlanilhaLinha $row): string
    {
        return $row->contato !== null && $row->contato !== ''
            ? $row->unidade_id.'|'.$row->contato
            : 'linha:'.$row->id;
    }

    /**
     * A atendente da linha mais de baixo que tem uma.
     *
     * @param  Collection<int, PlanilhaLinha>  $group
     */
    private function bottomSeller(Collection $group): ?int
    {
        $seller = $group->reverse()->first(fn (PlanilhaLinha $row): bool => $row->vendedor_id !== null)?->vendedor_id;

        return $seller === null ? null : (int) $seller;
    }
}
