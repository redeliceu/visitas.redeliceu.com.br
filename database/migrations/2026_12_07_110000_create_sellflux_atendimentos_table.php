<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Só o necessário para medir a primeira resposta (D-051): identificadores
        // e horários, nenhum texto, telefone ou nome de cliente.
        Schema::create('sellflux_atendimentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unidade_id')->constrained('unidades')->cascadeOnDelete();
            $table->unsignedBigInteger('attendance_id');
            $table->string('sellflux_user_id', 64)->nullable();
            $table->dateTime('aberto_em');
            $table->dateTime('perguntado_em')->nullable();
            $table->dateTime('respondido_em')->nullable();
            $table->boolean('concluido')->default(false);
            $table->dateTime('consultado_em');
            $table->timestamps();

            $table->unique(['unidade_id', 'attendance_id']);
            $table->index(['unidade_id', 'aberto_em']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sellflux_atendimentos');
    }
};
