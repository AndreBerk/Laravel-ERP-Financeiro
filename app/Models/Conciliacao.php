<?php

namespace App\Models;

use App\Enums\GrupoDre;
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
    public const POTE_LUCRO = 'Distribuição de lucro';
    public const POTE_REINVESTIMENTO = 'Reinvestimento no negócio';
    public const POTE_INVESTIMENTO = 'Reserva / investimento';
    public const PRO_LABORE = 'Pró-labore';
    public const TRANSFERENCIA = 'Transferência entre contas';

    /**
     * Catálogo das categorias escolhíveis: categoria => [grupo do DRE, tipos em que aparece].
     * A categorização é 100% manual; a importação só grava um ponto de partida
     * (PIX / Recebidos / Impostos / Despesas Bancárias / Outras Despesas).
     */
    public const CATEGORIAS = [
        // Receita operacional
        'PIX' => [GrupoDre::ReceitaOperacional, ['entrada']],
        'Recebidos' => [GrupoDre::ReceitaOperacional, ['entrada']],
        'Outras Receitas' => [GrupoDre::ReceitaOperacional, ['entrada']],
        // Dedução da receita
        'Impostos' => [GrupoDre::Deducao, ['saida']],
        'Taxas de maquininha' => [GrupoDre::Deducao, ['saida']],
        'Estornos e devoluções' => [GrupoDre::Deducao, ['saida']],
        // Custo variável
        'Despesas variáveis' => [GrupoDre::CustoVariavel, ['saida']],
        'Compra de mercadoria' => [GrupoDre::CustoVariavel, ['saida']],
        // Despesa fixa
        'Despesas fixas' => [GrupoDre::DespesaFixa, ['saida']],
        'Aluguel' => [GrupoDre::DespesaFixa, ['saida']],
        'Despesas Bancárias' => [GrupoDre::DespesaFixa, ['saida']],
        'Outras Despesas' => [GrupoDre::DespesaFixa, ['saida']],
        // Resultado financeiro
        'Rendimentos de aplicação' => [GrupoDre::ResultadoFinanceiro, ['entrada']],
        'Juros e encargos' => [GrupoDre::ResultadoFinanceiro, ['saida']],
        // Destinação / retirada
        self::PRO_LABORE => [GrupoDre::Destinacao, ['saida']],
        self::POTE_LUCRO => [GrupoDre::Destinacao, ['saida']],
        self::POTE_REINVESTIMENTO => [GrupoDre::Destinacao, ['saida']],
        self::POTE_INVESTIMENTO => [GrupoDre::Destinacao, ['saida']],
        self::RESGATE => [GrupoDre::Destinacao, ['entrada']],
        // Movimento neutro
        self::TRANSFERENCIA => [GrupoDre::Neutro, ['entrada', 'saida']],
    ];

    /** Nomes usados antes da padronização (dados já gravados) => grupo. */
    public const LEGADO = [
        'Lucro distribuído aos sócios' => GrupoDre::Destinacao,
        'Distribuição de Lucros' => GrupoDre::Destinacao,
        'Reinvestimento' => GrupoDre::Destinacao,
        'Aporte Investimento' => GrupoDre::Destinacao,
        'Resgate Investimento' => GrupoDre::Destinacao,
        'Transferência entre Contas' => GrupoDre::Neutro,
        'Transferência Interna' => GrupoDre::Neutro,
        'Transferência Própria' => GrupoDre::Neutro,
        'Aplicação' => GrupoDre::Neutro,
        'Aplicação Financeira' => GrupoDre::Neutro,
        'Resgate' => GrupoDre::Neutro,
    ];

    /** Grupo do DRE de uma categoria. Sem categoria conhecida: entrada = receita, saída = despesa fixa. */
    public static function grupoDe(?string $categoria, string $tipo): GrupoDre
    {
        $c = trim((string) $categoria);
        foreach (self::CATEGORIAS as $nome => [$grupo]) {
            if (mb_strtolower($nome) === mb_strtolower($c)) {
                return $grupo;
            }
        }
        foreach (self::LEGADO as $nome => $grupo) {
            if (mb_strtolower($nome) === mb_strtolower($c)) {
                return $grupo;
            }
        }

        return $tipo === 'entrada' ? GrupoDre::ReceitaOperacional : GrupoDre::DespesaFixa;
    }

    public function getGrupoDreAttribute(): GrupoDre
    {
        return self::grupoDe($this->categoria, (string) $this->tipo);
    }

    /** Opções do select para um tipo, agrupadas na ordem do DRE: rótulo do grupo => [categorias]. */
    public static function opcoesAgrupadas(string $tipo): array
    {
        $grupos = [];
        foreach (GrupoDre::cases() as $g) {
            $cats = array_keys(array_filter(self::CATEGORIAS, fn ($def) => $def[0] === $g && in_array($tipo, $def[1], true)));
            if ($cats !== []) {
                $grupos[$g->rotulo()] = $cats;
            }
        }

        return $grupos;
    }

    public static function opcoesPlanas(string $tipo): array
    {
        return array_merge([], ...array_values(self::opcoesAgrupadas($tipo)));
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
