<?php

namespace App\Console\Commands;

use App\Models\Agendamento;
use App\Models\Visita;
use App\Support\LegacyLeadImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Uso único. A primeira importação histórica gravou agendamentos antes de
 * existir a coluna `fonte`, que os preencheu como "Manual"; a importação
 * seguinte não os reconheceu e criou outro para a mesma lead e dia.
 *
 * Remove a cópia antiga ("Manual") e mantém a da importação. Quando a equipe
 * mexeu na cópia antiga, nada é apagado e o id é listado para revisão.
 * Sem --aplicar apenas simula. Mostra só contagens e ids.
 */
class RemoveDuplicateAppointments extends Command
{
    private const OLD_SOURCE = 'Manual';

    /** Situações que só uma pessoa marca. */
    private const SET_BY_TEAM = ['Cancelado', 'Não compareceu'];

    protected $signature = 'agendamentos:limpar-duplicados
        {--aplicar : Apaga as cópias (faça backup antes)}';

    protected $description = 'Remove os agendamentos duplicados pela importação histórica (simula por padrão)';

    public function handle(): int
    {
        $apply = (bool) $this->option('aplicar');
        $removable = [];
        $review = [];

        foreach ($this->pairs() as [$old, $kept]) {
            if ($this->workedOn($old, $kept)) {
                $review[] = $old->id;
            } else {
                $removable[$old->id] = $old->unidade_id;
            }
        }

        if (! $apply) {
            $this->info('Simulação: nada será alterado.');
        } elseif ($removable !== []) {
            DB::transaction(fn () => Agendamento::query()->whereKey(array_keys($removable))->delete());
        }

        $this->table(
            ['Unidade', $apply ? 'Cópias removidas' : 'Cópias que seriam removidas'],
            collect($removable)->countBy()->sortKeys()
                ->map(fn (int $total, int $unitId): array => [$unitId, $total])->values()->all(),
        );
        $this->line('Total: '.count($removable));

        if ($review !== []) {
            $this->warn(count($review).' agendamento(s) alterado(s) pela equipe ficam para revisão (ids): '.implode(', ', $review));
        }

        Log::info('agendamentos:limpar-duplicados', [
            'aplicado' => $apply,
            'removidos' => array_keys($removable),
            'revisar' => $review,
        ]);

        return self::SUCCESS;
    }

    /**
     * Cópia antiga e a que a substituiu: mesma lead, unidade e dia.
     *
     * @return Collection<int, array{0: Agendamento, 1: Agendamento}>
     */
    private function pairs(): Collection
    {
        return Agendamento::query()
            ->whereNotNull('lead_id')
            ->whereIn('fonte', [self::OLD_SOURCE, LegacyLeadImportService::SOURCE_MANUAL])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Agendamento $item): string => implode('|', [$item->unidade_id, $item->lead_id, $item->getRawOriginal('data')]))
            ->map(function (Collection $group): ?array {
                $kept = $group->firstWhere('fonte', LegacyLeadImportService::SOURCE_MANUAL);
                // Agendado pelo botão da lead guarda a situação anterior: não é cópia de importação.
                $old = $kept === null ? null : $group->first(
                    fn (Agendamento $item): bool => $item->fonte === self::OLD_SOURCE
                        && $item->id < $kept->id
                        && $item->getAttribute('lead_status_anterior_id') === null,
                );

                return $old === null ? null : [$old, $kept];
            })
            ->filter()
            ->values();
    }

    private function workedOn(Agendamento $old, Agendamento $kept): bool
    {
        // Visita que aponta para a cópia antiga foi registrada a partir dela.
        if (Visita::query()->where('agendamento_id', $old->id)->exists()) {
            return true;
        }

        if ($old->status !== $kept->status && in_array($old->status, self::SET_BY_TEAM, true)) {
            return true;
        }

        $editedLater = $old->updated_at !== null && $kept->created_at !== null
            && $old->updated_at->greaterThan($kept->created_at);

        return $editedLater && ($old->horario !== $kept->horario
            || trim((string) $old->observacoes) !== trim((string) $kept->observacoes));
    }
}
