<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Conciliacao extends Model
{
    use HasFactory;

    // Esta linha força o Laravel a usar o nome correto da tabela em português!
    protected $table = 'conciliacoes';

    protected $fillable = [
        'origem', 'conta_instituicao', 'mes_referencia', 'ano_referencia',
        'data_transacao', 'descricao', 'tipo', 'valor', 'categoria', 'enviado_dre',
        'valor_bruto', 'taxa_cobrada_percentual', 'taxa_acordada_percentual', 'divergencia_taxa',
        'categoria_manual',
    ];

    protected $casts = ['categoria_manual' => 'boolean'];

    // Categorias oficiais (o DRE lê exatamente estes textos)
    public const RESGATE = 'Resgate / investimento';
    public const POTE_LUCRO = 'Lucro distribuído aos sócios';
    public const POTE_REINVESTIMENTO = 'Reinvestimento no negócio';
    public const POTE_INVESTIMENTO = 'Reserva / investimento';

    /** Opções do select por tipo, agrupadas (grupo => categorias). */
    public const OPCOES = [
        'entrada' => [
            'Receitas' => ['PIX', 'Recebidos', 'Outras Receitas'],
            'Potes' => [self::RESGATE],
        ],
        'saida' => [
            'Operacional' => ['Despesas fixas', 'Despesas variáveis'],
            'Potes' => [self::POTE_LUCRO, self::POTE_REINVESTIMENTO, self::POTE_INVESTIMENTO],
            'Padrão' => ['Outras Despesas'],
        ],
    ];

    public static function opcoesPlanas(string $tipo): array
    {
        return array_merge(...array_values(self::OPCOES[$tipo] ?? [[]]));
    }

    /**
     * Fronteiras exatas do mês: ['2026-11-01', '2026-11-30 23:59:59'].
     * O início fica só com a data de propósito: data_transacao é gravada como 'Y-m-d' e, em
     * comparação de texto (SQLite), '2026-11-01' < '2026-11-01 00:00:00' — o dia 1º ficaria de fora.
     */
    public static function limitesDoMes(int $mes, int $ano): array
    {
        $inicio = Carbon::create($ano, $mes, 1)->startOfMonth();

        return [$inicio->toDateString(), $inicio->copy()->endOfMonth()->format('Y-m-d 23:59:59')];
    }

    /** Uma competência: o lote do mês E só as linhas cuja data cai dentro desse mês. */
    public function scopeDaCompetencia(Builder $q, int $mes, int $ano): Builder
    {
        return $q->where('mes_referencia', $mes)
            ->where('ano_referencia', $ano)
            ->whereBetween('data_transacao', self::limitesDoMes($mes, $ano));
    }

    /**
     * Ano inteiro, agrupável por mes_referencia, sem as linhas "de fora" de cada lote:
     * o extrato de um mês costuma trazer os primeiros dias do mês seguinte
     * ("Últimos Lançamentos" do Bradesco), e esses dias pertencem ao extrato seguinte.
     */
    public function scopeDoAno(Builder $q, int $ano): Builder
    {
        $mesDaData = match ($q->getConnection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%m', data_transacao) AS INTEGER)",
            'pgsql' => 'EXTRACT(MONTH FROM data_transacao)',
            default => 'MONTH(data_transacao)',
        };

        return $q->where('ano_referencia', $ano)
            ->whereBetween('data_transacao', [Carbon::create($ano, 1, 1)->toDateString(), Carbon::create($ano, 12, 31)->format('Y-m-d 23:59:59')])
            ->whereRaw("{$mesDaData} = mes_referencia");
    }
}
