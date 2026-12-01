<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Valor real a receber da maquininha no mês, informado pelo usuário a partir do portal da adquirente. */
class RecebivelMes extends Model
{
    protected $table = 'recebiveis_mes';

    protected $fillable = ['mes', 'ano', 'valor'];

    protected $casts = ['valor' => 'decimal:2'];
}
