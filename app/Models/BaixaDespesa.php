<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Baixa manual de uma despesa (pago em tal dia, tal valor). Tem prioridade sobre a baixa automática pelo extrato. */
class BaixaDespesa extends Model
{
    protected $table = 'baixas_despesas';

    protected $fillable = ['pote_despesa_id', 'data_pagamento', 'valor_pago', 'mes_referencia', 'ano_referencia'];

    protected $casts = ['data_pagamento' => 'date', 'valor_pago' => 'decimal:2'];

    public function despesa(): BelongsTo
    {
        return $this->belongsTo(PoteDespesa::class, 'pote_despesa_id');
    }
}
