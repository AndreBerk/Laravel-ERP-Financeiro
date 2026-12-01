<?php

namespace App\Services;

use App\Enums\GrupoDre;
use App\Models\BaixaDespesa;
use App\Models\Conciliacao;
use App\Models\PoteDespesa;
use App\Models\PoteFaturamento;
use App\Models\PoteSaque;
use App\Models\PrioridadeInvestimento;
use App\Models\RecebivelMes;
use App\Models\SaldoInicial;
use Carbon\Carbon;

/**
 * DRE em cascata (regime de caixa), a partir das categorias escolhidas à mão nos extratos.
 * Cada lançamento entra na linha do grupo da sua categoria (Conciliacao::grupoDe):
 *
 *   1  Receita operacional bruta            entradas do grupo Receita operacional
 *   2  (−) Deduções da receita              saídas do grupo Dedução
 *   3  (=) Receita operacional líquida      1 − 2
 *   4  (−) Custos variáveis                 saídas do grupo Custo variável
 *   5  (=) Margem de contribuição           3 − 4   (e % sobre a receita bruta)
 *   6  (−) Despesas fixas                   saídas do grupo Despesa fixa
 *   7  (=) Resultado operacional            5 − 6
 *   8  (±) Resultado financeiro             entradas − saídas do grupo Resultado financeiro
 *   9  (=) Resultado antes da destinação    7 + 8
 *  10  (−) Destinações                      saídas − entradas do grupo Destinação (resgate devolve)
 *  11  (=) Geração líquida de caixa         9 − 10
 *
 * Movimento neutro (transferência entre contas próprias) não entra em nenhuma linha:
 * só nos saldos de cada banco, para continuarem batendo com o extrato.
 * Cada grupo é líquido: um estorno de despesa (entrada no grupo da despesa) abate a linha.
 */
class DreService
{
    public const POTES = ['lucro', 'reinvestimento', 'investimento'];

    /**
     * Regra dos potes sobre o caixa livre total (100%):
     * 60% retido no fluxo de caixa (capital de giro, não se destina), 25% lucro dos sócios, 15% reinvestimento.
     */
    public const PCT_RETENCAO_CAIXA = 60;
    public const PCT_SOCIOS = 25;
    public const PCT_REINVESTIMENTO = 15;

    /** As 11 linhas, na ordem: chave => [número, rótulo, sinal, explicação, grupo do DRE (null = linha de resultado)]. */
    public const LINHAS = [
        'receitaBruta' => ['1', 'Receita operacional bruta', '+', 'Tudo que entrou pelas vendas: PIX de clientes, recebidos da maquininha e outras receitas.', GrupoDre::ReceitaOperacional],
        'deducoes' => ['2', 'Deduções da receita', '−', 'Sai direto das vendas: impostos, taxas de maquininha cobradas à parte e estornos.', GrupoDre::Deducao],
        'receitaLiquida' => ['3', 'Receita operacional líquida', '=', 'O que as vendas deixaram de fato, depois das deduções (1 − 2).', null],
        'custosVariaveis' => ['4', 'Custos variáveis', '−', 'Gastos que sobem e descem junto com as vendas: mercadoria, comissões.', GrupoDre::CustoVariavel],
        'margemContribuicao' => ['5', 'Margem de contribuição', '=', 'Quanto sobra das vendas para pagar o custo fixo e dar lucro (3 − 4).', null],
        'despesasFixas' => ['6', 'Despesas fixas', '−', 'Custam o mesmo todo mês, vendendo ou não: aluguel, tarifas, sistemas.', GrupoDre::DespesaFixa],
        'resultadoOperacional' => ['7', 'Resultado operacional', '=', 'Lucro (ou prejuízo) da operação: o termômetro do negócio (5 − 6).', null],
        'resultadoFinanceiro' => ['8', 'Resultado financeiro', '±', 'Rendimentos de aplicações menos juros e encargos. Não vem da operação.', GrupoDre::ResultadoFinanceiro],
        'resultadoAntesDestinacao' => ['9', 'Resultado antes da destinação', '=', 'Tudo que o negócio gerou no mês, antes das suas decisões de retirada (7 + 8).', null],
        'destinacoes' => ['10', 'Destinações e retiradas', '−', 'Pró-labore, lucro distribuído, reinvestimento e reserva. Decisão sua: não é prejuízo.', GrupoDre::Destinacao],
        'geracaoCaixa' => ['11', 'Geração líquida de caixa', '=', 'Quanto o caixa cresceu (ou diminuiu) no mês depois de tudo (9 − 10).', null],
    ];

    /** Linha do DRE que soma cada grupo (Neutro não tem linha). */
    private const LINHA_DO_GRUPO = [
        'receita_operacional' => 'receitaBruta',
        'deducao' => 'deducoes',
        'custo_variavel' => 'custosVariaveis',
        'despesa_fixa' => 'despesasFixas',
        'resultado_financeiro' => 'resultadoFinanceiro',
        'destinacao' => 'destinacoes',
    ];

    /** Valores em R$ que somam no total do ano. */
    private const SOMAVEIS = [
        'receitaBruta', 'deducoes', 'receitaLiquida', 'custosVariaveis', 'margemContribuicao', 'despesasFixas',
        'resultadoOperacional', 'resultadoFinanceiro', 'resultadoAntesDestinacao', 'destinacoes', 'geracaoCaixa',
        'destProLabore', 'destLucro', 'destReinvestimento', 'destInvestimento', 'transferenciasInternas',
        'vendasBrutas', 'recebimentosBrutos', 'recebimentosLiquidos', 'taxasMaquininha',
        'entradasBradesco', 'saidasBradesco', 'entradasItau', 'saidasItau', 'entradasTotalContas', 'saidasTotalContas',
        'prioridadesConcluidas',
    ];

    /** Categoria => pote (para conferir com o módulo de Potes e detalhar as destinações). */
    private static function potesPorCategoria(): array
    {
        $mapa = [];
        foreach (LeitorArquivoService::CATEGORIAS_POTES as $pote => $categoria) {
            $mapa[mb_strtolower($categoria)] = $pote;
        }
        $mapa[mb_strtolower(LeitorArquivoService::CATEGORIA_RESGATE)] = 'investimento';
        foreach (LeitorArquivoService::LEGADO_POTES as $categoria => $pote) {
            $mapa[mb_strtolower($categoria)] = $pote;
        }
        $mapa[mb_strtolower(Conciliacao::PRO_LABORE)] = 'pro_labore';

        return $mapa;
    }

    private function mesVazio(): array
    {
        return [
            'fluxo' => array_fill_keys(array_values(self::LINHA_DO_GRUPO), 0.0), // por linha, com sinal (entrada +, saída −)
            'detalhes' => array_fill_keys(array_values(self::LINHA_DO_GRUPO), []),
            'potes' => ['pro_labore' => 0.0] + array_fill_keys(self::POTES, 0.0),
            'transferenciasInternas' => 0.0,
            'vendasBrutas' => 0.0, 'recebimentosBrutos' => 0.0, 'recebimentosLiquidos' => 0.0,
            'entradasBradesco' => 0.0, 'saidasBradesco' => 0.0, 'entradasItau' => 0.0, 'saidasItau' => 0.0,
            'registradoPotes' => array_fill_keys(self::POTES, 0.0),
            'planejadoPotes' => array_fill_keys(self::POTES, 0.0),
            'prioridadesConcluidas' => 0.0,
        ];
    }

    /**
     * DRE dos 12 meses do ano e o total.
     *
     * @return array{meses: array<int, array<string, mixed>>, totais: array<string, mixed>}
     */
    public function calcular(int $ano): array
    {
        $bruto = [];
        for ($m = 1; $m <= 12; $m++) {
            $bruto[$m] = $this->mesVazio();
        }
        $potesPorCategoria = self::potesPorCategoria();

        // Uma consulta agrupada para o ano; doAno: cada lote só com as linhas do próprio mês
        $linhas = Conciliacao::doAno($ano)
            ->whereIn('origem', ['banco', 'maquininha_vendas', 'maquininha_recebidos'])
            ->selectRaw('mes_referencia as mes, origem, tipo, conta_instituicao as conta, categoria, SUM(valor) as total, SUM(valor_bruto) as bruto')
            ->groupBy('mes_referencia', 'origem', 'tipo', 'conta_instituicao', 'categoria')
            ->get();

        foreach ($linhas as $l) {
            $m = (int) $l->mes;
            if ($m < 1 || $m > 12) {
                continue;
            }
            $total = (float) $l->total;

            if ($l->origem === 'maquininha_vendas') {
                $bruto[$m]['vendasBrutas'] += (float) $l->bruto;
                continue;
            }
            if ($l->origem === 'maquininha_recebidos') {
                $bruto[$m]['recebimentosBrutos'] += (float) $l->bruto;
                $bruto[$m]['recebimentosLiquidos'] += $total;
                continue;
            }

            // --- Extrato bancário ---
            $entrada = $l->tipo === 'entrada';
            $conta = mb_strtolower((string) $l->conta);
            if (in_array($conta, ['bradesco', 'itau'], true)) { // fluxo por banco: tudo, inclusive neutros
                $bruto[$m][($entrada ? 'entradas' : 'saidas') . ucfirst($conta === 'itau' ? 'Itau' : 'Bradesco')] += $total;
            }

            $categoria = trim((string) $l->categoria);
            $grupo = Conciliacao::grupoDe($categoria, (string) $l->tipo);
            if ($grupo === GrupoDre::Neutro) {
                $bruto[$m]['transferenciasInternas'] += $total;
                continue;
            }

            $linha = self::LINHA_DO_GRUPO[$grupo->value];
            $fluxo = $entrada ? $total : -$total;
            $nome = ($categoria === '' || $categoria === 'Movimentação Bancária') ? ($entrada ? 'Outras Receitas' : 'Outras Despesas') : $categoria;
            $bruto[$m]['fluxo'][$linha] += $fluxo;
            $bruto[$m]['detalhes'][$linha][$nome] = ($bruto[$m]['detalhes'][$linha][$nome] ?? 0.0) + $fluxo;

            if ($grupo === GrupoDre::Destinacao) {
                $pote = $potesPorCategoria[mb_strtolower($categoria)] ?? 'lucro';
                $bruto[$m]['potes'][$pote] -= $fluxo; // saída aumenta a destinação; resgate (entrada) abate
            }
        }

        $this->carregarModuloPotes($bruto, $ano);
        $manuais = $this->saldosManuais($ano);

        // --- Cascata e indicadores, mês a mês ---
        $meses = [];
        // Abertura de janeiro: saldo das Configurações de um mês anterior, levado adiante pelos extratos
        $saldoAnterior = ['bradesco' => $this->saldoAbertura('bradesco', $ano), 'itau' => $this->saldoAbertura('itau', $ano)];
        $acum = ['vendas' => 0.0, 'recebido' => 0.0, 'taxas' => 0.0];

        for ($m = 1; $m <= 12; $m++) {
            $d = $bruto[$m];
            $f = $d['fluxo'];

            $receitaBruta = $f['receitaBruta'];
            $deducoes = -$f['deducoes'];
            $receitaLiquida = $receitaBruta - $deducoes;
            $custosVariaveis = -$f['custosVariaveis'];
            $margemContribuicao = $receitaLiquida - $custosVariaveis;
            $despesasFixas = -$f['despesasFixas'];
            $resultadoOperacional = $margemContribuicao - $despesasFixas;
            $resultadoFinanceiro = $f['resultadoFinanceiro'];
            $resultadoAntesDestinacao = $resultadoOperacional + $resultadoFinanceiro;
            $destinacoes = -$f['destinacoes'];
            $geracaoCaixa = $resultadoAntesDestinacao - $destinacoes;

            // Detalhe de cada linha no sentido em que ela é lida (deduções, custos, fixas e destinações positivas)
            $detalhes = [];
            foreach ($d['detalhes'] as $linha => $cats) {
                $sinal = in_array($linha, ['receitaBruta', 'resultadoFinanceiro'], true) ? 1 : -1;
                $itens = array_map(fn ($v) => $v * $sinal, $cats);
                arsort($itens);
                $detalhes[$linha] = $itens;
            }

            // --- Maquininha (informativo: não entra na cascata; o depósito já entrou como receita) ---
            $taxasMaquininha = ($d['recebimentosBrutos'] > 0 && $d['recebimentosLiquidos'] > 0) ? $d['recebimentosBrutos'] - $d['recebimentosLiquidos'] : 0.0;
            $acum['vendas'] += $d['vendasBrutas'];
            $acum['recebido'] += $d['recebimentosBrutos'];
            $acum['taxas'] += $taxasMaquininha;
            $aReceberBruto = max(0.0, $acum['vendas'] - $acum['recebido']);
            $taxaMedia = $acum['recebido'] > 0 ? $acum['taxas'] / $acum['recebido'] : 0.0;

            // --- Saldos por banco (manual quando informado; senão o final do mês anterior) ---
            $saldos = [];
            foreach (['bradesco' => 'Bradesco', 'itau' => 'Itau'] as $conta => $sufixo) {
                $inicial = $manuais["{$conta}-{$m}"] ?? $saldoAnterior[$conta];
                $final = $inicial + $d["entradas{$sufixo}"] - $d["saidas{$sufixo}"];
                $saldoAnterior[$conta] = $final;
                $saldos["saldoInicial{$sufixo}"] = $inicial;
                $saldos["saldoFinal{$sufixo}"] = $final;
            }

            $conferenciaPotes = [];
            foreach (self::POTES as $p) {
                $registrado = $d['registradoPotes'][$p];
                $extrato = $d['potes'][$p];
                $conferenciaPotes[$p] = [
                    'planejado' => $d['planejadoPotes'][$p],
                    'registrado' => $registrado,
                    'extrato' => $extrato,
                    'diverge' => abs($registrado - $extrato) > max(1.0, abs($registrado) * 0.01),
                ];
            }

            $meses[$m] = [
                'receitaBruta' => $receitaBruta, 'deducoes' => $deducoes, 'receitaLiquida' => $receitaLiquida,
                'custosVariaveis' => $custosVariaveis, 'margemContribuicao' => $margemContribuicao,
                'despesasFixas' => $despesasFixas, 'resultadoOperacional' => $resultadoOperacional,
                'resultadoFinanceiro' => $resultadoFinanceiro, 'resultadoAntesDestinacao' => $resultadoAntesDestinacao,
                'destinacoes' => $destinacoes, 'geracaoCaixa' => $geracaoCaixa,
                'destProLabore' => $d['potes']['pro_labore'], 'destLucro' => $d['potes']['lucro'],
                'destReinvestimento' => $d['potes']['reinvestimento'], 'destInvestimento' => $d['potes']['investimento'],
                'detalhes' => $detalhes,
                'transferenciasInternas' => $d['transferenciasInternas'],
                'conferenciaPotes' => $conferenciaPotes, 'prioridadesConcluidas' => $d['prioridadesConcluidas'],
                'vendasBrutas' => $d['vendasBrutas'], 'recebimentosBrutos' => $d['recebimentosBrutos'],
                'recebimentosLiquidos' => $d['recebimentosLiquidos'], 'taxasMaquininha' => $taxasMaquininha,
                'aReceberBruto' => $aReceberBruto, 'aReceberLiquido' => $aReceberBruto * (1 - $taxaMedia),
                'vendasAcum' => $acum['vendas'], 'recebidoAcum' => $acum['recebido'],
                'pctRecebido' => $acum['vendas'] > 0 ? min(100, $acum['recebido'] / $acum['vendas'] * 100) : 0.0,
                'entradasBradesco' => $d['entradasBradesco'], 'saidasBradesco' => $d['saidasBradesco'],
                'entradasItau' => $d['entradasItau'], 'saidasItau' => $d['saidasItau'],
                'entradasTotalContas' => $d['entradasBradesco'] + $d['entradasItau'],
                'saidasTotalContas' => $d['saidasBradesco'] + $d['saidasItau'],
            ] + $saldos + [
                'saldoInicialTotal' => $saldos['saldoInicialBradesco'] + $saldos['saldoInicialItau'],
                'saldoFinalTotal' => $saldos['saldoFinalBradesco'] + $saldos['saldoFinalItau'],
            ];
            $meses[$m] += self::percentuais($meses[$m]);
        }

        return ['meses' => $meses, 'totais' => $this->totalizar($meses)];
    }

    /** Percentuais sobre a receita bruta (null quando não houve receita). */
    public static function percentuais(array $d): array
    {
        $base = $d['receitaBruta'];
        $pct = fn ($v) => $base > 0 ? $v / $base * 100 : null;

        return [
            'margemContribuicaoPct' => $pct($d['margemContribuicao']),
            'margemOperacionalPct' => $pct($d['resultadoOperacional']),
            'geracaoCaixaPct' => $pct($d['geracaoCaixa']),
        ];
    }

    private function totalizar(array $meses): array
    {
        $totais = array_fill_keys(self::SOMAVEIS, 0.0);
        $detalhes = array_fill_keys(array_values(self::LINHA_DO_GRUPO), []);
        foreach ($meses as $d) {
            foreach (self::SOMAVEIS as $k) {
                $totais[$k] += $d[$k];
            }
            foreach ($d['detalhes'] as $linha => $itens) {
                foreach ($itens as $cat => $v) {
                    $detalhes[$linha][$cat] = ($detalhes[$linha][$cat] ?? 0.0) + $v;
                }
            }
        }
        foreach ($detalhes as &$itens) {
            arsort($itens);
        }
        $dez = $meses[12];

        return $totais + self::percentuais($totais) + [
            'detalhes' => $detalhes,
            'aReceberBruto' => $dez['aReceberBruto'], 'aReceberLiquido' => $dez['aReceberLiquido'],
            'saldoInicialTotal' => $meses[1]['saldoInicialTotal'], 'saldoFinalTotal' => $dez['saldoFinalTotal'],
        ];
    }

    /** Planejado e registrado no módulo de Potes, para a conferência com o extrato. */
    private function carregarModuloPotes(array &$bruto, int $ano): void
    {
        foreach (PoteFaturamento::where('ano', $ano)->get() as $f) {
            $m = (int) $f->mes;
            if ($m < 1 || $m > 12) {
                continue;
            }
            $bruto[$m]['planejadoPotes']['lucro'] += (float) $f->valor_lucro;
            $bruto[$m]['planejadoPotes']['reinvestimento'] += (float) $f->valor_reinvestimento;
            $bruto[$m]['planejadoPotes']['investimento'] += (float) $f->valor_investimento;
            $bruto[$m]['registradoPotes']['investimento'] += (float) $f->valor_investimento; // o aporte é a própria divisão
        }
        foreach (PoteSaque::whereYear('data_saque', $ano)->get(['tipo_pote', 'valor', 'data_saque']) as $s) {
            if (! in_array($s->tipo_pote, self::POTES, true)) {
                continue;
            }
            $m = (int) Carbon::parse($s->data_saque)->month;
            // Lucro/Reinvestimento: o saque é a saída real. Investimento: o saque devolve dinheiro do cofre.
            $bruto[$m]['registradoPotes'][$s->tipo_pote] += $s->tipo_pote === 'investimento' ? -(float) $s->valor : (float) $s->valor;
        }
        foreach (PrioridadeInvestimento::where('status', 'concluido')->whereYear('concluido_em', $ano)->get() as $p) {
            $bruto[(int) $p->concluido_em->month]['prioridadesConcluidas'] += (float) ($p->valor_gasto ?? $p->valor_previsto);
        }
    }

    /**
     * Caixa livre projetado de um mês (pensado para o mês atual):
     *
     *   Caixa livre = saldo atual + a receber até o fim do mês − despesas pendentes
     *
     * "Data de corte" = último dia que já está nos extratos importados. O saldo atual vale até ela,
     * então tudo que vence/cai depois dela ainda é futuro e entra na projeção; o que veio antes já está no saldo.
     *
     * Despesas pendentes: leitura (somente leitura) das despesas do mês na aba Despesas (potes_despesas).
     * Aquela tabela não tem campo "pago"; a baixa é deduzida do extrato: uma saída do banco no mesmo mês
     * com o mesmo valor quita a despesa. Cada saída quita no máximo UMA despesa (sem baixa duplicada).
     * Sem saída correspondente, a despesa segue pendente, inclusive a já vencida (conservador).
     * Baixa manual (baixas_despesas, feita no painel) tem prioridade: quita a despesa pelo valor pago e reserva
     * a saída do extrato de mesmo valor, se houver. Paga depois do último extrato e ainda sem saída lá,
     * o valor continua saindo do caixa livre (o saldo importado ainda não o reflete).
     *
     * A receber: o valor real informado pelo usuário (tabela recebiveis_mes, copiado do portal da maquininha).
     * Sem ele, cai no plano B: estimativa pelas vendas importadas (ver aReceberEstimado), sinalizada na tela.
     */
    public function projecaoCaixa(int $mes, int $ano, ?float $saldoAtual = null): array
    {
        [$inicio, $fim] = Conciliacao::limitesDoMes($mes, $ano);
        $inicioMes = Carbon::parse($inicio);
        $fimMes = Carbon::parse($fim)->startOfDay();

        $saldoAtual ??= $this->calcular($ano)['meses'][$mes]['saldoFinalTotal'];

        $ultimoExtrato = Conciliacao::where('origem', 'banco')->where('data_transacao', '<=', $fim)->max('data_transacao');
        $corte = $ultimoExtrato ? Carbon::parse($ultimoExtrato)->startOfDay() : null;
        $referencia = ($corte && $corte->gte($inicioMes)) ? $corte : $inicioMes->copy()->subDay(); // nada do mês ainda: tudo é futuro

        // --- Baixas: saídas do banco no mês que podem quitar despesa (transferências e retiradas não quitam) ---
        $saidas = Conciliacao::daCompetencia($mes, $ano)->where('origem', 'banco')->where('tipo', 'saida')
            ->get(['id', 'valor', 'data_transacao', 'categoria'])
            ->reject(fn ($c) => in_array(Conciliacao::grupoDe($c->categoria, 'saida'), [GrupoDre::Neutro, GrupoDre::Destinacao], true))
            ->map(fn ($c) => ['id' => $c->id, 'valor' => (float) $c->valor, 'data' => Carbon::parse($c->data_transacao)->startOfDay()])
            ->values()->all();
        $usadas = [];
        // a saída de mesmo valor, ainda não usada, mais próxima da data; marca como usada (cada saída quita uma só despesa)
        $consumirSaida = function (float $valor, Carbon $data) use ($saidas, &$usadas): ?Carbon {
            $achou = null;
            foreach ($saidas as $i => $s) {
                if (isset($usadas[$i]) || abs($s['valor'] - $valor) >= 0.005) {
                    continue;
                }
                if ($achou === null || abs($s['data']->diffInDays($data)) < abs($saidas[$achou]['data']->diffInDays($data))) {
                    $achou = $i;
                }
            }
            if ($achou === null) {
                return null;
            }
            $usadas[$achou] = true;

            return $saidas[$achou]['data'];
        };

        $pendentes = [];
        $quitadas = [];
        $pagasForaDoExtrato = 0.0;
        $despesas = PoteDespesa::where('mes', $mes)->where('ano', $ano)->orderBy('data_despesa')->orderBy('id')->get();
        $manuais = BaixaDespesa::whereIn('pote_despesa_id', $despesas->pluck('id'))->get()->keyBy('pote_despesa_id');

        // 1º) baixas manuais: têm prioridade. Se o pagamento já está no extrato, a saída dele fica reservada
        //     e não quita outra despesa (sem baixa duplicada).
        $noExtrato = [];
        foreach ($manuais as $id => $b) {
            $noExtrato[$id] = $consumirSaida((float) $b->valor_pago, Carbon::parse($b->data_pagamento)->startOfDay()) !== null;
        }

        // 2º) baixa automática (plano B) para as demais: saída do extrato com o mesmo valor
        foreach ($despesas as $desp) {
            $valor = (float) $desp->valor;
            $vencimento = Carbon::parse($desp->data_despesa)->startOfDay();
            $item = [
                'id' => $desp->id, 'descricao' => $desp->descricao, 'valor' => $valor,
                'vencimento' => $vencimento->toDateString(), 'recorrencia' => $desp->recorrencia,
            ];

            if ($b = $manuais->get($desp->id)) {
                $pagoEm = Carbon::parse($b->data_pagamento)->startOfDay();
                // pago depois do último extrato e sem saída correspondente: o dinheiro ainda está no saldo, então ainda sai do caixa livre
                $aguardandoExtrato = ! $noExtrato[$desp->id] && $pagoEm->gt($referencia);
                if ($aguardandoExtrato) {
                    $pagasForaDoExtrato += (float) $b->valor_pago;
                }
                $quitadas[] = $item + [
                    'pagoEm' => $pagoEm->toDateString(), 'valorPago' => (float) $b->valor_pago,
                    'baixa' => 'manual', 'baixaId' => $b->id, 'aguardandoExtrato' => $aguardandoExtrato,
                ];
            } elseif ($pagoEm = $consumirSaida($valor, $vencimento)) {
                $quitadas[] = $item + [
                    'pagoEm' => $pagoEm->toDateString(), 'valorPago' => $valor,
                    'baixa' => 'extrato', 'baixaId' => null, 'aguardandoExtrato' => false,
                ];
            } else {
                $pendentes[] = $item + ['vencida' => $vencimento->lte($referencia)];
            }
        }

        // --- A receber até o fim do mês: o valor real informado (portal da maquininha) manda; a estimativa é o plano B ---
        $aReceberEstimado = round($this->aReceberEstimado($inicioMes, $referencia, $fimMes, $fim), 2);
        $informado = RecebivelMes::where('mes', $mes)->where('ano', $ano)->first();
        $aReceber = $informado ? round((float) $informado->valor, 2) : $aReceberEstimado;
        $informadoEm = $informado?->updated_at?->toDateString();

        $totalPendente = array_sum(array_column($pendentes, 'valor'));
        $fixasPendentes = array_sum(array_column(array_filter($pendentes, fn ($p) => $p['recorrencia'] === 'fixa'), 'valor'));
        $pagasForaDoExtrato = round($pagasForaDoExtrato, 2);
        $caixaLivre = round($saldoAtual + $aReceber - $totalPendente - $pagasForaDoExtrato, 2);
        $lucroLivre = max(0.0, $caixaLivre);
        // Percentuais direto sobre o total; o retido fica com a sobra do arredondamento, então os três somam 100% ao centavo
        $socios = round($lucroLivre * self::PCT_SOCIOS / 100, 2);
        $reinvestimento = round($lucroLivre * self::PCT_REINVESTIMENTO / 100, 2);
        $retido = round($lucroLivre - $socios - $reinvestimento, 2);         // fica no fluxo de caixa: intocável
        $liberado = round($socios + $reinvestimento, 2);                     // só isto pode ir para os potes

        return [
            'mes' => $mes, 'ano' => $ano,
            'dataCorte' => $corte?->toDateString(),
            'saldoAtual' => round($saldoAtual, 2),
            'aReceber' => $aReceber,
            'aReceberFonte' => $informado ? 'informado' : 'estimado',
            'aReceberEstimado' => $aReceberEstimado,
            'aReceberInformadoEm' => $informadoEm,
            // informado antes do último extrato importado: parte do valor pode já ter caído e estar no saldo
            'aReceberDesatualizado' => $informado && $corte && $informadoEm && $corte->toDateString() > $informadoEm,
            'despesasPendentes' => round($totalPendente, 2),
            'fixasPendentes' => round($fixasPendentes, 2),
            'despesasQuitadas' => round(array_sum(array_column($quitadas, 'valorPago')), 2),
            'pagasForaDoExtrato' => $pagasForaDoExtrato,   // baixas manuais pagas depois do último extrato: ainda saem do saldo
            'pendentes' => $pendentes,
            'quitadas' => $quitadas,
            'caixaLivre' => $caixaLivre,
            'situacao' => $caixaLivre < 0 ? 'deficit' : 'superavit',
            'aporteNecessario' => $caixaLivre < 0 ? -$caixaLivre : 0.0,   // "dinheiro novo" a injetar
            'lucroLivre' => $lucroLivre,
            'retidoCaixa' => $retido,
            'liberadoDestinacao' => $liberado,
            'pctRetencao' => self::PCT_RETENCAO_CAIXA,
            'sugestaoSocios' => $socios,
            'sugestaoReinvestimento' => $reinvestimento,
            'pctSocios' => self::PCT_SOCIOS,
            'pctReinvestimento' => self::PCT_REINVESTIMENTO,
        ];
    }

    /**
     * Plano B do "a receber": parcelas das vendas importadas (até 13 meses atrás) previstas para cair
     * depois da referência e até o fim do mês. PIX D+0, débito D+1, crédito: uma parcela a cada 30 dias.
     * Sem o nº real de parcelas/antecipações da adquirente, tende a superestimar: por isso o valor informado manda.
     */
    private function aReceberEstimado(Carbon $inicioMes, Carbon $referencia, Carbon $fimMes, string $fim): float
    {
        $total = 0.0;
        $vendas = Conciliacao::where('origem', 'maquininha_vendas')
            ->whereBetween('data_transacao', [$inicioMes->copy()->subMonths(13)->toDateString(), $fim])
            ->get(['valor', 'data_transacao', 'descricao']);
        foreach ($vendas as $v) {
            $desc = mb_strtoupper((string) $v->descricao);
            $parcelas = preg_match('/\((\d+)X\)/', $desc, $mt) ? max(1, (int) $mt[1]) : 1;
            $venda = Carbon::parse($v->data_transacao)->startOfDay();
            for ($k = 1; $k <= $parcelas; $k++) {
                $cai = match (true) {
                    str_contains($desc, 'PIX') => $venda->copy(),
                    str_contains($desc, 'DEBITO') => $venda->copy()->addDay(),
                    default => $venda->copy()->addDays(30 * $k),
                };
                if ($cai->gt($referencia) && $cai->lte($fimMes)) {
                    $total += (float) $v->valor / $parcelas;
                }
            }
        }

        return $total;
    }

    /**
     * Saldos de abertura digitados nas Configurações para este ano: "conta-mes" => valor.
     * Cada um substitui o saldo calculado na abertura daquele mês (conta comparada sem diferenciar maiúsculas).
     */
    private function saldosManuais(int $ano): array
    {
        $manuais = [];
        $registros = SaldoInicial::where('ano_referencia', $ano)
            ->whereRaw('LOWER(conta_instituicao) IN (?, ?)', ['bradesco', 'itau'])
            ->orderByDesc('updated_at')->get();
        foreach ($registros as $s) {
            $manuais[mb_strtolower($s->conta_instituicao) . '-' . (int) $s->mes_referencia] ??= (float) $s->valor;
        }

        return $manuais;
    }

    /**
     * Saldo na abertura de janeiro do ano: o saldo mais recente das Configurações de um ano anterior
     * mais tudo que entrou e saiu daquela conta nos extratos desde então. Sem registro anterior: 0.
     */
    private function saldoAbertura(string $conta, int $ano): float
    {
        $ancora = SaldoInicial::whereRaw('LOWER(conta_instituicao) = ?', [$conta])
            ->where('ano_referencia', '<', $ano)
            ->orderByDesc('ano_referencia')->orderByDesc('mes_referencia')->first();
        if (! $ancora) {
            return 0.0;
        }

        $saldo = (float) $ancora->valor;
        for ($a = (int) $ancora->ano_referencia; $a < $ano; $a++) {
            $fluxo = Conciliacao::doAno($a)->where('origem', 'banco')
                ->whereRaw('LOWER(conta_instituicao) = ?', [$conta])
                ->when($a === (int) $ancora->ano_referencia, fn ($q) => $q->where('mes_referencia', '>=', (int) $ancora->mes_referencia))
                ->selectRaw("COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN valor ELSE -valor END), 0) as liquido")
                ->value('liquido');
            $saldo += (float) $fluxo;
        }

        return $saldo;
    }
}
