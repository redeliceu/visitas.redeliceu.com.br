<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('desafios', function (Blueprint $table) {
            $table->boolean('por_vendedor')->default(false)->after('metrica');
            $table->string('disputa', 32)->nullable()->after('por_vendedor');
        });

        Schema::table('desafio_resultados', function (Blueprint $table) {
            $table->unsignedInteger('base')->nullable()->after('valor');
            $table->json('destaque')->nullable()->after('registros');
        });
    }

    public function down(): void
    {
        Schema::table('desafio_resultados', function (Blueprint $table) {
            $table->dropColumn(['base', 'destaque']);
        });

        Schema::table('desafios', function (Blueprint $table) {
            $table->dropColumn(['por_vendedor', 'disputa']);
        });
    }
};
