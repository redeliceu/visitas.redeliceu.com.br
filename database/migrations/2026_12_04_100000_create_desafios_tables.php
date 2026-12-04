<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desafios', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 120);
            $table->string('tipo', 32);
            $table->unsignedInteger('alvo')->nullable();
            $table->dateTime('inicio');
            $table->dateTime('fim');
            $table->unsignedTinyInteger('pontos');
            $table->string('premio', 160)->nullable();
            $table->json('unidade_ids');
            $table->dateTime('terminou_em')->nullable();
            $table->dateTime('congelado_em')->nullable();
            $table->dateTime('cancelado_em')->nullable();
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['congelado_em', 'cancelado_em']);
            $table->index(['inicio', 'fim']);
        });

        Schema::create('desafio_resultados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desafio_id')->constrained('desafios')->cascadeOnDelete();
            $table->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
            $table->foreignId('vendedor_id')->nullable()->constrained('vendedores')->nullOnDelete();
            $table->string('rotulo', 160);
            $table->unsignedSmallInteger('posicao');
            $table->unsignedInteger('valor');
            $table->unsignedTinyInteger('pontos')->default(0);
            $table->dateTime('alcancado_em')->nullable();
            $table->json('registros');
            $table->timestamps();
            $table->index(['desafio_id', 'posicao']);
        });

        Schema::create('desafio_comentarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desafio_id')->constrained('desafios')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('texto', 500);
            $table->timestamps();
            $table->index(['desafio_id', 'created_at']);
        });

        Schema::create('desafio_reacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desafio_id')->constrained('desafios')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tipo', 16);
            $table->timestamps();
            $table->unique(['desafio_id', 'user_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desafio_reacoes');
        Schema::dropIfExists('desafio_comentarios');
        Schema::dropIfExists('desafio_resultados');
        Schema::dropIfExists('desafios');
    }
};
