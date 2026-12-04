<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Resultado de cada sincronização da planilha Google por unidade, com as
        // linhas que não entraram e o motivo, para a equipe comercial corrigir.
        Schema::create('planilha_sincronizacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unidade_id')->constrained('unidades')->cascadeOnDelete();
            $table->dateTime('executada_em');
            $table->string('situacao', 16);
            $table->string('erro', 500)->nullable();
            $table->unsignedInteger('criadas')->default(0);
            $table->unsignedInteger('completadas')->default(0);
            $table->json('linhas_irregulares');
            $table->timestamps();
            $table->index(['unidade_id', 'executada_em']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planilha_sincronizacoes');
    }
};
