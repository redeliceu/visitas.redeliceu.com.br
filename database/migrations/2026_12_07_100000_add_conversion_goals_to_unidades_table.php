<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Metas de conversão (%) de cada etapa do funil, definidas pelo master (D-050).
            $table->decimal('meta_conv_agendamento', 4, 1)->nullable();
            $table->decimal('meta_conv_visita', 4, 1)->nullable();
            $table->decimal('meta_conv_matricula', 4, 1)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn(['meta_conv_agendamento', 'meta_conv_visita', 'meta_conv_matricula']);
        });
    }
};
