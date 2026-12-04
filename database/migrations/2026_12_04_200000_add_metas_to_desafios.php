<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Metas de matrículas da escola, usadas nas missões individuais (D-044).
            $table->unsignedInteger('meta_semanal')->nullable()->after('ativo');
            $table->unsignedInteger('meta_mensal')->nullable()->after('meta_semanal');
        });

        Schema::table('desafios', function (Blueprint $table) {
            // Meta de cada escola na missão individual: {"unidade_id": meta}.
            $table->json('metas')->nullable()->after('unidade_ids');
        });
    }

    public function down(): void
    {
        Schema::table('desafios', function (Blueprint $table) {
            $table->dropColumn('metas');
        });

        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn(['meta_semanal', 'meta_mensal']);
        });
    }
};
