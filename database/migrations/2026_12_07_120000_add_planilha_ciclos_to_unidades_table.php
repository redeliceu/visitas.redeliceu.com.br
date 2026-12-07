<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ciclos que a unidade importa da planilha (D-052); vazio importa tudo. */
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->json('planilha_ciclos')->nullable()->after('planilha_google_id');
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn('planilha_ciclos');
        });
    }
};
