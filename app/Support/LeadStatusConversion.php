<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Conversão das 12 situações antigas nas 6 da D-066, usada pela migration
 * `six_lead_statuses`. Tudo por query builder, sem eventos do modelo: não
 * grava histórico de situação nem abre conferência de matrícula (D-065).
 */
final class LeadStatusConversion
{
    public static function run(): void
    {
        DB::transaction(static function (): void {
            self::rename('Atendendo', LeadStatuses::EM_CONTATO);
            self::rename('Agendado', LeadStatuses::VISITA_AGENDADA);

            foreach (LeadStatuses::ALL as $order => $name) {
                $id = self::statusId($name);
                $values = ['ativo' => true, 'ordem' => $order + 1, 'updated_at' => now()];

                if ($id === null) {
                    DB::table('lead_status')->insert(['nome' => $name, 'created_at' => now()] + $values);
                } else {
                    DB::table('lead_status')->where('id', $id)->update($values);
                }
            }

            foreach (LeadStatuses::LEGACY as $old => [$new, $flags]) {
                $oldId = self::statusId($old);

                if ($oldId === null) {
                    continue;
                }

                DB::table('leads')
                    ->where('status_id', $oldId)
                    ->update(['status_id' => self::statusId($new)] + $flags);
                // Situação a restaurar se o agendamento for cancelado.
                DB::table('agendamentos')
                    ->where('lead_status_anterior_id', $oldId)
                    ->update(['lead_status_anterior_id' => self::statusId($new)]);

                DB::table('lead_status')->where('id', $oldId)->update([
                    'ativo' => false,
                    'ordem' => 100 + array_search($old, array_keys(LeadStatuses::LEGACY), true),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    private static function statusId(string $name): ?int
    {
        $id = DB::table('lead_status')->where('nome', $name)->value('id');

        return $id === null ? null : (int) $id;
    }

    private static function rename(string $from, string $to): void
    {
        if (self::statusId($to) === null && self::statusId($from) !== null) {
            DB::table('lead_status')->where('nome', $from)->update(['nome' => $to, 'updated_at' => now()]);
        }
    }
}
