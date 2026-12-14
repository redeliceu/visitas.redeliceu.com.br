<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Datas das matrículas marcadas na planilha na última importação, para conferir com o Sponte.
            $table->json('planilha_matriculas')->nullable()->after('planilha_versao');
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            $table->dropColumn('planilha_matriculas');
        });
    }
};
