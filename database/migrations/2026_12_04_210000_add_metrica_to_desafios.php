<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('desafios', function (Blueprint $table) {
            // Métrica avaliada na missão individual: matriculas ou visitas (R-76).
            $table->string('metrica', 16)->nullable()->after('metas');
        });
    }

    public function down(): void
    {
        Schema::table('desafios', function (Blueprint $table) {
            $table->dropColumn('metrica');
        });
    }
};
