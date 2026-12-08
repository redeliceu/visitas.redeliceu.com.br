<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table) {
            // Banco da aplicação que sincroniza o Sponte desta unidade (D-053).
            $table->string('sponte_banco', 64)->nullable()->unique();
            $table->dateTime('sponte_sincronizada_em')->nullable();
            $table->string('sponte_erro')->nullable();
        });

        // Cópia dos contratos do ano letivo, sem dados pessoais.
        Schema::create('sponte_matriculas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unidade_id')->constrained('unidades')->cascadeOnDelete();
            $table->unsignedBigInteger('contrato_id');
            $table->unsignedBigInteger('aluno_id')->nullable();
            $table->date('data_matricula')->nullable();
            $table->date('data_inicio')->nullable();
            $table->smallInteger('tipo')->nullable();
            $table->string('situacao')->nullable();

            $table->unique(['unidade_id', 'contrato_id']);
            $table->index(['unidade_id', 'data_matricula']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponte_matriculas');

        Schema::table('unidades', function (Blueprint $table) {
            $table->dropUnique(['sponte_banco']);
            $table->dropColumn(['sponte_banco', 'sponte_sincronizada_em', 'sponte_erro']);
        });
    }
};
