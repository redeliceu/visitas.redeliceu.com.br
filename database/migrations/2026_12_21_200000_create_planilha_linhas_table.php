<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retrato das linhas da planilha de cada unidade na última sincronização
 * bem-sucedida: é a fonte da contagem de visitas pela "Data Visita" (D-069).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planilha_linhas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unidade_id')->constrained('unidades')->cascadeOnDelete();
            $table->unsignedInteger('linha');
            $table->date('data_contato')->nullable();
            $table->date('data_visita')->nullable();
            $table->foreignId('vendedor_id')->nullable()->constrained('vendedores')->nullOnDelete();
            // Telefone (só dígitos) ou e-mail em minúsculas: identifica a família.
            $table->string('contato', 191)->nullable();
            $table->string('aluno')->nullable();
            $table->string('status', 100)->nullable();
            // Primeira vez que a sincronização viu esta visita (prazo de 24 h).
            $table->timestamp('visita_vista_em')->nullable();
            $table->timestamps();

            $table->index(['unidade_id', 'data_visita']);
            $table->index(['unidade_id', 'data_contato']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planilha_linhas');
    }
};
