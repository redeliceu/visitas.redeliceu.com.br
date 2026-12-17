<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conferência da matrícula no Sponte (D-065): cada vez que uma lead passa a
 * Matriculado abre uma conferência, que o vendedor fecha dizendo se o aluno
 * está ou não no Sponte. O histórico fica guardado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matricula_conferencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            // pendente | no_sponte | fora_do_sponte
            $table->string('situacao', 20)->default('pendente');
            $table->string('motivo', 40)->nullable();
            $table->string('observacao', 500)->nullable();
            $table->timestamp('matriculado_em');
            $table->foreignId('conferido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('conferido_em')->nullable();
            $table->timestamps();

            $table->index(['situacao', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matricula_conferencias');
    }
};
