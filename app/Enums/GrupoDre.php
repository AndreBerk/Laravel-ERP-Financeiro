<?php

namespace App\Enums;

/**
 * Grupo matemático do DRE. Toda categoria de lançamento pertence a exatamente um grupo,
 * e é o grupo que diz como o valor entra no cálculo.
 * A ordem dos casos é a ordem da cascata (e dos grupos no select).
 */
enum GrupoDre: string
{
    case ReceitaOperacional = 'receita_operacional';
    case Deducao = 'deducao';
    case CustoVariavel = 'custo_variavel';
    case DespesaFixa = 'despesa_fixa';
    case ResultadoFinanceiro = 'resultado_financeiro';
    case Destinacao = 'destinacao';
    case Neutro = 'neutro';

    public function rotulo(): string
    {
        return match ($this) {
            self::ReceitaOperacional => 'Receita operacional',
            self::Deducao => 'Dedução da receita',
            self::CustoVariavel => 'Custo variável',
            self::DespesaFixa => 'Despesa fixa',
            self::ResultadoFinanceiro => 'Resultado financeiro',
            self::Destinacao => 'Destinação / retirada',
            self::Neutro => 'Movimento neutro',
        };
    }

    /** Uma frase, para mostrar ao lado do select. */
    public function descricao(): string
    {
        return match ($this) {
            self::ReceitaOperacional => 'Dinheiro que entra pelas vendas do negócio.',
            self::Deducao => 'Sai direto das vendas: impostos, taxas de cartão, estornos.',
            self::CustoVariavel => 'Sobe e desce junto com as vendas (mercadoria, comissão).',
            self::DespesaFixa => 'Custa o mesmo todo mês, vendendo ou não (aluguel, tarifas).',
            self::ResultadoFinanceiro => 'Rendimentos e juros: não vêm da operação.',
            self::Destinacao => 'Lucro que sai do caixa por decisão sua: não é prejuízo.',
            self::Neutro => 'Fora do DRE: dinheiro que só mudou de conta.',
        };
    }
}
