<?php

namespace App\Http\Controllers;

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
}
