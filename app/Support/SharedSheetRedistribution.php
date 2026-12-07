<?php

namespace App\Support;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadHistory;
use App\Models\Serie;
use App\Models\Unidade;
use App\Models\Vendedor;
use App\Models\Visita;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Corrige leads importadas da planilha compartilhada antes da separação por
 * ciclo (D-052): move para a unidade certa ou remove a cópia repetida.
 *
 * Nada que a equipe trabalhou no sistema é apagado; o que não dá para decidir
 * fica onde está e é listado pelo id.
 */
class SharedSheetRedistribution
{
    private const IMPORTED = [LegacyLeadImportService::SOURCE_SHEET, LegacyLeadImportService::SOURCE_MANUAL];

    /**
     * @param  Collection<int, Unidade>  $units  unidades que dividem a mesma planilha
     * @return array{unidades: array<int, array{movidas: int, copias_removidas: int, sem_ciclo: int}>, revisar: list<int>, vendedores_criados: int}
     */
    public function run(Collection $units, bool $apply): array
    {
        DB::beginTransaction();

        try {
            $result = $this->redistribute($units);
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        // A simulação percorre o mesmo caminho e desfaz tudo no fim.
        $apply ? DB::commit() : DB::rollBack();

        return $result;
    }

    /**
     * @param  Collection<int, Unidade>  $units
     * @return array{unidades: array<int, array{movidas: int, copias_removidas: int, sem_ciclo: int}>, revisar: list<int>, vendedores_criados: int}
     */
    private function redistribute(Collection $units): array
    {
        $cycles = new SheetCycles;
        $seriesNames = Serie::query()->pluck('nome', 'id');
        $unitByCycle = [];

        foreach ($units as $unit) {
            foreach (SheetCycles::of($unit) as $cycleId) {
                $unitByCycle[$cycleId] = $unit->id;
            }
        }

        // Eventos por unidade; as contagens são feitas no fim.
        $moved = [];
        $removed = [];
        $unknown = [];
        $review = [];
        $createdSellers = 0;
        $leads = Lead::query()->whereIn('unidade_id', $units->pluck('id'))->orderBy('id')->get()->keyBy('id');
        $byContact = [];

        foreach ($leads as $lead) {
            foreach ($this->keys($lead) as $key) {
                $byContact[$key][] = $lead->id;
            }
        }

        foreach ($leads->keys()->all() as $id) {
            $lead = $leads->get($id);

            if ($lead === null || ! in_array($lead->origem, self::IMPORTED, true)) {
                continue;
            }

            $from = (int) $lead->getAttribute('unidade_id');
            $cycleId = $lead->getAttribute('ciclo_id')
                ?? $cycles->fromSeries($seriesNames->get($lead->getAttribute('serie_id')));
            $to = $cycleId === null ? null : ($unitByCycle[(int) $cycleId] ?? null);

            if ($to === null) {
                $unknown[] = $from;

                continue;
            }

            if ($to === $from) {
                continue;
            }

            $twins = collect($this->keys($lead))
                ->flatMap(fn (string $key): array => $byContact[$key] ?? [])
                ->unique()
                ->map(fn (int $twinId): ?Lead => $leads->get($twinId))
                ->filter(fn (?Lead $twin): bool => $twin !== null && (int) $twin->getAttribute('unidade_id') === $to)
                ->values();

            if ($twins->isNotEmpty()) {
                if (! $this->wasWorkedOn($lead)) {
                    $this->remove($lead);
                    $leads->forget($id);
                    $removed[] = $from;

                    continue;
                }

                // A cópia errada foi trabalhada e a certa não: fica a trabalhada.
                $twin = $twins->first();

                if ($twins->count() > 1 || ! in_array($twin->origem, self::IMPORTED, true)
                    || $this->wasWorkedOn($twin) || $lead->matriculas()->exists()) {
                    $review[] = $lead->id;

                    continue;
                }

                $this->remove($twin);
                $leads->forget($twin->id);
                $removed[] = $to;
            }

            // A turma da matrícula pertence à unidade de origem.
            if ($lead->matriculas()->exists()) {
                $review[] = $lead->id;

                continue;
            }

            $this->move($lead, $units->firstWhere('id', $from), $units->firstWhere('id', $to), $createdSellers);
            $moved[] = $from;
        }

        $count = fn (array $events, int $unitId): int => count(array_keys($events, $unitId, true));

        return [
            'unidades' => $units->mapWithKeys(fn (Unidade $unit): array => [$unit->id => [
                'movidas' => $count($moved, $unit->id),
                'copias_removidas' => $count($removed, $unit->id),
                'sem_ciclo' => $count($unknown, $unit->id),
            ]])->all(),
            'revisar' => $review,
            'vendedores_criados' => $createdSellers,
        ];
    }

    /**
     * Contato + aluno, como o importador casa uma linha com uma lead.
     *
     * @return list<string>
     */
    private function keys(Lead $lead): array
    {
        $student = SheetCycles::normalize((string) $lead->aluno);
        $contacts = array_filter([
            preg_replace('/\D+/', '', (string) $lead->telefone),
            preg_replace('/\D+/', '', (string) $lead->telefone_secundario),
            mb_strtolower(trim((string) $lead->email)),
        ]);

        return array_values(array_unique(array_map(fn (string $contact): string => $contact.'|'.$student, $contacts)));
    }

    /** Alguém da equipe mexeu nesta lead ou nos registros dela pelo sistema? */
    private function wasWorkedOn(Lead $lead): bool
    {
        // Importação grava e liga os registros no mesmo instante.
        $editedLater = fn (Agendamento|Visita $record): bool => $record->created_at !== null
            && $record->updated_at !== null
            && $record->created_at->diffInSeconds($record->updated_at) > 60;

        return $lead->matriculas()->exists()
            || LeadFollowUp::withTrashed()->where('lead_id', $lead->id)->exists()
            || $lead->editHistories()->whereNotNull('user_id')->exists()
            || $lead->statusHistories()->whereNotNull('changed_by')->exists()
            || $lead->agendamentos()->get()->contains(fn (Agendamento $item): bool => ! in_array($item->fonte, self::IMPORTED, true)
                || ! in_array($item->status, ['Agendado', 'Compareceu'], true)
                || ($item->visita_id === null && $editedLater($item)))
            || $lead->visitas()->get()->contains(fn (Visita $item): bool => ! in_array($item->fonte, self::IMPORTED, true)
                || $editedLater($item));
    }

    private function remove(Lead $lead): void
    {
        Visita::query()->where('lead_id', $lead->id)->delete();
        Agendamento::query()->where('lead_id', $lead->id)->delete();
        $lead->delete();
    }

    /** Muda a unidade sem alterar as datas de agendamentos e visitas. */
    private function move(Lead $lead, ?Unidade $from, ?Unidade $to, int &$createdSellers): void
    {
        if ($from === null || $to === null) {
            return;
        }

        $sellers = [];
        $sellerInTarget = function (mixed $sellerId) use ($to, &$sellers, &$createdSellers): ?int {
            if ($sellerId === null) {
                return null;
            }

            return $sellers[$sellerId] ??= (function () use ($sellerId, $to, &$createdSellers): ?int {
                $current = Vendedor::query()->find($sellerId);

                if (! $current instanceof Vendedor) {
                    return null;
                }

                $name = SheetCycles::normalize($current->nome);
                $same = Vendedor::query()->where('unidade_id', $to->id)->orderByDesc('ativo')->orderBy('id')->get()
                    ->first(fn (Vendedor $seller): bool => SheetCycles::normalize($seller->nome) === $name);

                if ($same !== null) {
                    return $same->id;
                }

                $createdSellers++;

                return Vendedor::query()->create(['unidade_id' => $to->id, 'nome' => $current->nome, 'ativo' => true])->id;
            })();
        };

        foreach ([(new Agendamento)->getTable(), (new Visita)->getTable()] as $table) {
            foreach (DB::table($table)->where('lead_id', $lead->id)->get(['id', 'vendedor_id']) as $record) {
                DB::table($table)->where('id', $record->id)->update([
                    'unidade_id' => $to->id,
                    'vendedor_id' => $sellerInTarget($record->vendedor_id),
                ]);
            }
        }

        foreach (LeadFollowUp::withTrashed()->where('lead_id', $lead->id)->get(['id', 'vendedor_id']) as $followUp) {
            DB::table($followUp->getTable())->where('id', $followUp->id)
                ->update(['vendedor_id' => $sellerInTarget($followUp->vendedor_id)]);
        }

        $lead->forceFill([
            'unidade_id' => $to->id,
            'vendedor_id' => $sellerInTarget($lead->getAttribute('vendedor_id')),
        ])->save();

        LeadHistory::query()->create([
            'lead_id' => $lead->id,
            'user_id' => null,
            'changes' => [['field' => 'Unidade', 'old' => $from->nome, 'new' => $to->nome]],
            'created_at' => now(),
        ]);
    }
}
