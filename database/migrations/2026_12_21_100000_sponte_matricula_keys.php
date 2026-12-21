<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chaves com hash para sugerir o contrato na conferência (D-067).
        Schema::table('sponte_matriculas', function (Blueprint $table) {
            $table->char('chave_nome_nasc', 64)->nullable();
            $table->char('chave_nome', 64)->nullable();
            $table->char('chave_tel1', 64)->nullable();
            $table->char('chave_tel2', 64)->nullable();
            $table->char('chave_email', 64)->nullable();

            $table->index(['unidade_id', 'chave_nome_nasc']);
            $table->index(['unidade_id', 'chave_nome']);
        });

        // Contrato do Sponte confirmado pelo vendedor a partir da sugestão.
        Schema::table('matricula_conferencias', function (Blueprint $table) {
            $table->unsignedBigInteger('sponte_contrato_id')->nullable()->after('motivo');
        });
    }

    public function down(): void
    {
        Schema::table('matricula_conferencias', function (Blueprint $table) {
            $table->dropColumn('sponte_contrato_id');
        });

        Schema::table('sponte_matriculas', function (Blueprint $table) {
            $table->dropIndex(['unidade_id', 'chave_nome_nasc']);
            $table->dropIndex(['unidade_id', 'chave_nome']);
            $table->dropColumn(['chave_nome_nasc', 'chave_nome', 'chave_tel1', 'chave_tel2', 'chave_email']);
        });
    }
};
