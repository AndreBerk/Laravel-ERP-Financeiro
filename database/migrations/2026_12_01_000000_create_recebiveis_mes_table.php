<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Valor real a receber da maquininha no mês, copiado do portal (ex.: Rede). Substitui a estimativa D+30. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recebiveis_mes', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('mes');
            $table->unsignedSmallInteger('ano');
            $table->decimal('valor', 15, 2);
            $table->timestamps();

            $table->unique(['mes', 'ano'], 'recebivel_mes_unico_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recebiveis_mes');
    }
};
