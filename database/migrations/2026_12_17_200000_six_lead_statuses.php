<?php

use App\Support\LeadStatusConversion;
use App\Support\LeadStatuses;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-066 (Fase 4 do vendedor): as 12 situações da lead viram 6.
 *
 * - Atendendo vira "Em contato" e Agendado vira "Visita agendada" (renomeadas,
 *   mantêm o id e o histórico).
 * - As demais situações antigas passam as leads para a situação nova com a
 *   marcação correspondente e ficam desativadas (não apagadas).
 * - Tudo por query builder, sem eventos do modelo: não grava histórico de
 *   situação nem abre conferência de matrícula (D-065) para as leads movidas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->boolean('negociando')->default(false)->after('status_id');
            $table->boolean('nao_responde')->default(false)->after('negociando');
            // rematricula | aluno: separa de nova matrícula nos números.
            $table->string('tipo_matricula', 20)->nullable()->after('nao_responde');
            $table->string('motivo_perda', 60)->nullable()->after('tipo_matricula');
        });

        // Instalação nova: as situações vêm do LeadStatusSeeder.
        if (! DB::table('lead_status')->exists()) {
            return;
        }

        LeadStatusConversion::run();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            foreach (LeadStatuses::LEGACY as $old => [$new, $flags]) {
                $oldId = $this->statusId($old);

                if ($oldId === null || $flags === []) {
                    continue;
                }

                DB::table('lead_status')->where('id', $oldId)->update(['ativo' => true]);
                $query = DB::table('leads')->where('status_id', $this->statusId($new));

                foreach ($flags as $column => $value) {
                    $query->where($column, $value);
                }

                $query->update(['status_id' => $oldId]);
            }

            foreach (['Follow-up'] as $old) {
                DB::table('lead_status')->where('nome', $old)->update(['ativo' => true]);
            }

            $this->rename(LeadStatuses::EM_CONTATO, 'Atendendo');
            $this->rename(LeadStatuses::VISITA_AGENDADA, 'Agendado');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['negociando', 'nao_responde', 'tipo_matricula', 'motivo_perda']);
        });
    }

    private function statusId(string $name): ?int
    {
        $id = DB::table('lead_status')->where('nome', $name)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function rename(string $from, string $to): void
    {
        if ($this->statusId($to) === null && $this->statusId($from) !== null) {
            DB::table('lead_status')->where('nome', $from)->update(['nome' => $to, 'updated_at' => now()]);
        }
    }
};
