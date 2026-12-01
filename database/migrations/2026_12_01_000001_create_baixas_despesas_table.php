<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Baixa manual de uma despesa da aba Despesas, feita pelo painel do DRE.
 * Tabela auxiliar: potes_despesas não é alterada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('baixas_despesas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pote_despesa_id')->unique()->constrained('potes_despesas')->cascadeOnDelete(); // uma baixa por despesa
            $table->date('data_pagamento');
            $table->decimal('valor_pago', 15, 2);
            $table->unsignedTinyInteger('mes_referencia');   // mês/ano da despesa (lote do DRE)
            $table->unsignedSmallInteger('ano_referencia');
            $table->timestamps();

            $table->index(['mes_referencia', 'ano_referencia']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('baixas_despesas');
    }
};
