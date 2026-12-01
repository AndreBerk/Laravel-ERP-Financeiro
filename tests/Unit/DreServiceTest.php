<?php

namespace Tests\Unit;

use App\Models\BaixaDespesa;
use App\Models\Conciliacao;
use App\Models\PoteDespesa;
use App\Models\RecebivelMes;
use App\Models\SaldoInicial;
use App\Services\DreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Matemática do DRE em cascata com dados fictícios (SQLite em memória).
 *
 * Cenário de novembro/2026:
 *   Receita:        PIX 2.000 + Recebidos (maquininha) 9.700 + Outras Receitas 300  = 12.000
 *   Deduções:       Impostos 500 + Taxas de maquininha 100                         =    600
 *   Custo variável: Compra de mercadoria 3.000 + Despesas variáveis 400            =  3.400
 *   Despesa fixa:   Aluguel 2.000 + Despesas Bancárias 40 + Outras Despesas 160    =  2.200
 *   Financeiro:     Rendimentos 50 − Juros e encargos 20                           =     30
 *   Destinação:     Pró-labore 1.500 + Distribuição de lucro 1.000 + Reserva 800 − Resgate 300 = 3.000
 *   Neutro:         Transferência entre contas: sai 5.000 do Itaú, entra 5.000 no Bradesco
 */
class DreServiceTest extends TestCase
{
    use RefreshDatabase;

    private function lanca(string $tipo, float $valor, string $categoria, string $conta = 'bradesco', int $mes = 11, ?string $data = null): void
    {
        Conciliacao::create([
            'origem' => 'banco', 'conta_instituicao' => $conta, 'mes_referencia' => $mes, 'ano_referencia' => 2026,
            'data_transacao' => $data ?? sprintf('2026-%02d-10', $mes), 'descricao' => 'FICTICIO', 'tipo' => $tipo,
            'valor' => $valor, 'categoria' => $categoria, 'categoria_manual' => true,
        ]);
    }

    private function cenarioNovembro(): void
    {
        $this->lanca('entrada', 2000, 'PIX');
        $this->lanca('entrada', 9700, 'Recebidos');
        $this->lanca('entrada', 300, 'Outras Receitas', 'itau');
        $this->lanca('saida', 500, 'Impostos');
        $this->lanca('saida', 100, 'Taxas de maquininha');
        $this->lanca('saida', 3000, 'Compra de mercadoria');
        $this->lanca('saida', 400, 'Despesas variáveis', 'itau');
        $this->lanca('saida', 2000, 'Aluguel');
        $this->lanca('saida', 40, 'Despesas Bancárias');
        $this->lanca('saida', 160, 'Outras Despesas');
        $this->lanca('entrada', 50, 'Rendimentos de aplicação');
        $this->lanca('saida', 20, 'Juros e encargos');
        $this->lanca('saida', 1500, 'Pró-labore');
        $this->lanca('saida', 1000, 'Distribuição de lucro');
        $this->lanca('saida', 800, 'Reserva / investimento');
        $this->lanca('entrada', 300, 'Resgate / investimento');
        $this->lanca('saida', 5000, 'Transferência entre contas', 'itau');
        $this->lanca('entrada', 5000, 'Transferência entre contas', 'bradesco');
    }

    public function test_as_11_linhas_em_cascata(): void
    {
        $this->cenarioNovembro();
        $nov = app(DreService::class)->calcular(2026)['meses'][11];

        $this->assertEqualsWithDelta(12000, $nov['receitaBruta'], 0.001);             // 1
        $this->assertEqualsWithDelta(600, $nov['deducoes'], 0.001);                   // 2
        $this->assertEqualsWithDelta(11400, $nov['receitaLiquida'], 0.001);           // 3 = 1 − 2
        $this->assertEqualsWithDelta(3400, $nov['custosVariaveis'], 0.001);           // 4
        $this->assertEqualsWithDelta(8000, $nov['margemContribuicao'], 0.001);        // 5 = 3 − 4
        $this->assertEqualsWithDelta(2200, $nov['despesasFixas'], 0.001);             // 6
        $this->assertEqualsWithDelta(5800, $nov['resultadoOperacional'], 0.001);      // 7 = 5 − 6
        $this->assertEqualsWithDelta(30, $nov['resultadoFinanceiro'], 0.001);         // 8
        $this->assertEqualsWithDelta(5830, $nov['resultadoAntesDestinacao'], 0.001);  // 9 = 7 + 8
        $this->assertEqualsWithDelta(3000, $nov['destinacoes'], 0.001);               // 10
        $this->assertEqualsWithDelta(2830, $nov['geracaoCaixa'], 0.001);              // 11 = 9 − 10

        // Margem de contribuição e operacional em % da receita bruta
        $this->assertEqualsWithDelta(66.6667, $nov['margemContribuicaoPct'], 0.001);  // 8.000 / 12.000
        $this->assertEqualsWithDelta(48.3333, $nov['margemOperacionalPct'], 0.001);   // 5.800 / 12.000
    }

    public function test_geracao_de_caixa_bate_com_a_variacao_dos_bancos(): void
    {
        $this->cenarioNovembro();
        $nov = app(DreService::class)->calcular(2026)['meses'][11];

        // Tudo que entrou − tudo que saiu nos dois bancos = geração de caixa (o neutro se anula)
        $variacao = ($nov['entradasBradesco'] + $nov['entradasItau']) - ($nov['saidasBradesco'] + $nov['saidasItau']);
        $this->assertEqualsWithDelta($nov['geracaoCaixa'], $variacao, 0.001);
        $this->assertEqualsWithDelta($nov['geracaoCaixa'], $nov['saldoFinalTotal'] - $nov['saldoInicialTotal'], 0.001);
    }

    public function test_movimento_neutro_e_invisivel_no_dre(): void
    {
        $this->cenarioNovembro();
        $com = app(DreService::class)->calcular(2026)['meses'][11];

        Conciliacao::where('categoria', 'Transferência entre contas')->delete();
        $sem = app(DreService::class)->calcular(2026)['meses'][11];

        foreach (array_keys(DreService::LINHAS) as $linha) {
            $this->assertEqualsWithDelta($sem[$linha], $com[$linha], 0.001, "Linha {$linha} mudou por causa de transferência");
        }
        foreach ($com['detalhes'] as $itens) {
            $this->assertArrayNotHasKey('Transferência entre contas', $itens);
        }
        $this->assertEqualsWithDelta(10000, $com['transferenciasInternas'], 0.001);   // 5.000 saiu + 5.000 entrou
        // o fluxo de cada banco continua batendo com o extrato (inclui a transferência)
        $this->assertEqualsWithDelta(5400, $com['saidasItau'], 0.001);                 // 400 variáveis + 5.000 transferidos
        $this->assertEqualsWithDelta(17050, $com['entradasBradesco'], 0.001);          // 2.000 + 9.700 + 50 + 300 + 5.000
    }

    public function test_destinacoes_detalhadas_e_resgate_abate(): void
    {
        $this->cenarioNovembro();
        $nov = app(DreService::class)->calcular(2026)['meses'][11];

        $this->assertEqualsWithDelta(1500, $nov['destProLabore'], 0.001);
        $this->assertEqualsWithDelta(1000, $nov['destLucro'], 0.001);
        $this->assertEqualsWithDelta(0, $nov['destReinvestimento'], 0.001);
        $this->assertEqualsWithDelta(500, $nov['destInvestimento'], 0.001);          // reserva 800 − resgate 300
        $this->assertEqualsWithDelta($nov['destinacoes'], $nov['destProLabore'] + $nov['destLucro'] + $nov['destReinvestimento'] + $nov['destInvestimento'], 0.001);
        $this->assertEqualsWithDelta(1000, $nov['conferenciaPotes']['lucro']['extrato'], 0.001); // pró-labore não entra no pote Lucro
    }

    public function test_detalhes_por_linha_somam_a_linha(): void
    {
        $this->cenarioNovembro();
        $nov = app(DreService::class)->calcular(2026)['meses'][11];

        foreach (['receitaBruta', 'deducoes', 'custosVariaveis', 'despesasFixas', 'resultadoFinanceiro', 'destinacoes'] as $linha) {
            $this->assertEqualsWithDelta($nov[$linha], array_sum($nov['detalhes'][$linha]), 0.001, $linha);
        }
        $this->assertSame(['Compra de mercadoria' => 3000.0, 'Despesas variáveis' => 400.0], $nov['detalhes']['custosVariaveis']);
        $this->assertSame(['Rendimentos de aplicação' => 50.0, 'Juros e encargos' => -20.0], $nov['detalhes']['resultadoFinanceiro']);
    }

    public function test_estorno_e_categoria_desconhecida(): void
    {
        $this->lanca('entrada', 1000, 'PIX');
        $this->lanca('saida', 300, 'Movimentação Bancária');   // sem categoria conhecida: saída = despesa fixa
        $this->lanca('entrada', 50, 'Aluguel');                 // devolução de aluguel abate a despesa fixa
        $this->lanca('entrada', 20, 'Movimentação Bancária');   // entrada desconhecida = receita
        $nov = app(DreService::class)->calcular(2026)['meses'][11];

        $this->assertEqualsWithDelta(1020, $nov['receitaBruta'], 0.001);
        $this->assertEqualsWithDelta(250, $nov['despesasFixas'], 0.001);
        $this->assertEqualsWithDelta(770, $nov['resultadoOperacional'], 0.001);
        $this->assertArrayHasKey('Outras Despesas', $nov['detalhes']['despesasFixas']);
    }

    public function test_totais_do_ano_e_mes_sem_movimento(): void
    {
        $this->cenarioNovembro();
        $this->lanca('entrada', 1000, 'PIX', 'bradesco', 3);
        $this->lanca('saida', 400, 'Aluguel', 'bradesco', 3);
        $this->lanca('entrada', 999, 'PIX', 'bradesco', 11, '2026-12-01'); // fora do mês do lote: ignorado

        $r = app(DreService::class)->calcular(2026);

        $this->assertEqualsWithDelta(13000, $r['totais']['receitaBruta'], 0.001);
        $this->assertEqualsWithDelta(5800 + 600, $r['totais']['resultadoOperacional'], 0.001);
        $this->assertEqualsWithDelta(2830 + 600, $r['totais']['geracaoCaixa'], 0.001);
        $this->assertEqualsWithDelta(3000.0 + 0, $r['totais']['detalhes']['custosVariaveis']['Compra de mercadoria'], 0.001);
        $this->assertNull($r['meses'][1]['margemContribuicaoPct']);  // sem receita: sem %
        $this->assertSame(0.0, $r['meses'][1]['geracaoCaixa']);
        $this->assertEqualsWithDelta(12000, $r['meses'][11]['receitaBruta'], 0.001);
    }

    // ================= Projeção de caixa (dezembro/2026) =================

    private function despesa(string $descricao, float $valor, string $vencimento, string $recorrencia = 'fixa'): void
    {
        PoteDespesa::create(['mes' => 12, 'ano' => 2026, 'descricao' => $descricao, 'valor' => $valor,
            'data_despesa' => $vencimento, 'recorrencia' => $recorrencia]);
    }

    private function venda(float $liquido, string $data, string $modalidade, int $parcelas = 1): void
    {
        $d = \Carbon\Carbon::parse($data);
        Conciliacao::create([
            'origem' => 'maquininha_vendas', 'conta_instituicao' => 'itau', 'mes_referencia' => $d->month, 'ano_referencia' => $d->year,
            'data_transacao' => $data, 'descricao' => "Venda VISA - {$modalidade} ({$parcelas}x)", 'tipo' => 'entrada',
            'valor' => $liquido, 'valor_bruto' => $liquido, 'categoria' => 'Vendas Brutas (Comparativo)',
        ]);
    }

    /**
     * Saldo: +10.000 em nov; em dez sai aluguel 2.000 (05/12), tarifa 40 (08/12 = data de corte)
     * e uma transferência de 1.500 do Bradesco para o Itaú (neutra)  →  saldo atual 7.960.
     * Despesas de dez (aba Despesas): Aluguel 2.000 (paga no extrato), Condomínio 2.000 (mesmo valor, NÃO paga),
     * Internet 1.500 (a transferência de 1.500 não quita), Energia 300 (única, vencida em 03/12)  →  pendente 3.800.
     * A receber: 1ª parcela de crédito 3x de 900 vendido em 20/11 cai em 20/12 (300) + débito de 15/12 (200) = 500.
     * Débito de 07/12 cai 08/12, já está no saldo (corte).
     */
    private function cenarioDezembro(): void
    {
        $this->lanca('entrada', 10000, 'PIX', 'bradesco', 11);
        $this->lanca('saida', 2000, 'Aluguel', 'bradesco', 12, '2026-12-05');
        $this->lanca('saida', 40, 'Despesas Bancárias', 'bradesco', 12, '2026-12-08');
        $this->lanca('saida', 1500, 'Transferência entre contas', 'bradesco', 12, '2026-12-06');
        $this->lanca('entrada', 1500, 'Transferência entre contas', 'itau', 12, '2026-12-06');

        $this->despesa('Aluguel', 2000, '2026-12-05');
        $this->despesa('Condomínio', 2000, '2026-12-20');
        $this->despesa('Internet', 1500, '2026-12-10');
        $this->despesa('Energia', 300, '2026-12-03', 'unica');

        $this->venda(900, '2026-11-20', 'CREDITO_PARCELADO', 3);
        $this->venda(100, '2026-12-07', 'DEBITO');
        $this->venda(200, '2026-12-15', 'DEBITO');
        $this->venda(500, '2026-10-01', 'CREDITO_VISTA');   // caiu em 31/10: fora
    }

    public function test_projecao_superavit_e_sugestao_de_destinacao(): void
    {
        $this->cenarioDezembro();
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('2026-12-08', $p['dataCorte']);
        $this->assertEqualsWithDelta(7960, $p['saldoAtual'], 0.001);
        $this->assertEqualsWithDelta(500, $p['aReceber'], 0.001);
        $this->assertEqualsWithDelta(3800, $p['despesasPendentes'], 0.001);
        $this->assertEqualsWithDelta(3500, $p['fixasPendentes'], 0.001);          // Condomínio + Internet
        $this->assertEqualsWithDelta(4660, $p['caixaLivre'], 0.001);              // 7.960 + 500 − 3.800
        $this->assertSame('superavit', $p['situacao']);
        $this->assertEqualsWithDelta(0, $p['aporteNecessario'], 0.001);

        // Regra dos potes sobre o caixa livre total: 60% retido, 25% sócios, 15% reinvestimento
        $this->assertSame(100, DreService::PCT_RETENCAO_CAIXA + DreService::PCT_SOCIOS + DreService::PCT_REINVESTIMENTO);
        $this->assertEqualsWithDelta(2796, $p['retidoCaixa'], 0.001);            // 60% de 4.660
        $this->assertEqualsWithDelta(1864, $p['liberadoDestinacao'], 0.001);     // 40% de 4.660
        $this->assertEqualsWithDelta(1165, $p['sugestaoSocios'], 0.001);         // 25% de 4.660
        $this->assertEqualsWithDelta(699, $p['sugestaoReinvestimento'], 0.001);  // 15% de 4.660
        $this->assertEqualsWithDelta($p['caixaLivre'], $p['retidoCaixa'] + $p['sugestaoSocios'] + $p['sugestaoReinvestimento'], 0.001);
    }

    public function test_sem_valor_informado_usa_a_estimativa_e_sinaliza(): void
    {
        $this->cenarioDezembro();
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('estimado', $p['aReceberFonte']);
        $this->assertEqualsWithDelta(500, $p['aReceberEstimado'], 0.001);
        $this->assertEqualsWithDelta($p['aReceberEstimado'], $p['aReceber'], 0.001);
        $this->assertNull($p['aReceberInformadoEm']);
        $this->assertFalse($p['aReceberDesatualizado']);
    }

    public function test_valor_informado_substitui_a_estimativa_e_recalcula_a_cascata(): void
    {
        $this->cenarioDezembro();   // estimativa daria 500 (puxaria parcelas que a adquirente não confirma)
        RecebivelMes::create(['mes' => 12, 'ano' => 2026, 'valor' => 26327.88]);
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('informado', $p['aReceberFonte']);
        $this->assertEqualsWithDelta(26327.88, $p['aReceber'], 0.001);
        $this->assertEqualsWithDelta(500, $p['aReceberEstimado'], 0.001);           // segue disponível só para comparação
        $this->assertEqualsWithDelta(30487.88, $p['caixaLivre'], 0.001);            // 7.960 + 26.327,88 − 3.800
        $this->assertSame('superavit', $p['situacao']);

        // 60/25/15 sobre o novo caixa livre, fechando ao centavo
        $this->assertEqualsWithDelta(7621.97, $p['sugestaoSocios'], 0.001);         // 25% = 7.621,97
        $this->assertEqualsWithDelta(4573.18, $p['sugestaoReinvestimento'], 0.001); // 15% = 4.573,182
        $this->assertEqualsWithDelta(18292.73, $p['retidoCaixa'], 0.001);           // sobra: 60% ≈ 18.292,728
        $this->assertEqualsWithDelta(12195.15, $p['liberadoDestinacao'], 0.001);
        $this->assertSame((int) round($p['caixaLivre'] * 100),
            (int) round(($p['retidoCaixa'] + $p['sugestaoSocios'] + $p['sugestaoReinvestimento']) * 100));
    }

    public function test_valor_informado_menor_pode_virar_deficit(): void
    {
        $this->cenarioDezembro();
        RecebivelMes::create(['mes' => 12, 'ano' => 2026, 'valor' => 0]);   // nada a receber, informado de propósito
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('informado', $p['aReceberFonte']);
        $this->assertEqualsWithDelta(0, $p['aReceber'], 0.001);
        $this->assertEqualsWithDelta(4160, $p['caixaLivre'], 0.001);   // 7.960 − 3.800

        $this->lanca('saida', 5000, 'Aluguel', 'bradesco', 12, '2026-12-08');   // saída sem despesa: saldo cai para 2.960
        $p = app(DreService::class)->projecaoCaixa(12, 2026);
        $this->assertSame('deficit', $p['situacao']);
        $this->assertEqualsWithDelta(840, $p['aporteNecessario'], 0.001);   // 3.800 − 2.960
        $this->assertEqualsWithDelta(0, $p['retidoCaixa'] + $p['liberadoDestinacao'], 0.001);
    }

    public function test_valor_informado_vale_so_para_o_seu_mes(): void
    {
        $this->cenarioDezembro();
        RecebivelMes::create(['mes' => 11, 'ano' => 2026, 'valor' => 99999]);
        RecebivelMes::create(['mes' => 12, 'ano' => 2025, 'valor' => 88888]);

        $p = app(DreService::class)->projecaoCaixa(12, 2026);
        $this->assertSame('estimado', $p['aReceberFonte']);
        $this->assertEqualsWithDelta(500, $p['aReceber'], 0.001);
    }

    public function test_valor_informado_antes_do_ultimo_extrato_fica_marcado_como_desatualizado(): void
    {
        $this->cenarioDezembro();   // último extrato: 08/12
        $r = RecebivelMes::create(['mes' => 12, 'ano' => 2026, 'valor' => 1000]);
        $r->timestamps = false;
        $r->forceFill(['updated_at' => '2026-12-02 10:00:00'])->save();

        $this->assertTrue(app(DreService::class)->projecaoCaixa(12, 2026)['aReceberDesatualizado']);

        $r->forceFill(['updated_at' => '2026-12-08 18:00:00'])->save();
        $this->assertFalse(app(DreService::class)->projecaoCaixa(12, 2026)['aReceberDesatualizado']);
    }

    private function baixaManual(string $descricao, float $valorPago, string $data): void
    {
        $d = PoteDespesa::where('descricao', $descricao)->firstOrFail();
        BaixaDespesa::create(['pote_despesa_id' => $d->id, 'data_pagamento' => $data, 'valor_pago' => $valorPago,
            'mes_referencia' => $d->mes, 'ano_referencia' => $d->ano]);
    }

    private function quitada(array $p, string $descricao): ?array
    {
        return collect($p['quitadas'])->firstWhere('descricao', $descricao);
    }

    public function test_baixa_manual_com_juros_quita_e_reserva_a_saida_do_extrato(): void
    {
        $this->cenarioDezembro();
        $this->lanca('saida', 312.50, 'Energia', 'bradesco', 12, '2026-12-04');   // Energia 300 paga com juros
        $this->baixaManual('Energia', 312.50, '2026-12-04');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $energia = $this->quitada($p, 'Energia');
        $this->assertSame('manual', $energia['baixa']);
        $this->assertSame('2026-12-04', $energia['pagoEm']);
        $this->assertEqualsWithDelta(312.50, $energia['valorPago'], 0.001);
        $this->assertFalse($energia['aguardandoExtrato']);                         // a saída já está no saldo
        $this->assertEqualsWithDelta(3500, $p['despesasPendentes'], 0.001);        // Condomínio + Internet
        $this->assertEqualsWithDelta(0, $p['pagasForaDoExtrato'], 0.001);
        $this->assertEqualsWithDelta(4647.50, $p['caixaLivre'], 0.001);            // 7.647,50 + 500 − 3.500
        $this->assertEqualsWithDelta($p['caixaLivre'], $p['retidoCaixa'] + $p['sugestaoSocios'] + $p['sugestaoReinvestimento'], 0.001);
    }

    public function test_baixa_manual_anula_a_automatica_e_nao_duplica_quitacao(): void
    {
        $this->cenarioDezembro();   // só existe UMA saída de 2.000 (05/12); sem baixa manual ela quita o Aluguel
        $this->baixaManual('Condomínio', 2000, '2026-12-05');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        // a saída de 2.000 passa a ser do Condomínio (manual tem prioridade) e não quita mais o Aluguel
        $this->assertSame('manual', $this->quitada($p, 'Condomínio')['baixa']);
        $this->assertNull($this->quitada($p, 'Aluguel'));
        $this->assertContains('Aluguel', array_column($p['pendentes'], 'descricao'));
        $this->assertCount(1, $p['quitadas']);
        $this->assertEqualsWithDelta(3800, $p['despesasPendentes'], 0.001);        // Aluguel + Internet + Energia
        $this->assertEqualsWithDelta(4660, $p['caixaLivre'], 0.001);               // nenhuma despesa some duas vezes
    }

    public function test_baixa_manual_sobre_despesa_ja_quitada_pelo_extrato_vale_a_manual(): void
    {
        $this->cenarioDezembro();
        $this->baixaManual('Aluguel', 2000, '2026-12-05');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('manual', $this->quitada($p, 'Aluguel')['baixa']);
        $this->assertCount(1, $p['quitadas']);                                     // continua uma quitação só
        $this->assertEqualsWithDelta(3800, $p['despesasPendentes'], 0.001);
        $this->assertEqualsWithDelta(4660, $p['caixaLivre'], 0.001);
    }

    public function test_baixa_manual_paga_depois_do_ultimo_extrato_ainda_sai_do_caixa_livre(): void
    {
        $this->cenarioDezembro();   // último extrato: 08/12
        $this->baixaManual('Internet', 1550, '2026-12-10');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $internet = $this->quitada($p, 'Internet');
        $this->assertSame('manual', $internet['baixa']);
        $this->assertTrue($internet['aguardandoExtrato']);
        $this->assertNotContains('Internet', array_column($p['pendentes'], 'descricao'));
        $this->assertEqualsWithDelta(2300, $p['despesasPendentes'], 0.001);        // Condomínio + Energia
        $this->assertEqualsWithDelta(1550, $p['pagasForaDoExtrato'], 0.001);
        $this->assertEqualsWithDelta(4610, $p['caixaLivre'], 0.001);               // 7.960 + 500 − 2.300 − 1.550
    }

    public function test_trava_arredonda_sem_perder_centavos(): void
    {
        $this->lanca('entrada', 1000.03, 'PIX', 'bradesco', 12, '2026-12-01');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertEqualsWithDelta(250.01, $p['sugestaoSocios'], 0.001);          // 25% = 250,0075
        $this->assertEqualsWithDelta(150.00, $p['sugestaoReinvestimento'], 0.001);  // 15% = 150,0045
        $this->assertEqualsWithDelta(600.02, $p['retidoCaixa'], 0.001);             // o retido fica com o centavo que sobra
        $this->assertEqualsWithDelta(400.01, $p['liberadoDestinacao'], 0.001);
        // os três potes somam o caixa livre ao centavo
        $this->assertSame(100003, (int) round(($p['retidoCaixa'] + $p['sugestaoSocios'] + $p['sugestaoReinvestimento']) * 100));
    }

    public function test_baixa_nao_duplica_e_transferencia_nao_quita_despesa(): void
    {
        $this->cenarioDezembro();
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        // uma única saída de 2.000 quita só UMA das despesas de 2.000 (a de vencimento mais próximo)
        $this->assertSame(['Aluguel'], array_column($p['quitadas'], 'descricao'));
        $this->assertSame('2026-12-05', $p['quitadas'][0]['pagoEm']);
        $pendentes = array_column($p['pendentes'], null, 'descricao');
        $this->assertSame(['Energia', 'Internet', 'Condomínio'], array_keys($pendentes));
        $this->assertTrue($pendentes['Energia']['vencida']);                     // venceu antes do corte e sem baixa
        $this->assertFalse($pendentes['Condomínio']['vencida']);
        // a soma pendente + quitada é o total da aba Despesas: nada some, nada conta duas vezes
        $this->assertEqualsWithDelta(5800, $p['despesasPendentes'] + $p['despesasQuitadas'], 0.001);
        // a projeção só lê: a aba Despesas continua igual
        $this->assertSame(4, PoteDespesa::count());
    }

    public function test_projecao_deficit_vira_dinheiro_novo(): void
    {
        $this->cenarioDezembro();
        $this->despesa('Fornecedor parcelado (2/3)', 10000, '2026-12-25', 'parcelada');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertEqualsWithDelta(-5340, $p['caixaLivre'], 0.001);             // 7.960 + 500 − 13.800
        $this->assertSame('deficit', $p['situacao']);
        $this->assertEqualsWithDelta(5340, $p['aporteNecessario'], 0.001);
        $this->assertEqualsWithDelta(0, $p['lucroLivre'], 0.001);
        $this->assertEqualsWithDelta(0, $p['retidoCaixa'], 0.001);                // em déficit nada é retido nem liberado
        $this->assertEqualsWithDelta(0, $p['liberadoDestinacao'], 0.001);
        $this->assertEqualsWithDelta(0, $p['sugestaoSocios'], 0.001);
    }

    public function test_mes_sem_extrato_ainda_projeta_tudo_como_futuro(): void
    {
        $this->lanca('entrada', 1000, 'PIX', 'bradesco', 11);
        $this->despesa('Aluguel', 2000, '2026-12-01');
        $this->venda(300, '2026-12-02', 'DEBITO');
        $p = app(DreService::class)->projecaoCaixa(12, 2026);

        $this->assertSame('2026-11-10', $p['dataCorte']);
        $this->assertEqualsWithDelta(1000, $p['saldoAtual'], 0.001);             // saldo que veio de novembro
        $this->assertEqualsWithDelta(300, $p['aReceber'], 0.001);
        $this->assertEqualsWithDelta(-700, $p['caixaLivre'], 0.001);
        $this->assertFalse($p['pendentes'][0]['vencida']);
    }

    // ================= Saldo inicial das Configurações =================

    private function saldoInicial(string $conta, int $mes, int $ano, float $valor): void
    {
        SaldoInicial::create(['conta_instituicao' => $conta, 'mes_referencia' => $mes, 'ano_referencia' => $ano, 'valor' => $valor]);
    }

    public function test_saldo_inicial_da_configuracao_entra_no_saldo_atual(): void
    {
        $this->cenarioDezembro();                          // fluxos somam 7.960 a partir de zero
        $this->saldoInicial('bradesco', 11, 2026, 20000);  // abertura de novembro no Bradesco
        $this->saldoInicial('itau', 11, 2026, 3000);       // e no Itaú

        $r = app(DreService::class)->calcular(2026);
        $this->assertEqualsWithDelta(23000, $r['meses'][11]['saldoInicialTotal'], 0.001);
        $this->assertEqualsWithDelta(23000 + 7960, $r['meses'][12]['saldoFinalTotal'], 0.001);

        $p = app(DreService::class)->projecaoCaixa(12, 2026);
        $this->assertEqualsWithDelta(30960, $p['saldoAtual'], 0.001);
        $this->assertEqualsWithDelta(27660, $p['caixaLivre'], 0.001);            // 30.960 + 500 − 3.800
        $this->assertEqualsWithDelta(16596, $p['retidoCaixa'], 0.001);
        $this->assertEqualsWithDelta(11064, $p['liberadoDestinacao'], 0.001);
        $this->assertEqualsWithDelta(6915, $p['sugestaoSocios'], 0.001);           // 25% de 27.660
        $this->assertEqualsWithDelta(4149, $p['sugestaoReinvestimento'], 0.001);   // 15% de 27.660
    }

    public function test_saldo_do_ano_anterior_vira_abertura_de_janeiro(): void
    {
        $this->saldoInicial('Bradesco', 11, 2025, 5000);   // gravado com maiúscula (registro antigo)
        $this->lanca('entrada', 1000, 'PIX', 'bradesco', 11, '2025-11-10');
        Conciliacao::query()->update(['ano_referencia' => 2025]);
        $this->lanca('saida', 300, 'Aluguel', 'bradesco', 12, '2025-12-05');
        Conciliacao::where('data_transacao', 'like', '2025-12%')->update(['ano_referencia' => 2025]);
        $this->lanca('entrada', 2000, 'PIX', 'bradesco', 3);

        $r = app(DreService::class)->calcular(2026);
        $this->assertEqualsWithDelta(5700, $r['meses'][1]['saldoInicialBradesco'], 0.001);   // 5.000 + 1.000 − 300
        $this->assertEqualsWithDelta(7700, $r['meses'][12]['saldoFinalBradesco'], 0.001);
        $this->assertEqualsWithDelta(7700, app(DreService::class)->projecaoCaixa(12, 2026)['saldoAtual'], 0.001);
    }

    public function test_saldo_da_configuracao_no_meio_do_ano_substitui_o_calculado(): void
    {
        $this->lanca('entrada', 1000, 'PIX', 'bradesco', 3);
        $this->saldoInicial('bradesco', 6, 2026, 8000);    // conferido no banco em junho
        $this->lanca('saida', 500, 'Aluguel', 'bradesco', 6);

        $r = app(DreService::class)->calcular(2026);
        $this->assertEqualsWithDelta(1000, $r['meses'][5]['saldoFinalBradesco'], 0.001);
        $this->assertEqualsWithDelta(8000, $r['meses'][6]['saldoInicialBradesco'], 0.001);
        $this->assertEqualsWithDelta(7500, $r['meses'][12]['saldoFinalBradesco'], 0.001);
    }
}
