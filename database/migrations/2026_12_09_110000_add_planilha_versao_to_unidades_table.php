<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Impressão digital da planilha na última importação: evita baixar de novo o que não mudou.
            $table->string('planilha_versao', 64)->nullable()->after('planilha_importada_em');
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn('planilha_versao');
        });
    }
};
