<?php

namespace App\Http\Controllers;

use App\Models\BaixaDespesa;
use App\Models\PoteDespesa;
use App\Models\RecebivelMes;
use App\Services\DreService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Só escolhe o período e entrega à view; a matemática do DRE fica no DreService. */
class DreController extends Controller
{
    public function __construct(private DreService $dre) {}

    private function calcularDados(Request $request): array
    {
        $mesInput = $request->input('mes', Carbon::now()->month);
        $ano = (int) $request->input('ano', Carbon::now()->year);
        $isAnual = $mesInput === 'todos';
        $linhas = DreService::LINHAS;

        ['meses' => $mesesData, 'totais' => $totais] = $this->dre->calcular($ano);

        if ($isAnual) {
            return compact('isAnual', 'ano', 'mesInput', 'mesesData', 'totais', 'linhas');
        }

        $mes = max(1, min(12, (int) $mesInput));
        $anterior = $mes > 1 ? $mesesData[$mes - 1] : null; // comparação com o mês anterior (dentro do ano)

        // Saúde do caixa: projeção só faz sentido para o mês corrente
        $hoje = Carbon::now();
        $projecao = ($mes === $hoje->month && $ano === $hoje->year)
            ? $this->dre->projecaoCaixa($mes, $ano, $mesesData[$mes]['saldoFinalTotal'])
            : null;

        return array_merge(compact('isAnual', 'ano', 'mes', 'mesInput', 'linhas', 'anterior', 'projecao'), $mesesData[$mes], ['dados' => $mesesData[$mes]]);
    }

    public function index(Request $request)
    {
        return view('dre.index', $this->calcularDados($request));
    }

    public function imprimir(Request $request)
    {
        return view('dre.print', $this->calcularDados($request));
    }

    /** Valor real a receber no mês (portal da maquininha). Aceita "26.327,88" ou "26327.88". */
    public function salvarRecebivel(Request $request)
    {
        $request->merge(['valor' => $this->numeroBr((string) $request->input('valor'))]);
        $dados = $request->validate([
            'mes' => 'required|integer|between:1,12',
            'ano' => 'required|integer|between:2000,2100',
            'valor' => 'required|numeric|min:0',
        ], ['valor.*' => 'Informe o valor a receber (ex.: 26.327,88).']);

        RecebivelMes::updateOrCreate(['mes' => $dados['mes'], 'ano' => $dados['ano']], ['valor' => $dados['valor']]);

        return redirect()->route('dre.index', ['mes' => $dados['mes'], 'ano' => $dados['ano']])
            ->with('success', 'Valor a receber atualizado. Caixa livre e divisão recalculados.');
    }

    /** Volta a usar a estimativa no mês. */
    public function excluirRecebivel(Request $request)
    {
        $mes = (int) $request->input('mes');
        $ano = (int) $request->input('ano');
        RecebivelMes::where('mes', $mes)->where('ano', $ano)->delete();

        return redirect()->route('dre.index', ['mes' => $mes, 'ano' => $ano])
            ->with('success', 'Valor informado removido. Voltando à estimativa.');
    }

    /** Baixa manual de uma despesa da aba Despesas (a despesa em si não é alterada). */
    public function salvarBaixaDespesa(Request $request)
    {
        $request->merge(['valor_pago' => $this->numeroBr((string) $request->input('valor_pago'))]);
        $dados = $request->validate([
            'pote_despesa_id' => 'required|integer|exists:potes_despesas,id',
            'data_pagamento' => 'required|date',
            'valor_pago' => 'required|numeric|gt:0',
        ], [
            'data_pagamento.*' => 'Informe a data do pagamento.',
            'valor_pago.*' => 'Informe o valor pago (ex.: 2.450,00).',
        ]);

        $despesa = PoteDespesa::findOrFail($dados['pote_despesa_id']);
        BaixaDespesa::updateOrCreate(['pote_despesa_id' => $despesa->id], [
            'data_pagamento' => $dados['data_pagamento'],
            'valor_pago' => $dados['valor_pago'],
            'mes_referencia' => $despesa->mes,
            'ano_referencia' => $despesa->ano,
        ]);

        return redirect()->route('dre.index', ['mes' => $despesa->mes, 'ano' => $despesa->ano])
            ->with(['success' => "Baixa registrada: {$despesa->descricao}.", 'abrirDespesas' => true]);
    }

    /** Desfaz a baixa manual: a despesa volta a ser conferida pelo extrato. */
    public function excluirBaixaDespesa(BaixaDespesa $baixa)
    {
        $mes = $baixa->mes_referencia;
        $ano = $baixa->ano_referencia;
        $baixa->delete();

        return redirect()->route('dre.index', ['mes' => $mes, 'ano' => $ano])
            ->with(['success' => 'Baixa manual desfeita.', 'abrirDespesas' => true]);
    }

    private function numeroBr(string $v): ?string
    {
        $v = trim(str_replace(['R$', ' '], '', $v));
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',')) {           // formato brasileiro: ponto = milhar, vírgula = decimal
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        return $v;
    }
}
