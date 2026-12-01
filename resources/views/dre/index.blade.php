<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-slate-800 leading-tight">
            {{ __('Demonstrativo de Resultados (DRE)') }}
        </h2>
    </x-slot>

    @php
        $fmt = fn($v) => number_format((float) $v, 2, ',', '.');
        $pct = fn($v) => number_format((float) $v, 1, ',', '.') . '%';
        $nomesMeses = ['', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
        $mesesCurtos = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
        $card = 'bg-white rounded-2xl ring-1 ring-slate-200 shadow-sm';
    @endphp

    <style>
        .tabela-anual { font-variant-numeric: tabular-nums; }
        .tabela-anual th, .tabela-anual td { padding: 7px 8px; font-size: 11.5px; text-align: right; white-space: nowrap; }
        .tabela-anual td:first-child, .tabela-anual th:first-child { text-align: left; position: sticky; left: 0; z-index: 1; }
        summary::-webkit-details-marker { display: none; }
    </style>

    <div class="py-10 bg-slate-50 min-h-screen">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6 tabular-nums">

            <!-- CABEÇALHO E FILTROS -->
            <div class="{{ $card }} p-6 flex flex-wrap justify-between items-center gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">
                        {{ $isAnual ? 'Visão anual' : 'Visão mensal' }} &middot; regime de caixa
                    </p>
                    <h3 class="text-2xl font-bold text-slate-900 mt-1">
                        {{ $isAnual ? "Resultado de {$ano}" : $nomesMeses[$mes] . ' de ' . $ano }}
                    </h3>
                    <p class="text-sm text-slate-500 mt-1">DRE em cascata pelos extratos: da receita das vendas até quanto o caixa cresceu no mês.</p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <form method="GET" action="{{ route('dre.index') }}" class="flex flex-wrap items-center gap-2">
                        <select name="mes" class="rounded-lg border-slate-300 text-sm py-2 focus:border-slate-500 focus:ring-slate-500">
                            <option value="todos" {{ $mesInput === 'todos' ? 'selected' : '' }}>Ano todo (comparativo)</option>
                            @for ($i = 1; $i <= 12; $i++)
                                <option value="{{ $i }}" {{ $mesInput == $i ? 'selected' : '' }}>{{ $nomesMeses[$i] }}</option>
                            @endfor
                        </select>
                        <select name="ano" class="rounded-lg border-slate-300 text-sm py-2 focus:border-slate-500 focus:ring-slate-500">
                            @for ($i = date('Y') - 1; $i <= date('Y') + 2; $i++)
                                <option value="{{ $i }}" {{ $ano == $i ? 'selected' : '' }}>{{ $i }}</option>
                            @endfor
                        </select>
                        <button type="submit" class="bg-slate-900 hover:bg-slate-700 text-white font-semibold py-2 px-5 rounded-lg transition text-sm">Filtrar</button>
                    </form>
                    <a href="{{ route('dre.imprimir', ['mes' => $mesInput, 'ano' => $ano]) }}" target="_blank"
                       class="inline-flex items-center gap-2 bg-white ring-1 ring-slate-300 hover:bg-slate-100 text-slate-700 font-semibold py-2 px-4 rounded-lg transition text-sm">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6z"/></svg>
                        Imprimir / PDF
                    </a>
                </div>
            </div>

            @if($isAnual)
                <!-- ============================================== -->
                <!-- LAYOUT ANUAL -->
                <!-- ============================================== -->
                @php
                    $m12 = $mesesData[12];
                    $pctF = fn ($v) => $v === null ? '–' : number_format($v, 1, ',', '.') . '%';
                    // [rótulo, chave do mês, total (null = "–"), classe do texto, linha de resultado?]
                    $cascata = [];
                    foreach ($linhas as $k => [$num, $rotulo, $sinal, $explica, $grupo]) {
                        $prefixo = $sinal === '=' ? '= ' : "({$sinal}) ";
                        $cascata[] = ["{$num}. {$prefixo}{$rotulo}", $k, $totais[$k], $grupo === null ? '' : 'text-slate-700', in_array($k, ['resultadoOperacional', 'geracaoCaixa'], true)];
                    }
                    $secoes = [
                        ['titulo' => 'DRE em cascata', 'sub' => 'da receita das vendas até a geração de caixa', 'tom' => 'emerald', 'linhas' => $cascata],
                        ['titulo' => 'Destinações (detalhe da linha 10)', 'sub' => 'decisões suas, não são prejuízo', 'tom' => 'amber', 'linhas' => [
                            ['Pró-labore', 'destProLabore', $totais['destProLabore'], 'text-slate-600 pl-6', false],
                            ['Distribuição de lucro', 'destLucro', $totais['destLucro'], 'text-slate-600 pl-6', false],
                            ['Reinvestimento no negócio', 'destReinvestimento', $totais['destReinvestimento'], 'text-slate-600 pl-6', false],
                            ['Reserva / investimento (líq. de resgates)', 'destInvestimento', $totais['destInvestimento'], 'text-slate-600 pl-6', false],
                        ]],
                        ['titulo' => 'Maquininha', 'sub' => 'informativo: o depósito já entrou na receita', 'tom' => 'violet', 'linhas' => [
                            ['Vendas no mês (bruto)', 'vendasBrutas', $totais['vendasBrutas'], 'text-slate-600', false],
                            ['Recebido no mês (bruto)', 'recebimentosBrutos', $totais['recebimentosBrutos'], 'text-slate-600', false],
                            ['Taxas retidas pela maquininha', 'taxasMaquininha', $totais['taxasMaquininha'], 'text-rose-600', false],
                            ['A receber no fim do mês (bruto)', 'aReceberBruto', $m12['aReceberBruto'], 'text-violet-700 font-semibold', false],
                            ['A receber estimado (líquido)', 'aReceberLiquido', $m12['aReceberLiquido'], 'text-violet-700 font-semibold', false],
                        ]],
                        ['titulo' => 'Saldo total em conta', 'sub' => 'Bradesco + Itaú, inclui transferências entre elas', 'tom' => 'slate', 'linhas' => [
                            ['Saldo inicial', 'saldoInicialTotal', null, 'text-slate-500', false],
                            ['Entradas (+)', 'entradasTotalContas', $totais['entradasTotalContas'], 'text-emerald-700', false],
                            ['Saídas (−)', 'saidasTotalContas', $totais['saidasTotalContas'], 'text-rose-600', false],
                            ['Saldo final do mês', 'saldoFinalTotal', $m12['saldoFinalTotal'], 'text-slate-900 font-bold', false],
                        ]],
                        ['titulo' => 'Conta Bradesco', 'sub' => 'fluxo de caixa', 'tom' => 'blue', 'linhas' => [
                            ['Saldo inicial', 'saldoInicialBradesco', null, 'text-slate-500', false],
                            ['Entradas (+)', 'entradasBradesco', $totais['entradasBradesco'], 'text-emerald-700', false],
                            ['Saídas (−)', 'saidasBradesco', $totais['saidasBradesco'], 'text-rose-600', false],
                            ['Saldo final do mês', 'saldoFinalBradesco', $m12['saldoFinalBradesco'], 'text-blue-900 font-bold', false],
                        ]],
                        ['titulo' => 'Conta Itaú', 'sub' => 'fluxo de caixa', 'tom' => 'orange', 'linhas' => [
                            ['Saldo inicial', 'saldoInicialItau', null, 'text-slate-500', false],
                            ['Entradas (+)', 'entradasItau', $totais['entradasItau'], 'text-emerald-700', false],
                            ['Saídas (−)', 'saidasItau', $totais['saidasItau'], 'text-rose-600', false],
                            ['Saldo final do mês', 'saldoFinalItau', $m12['saldoFinalItau'], 'text-orange-900 font-bold', false],
                        ]],
                    ];
                    $tons = [
                        'emerald' => 'bg-emerald-50 text-emerald-900 border-l-emerald-500',
                        'amber' => 'bg-amber-50 text-amber-900 border-l-amber-500',
                        'violet' => 'bg-violet-50 text-violet-900 border-l-violet-500',
                        'slate' => 'bg-slate-100 text-slate-900 border-l-slate-500',
                        'blue' => 'bg-blue-50 text-blue-900 border-l-blue-500',
                        'orange' => 'bg-orange-50 text-orange-900 border-l-orange-500',
                    ];
                @endphp

                <!-- INDICADORES DO ANO -->
                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                    @foreach([
                        ['Receita bruta no ano', $totais['receitaBruta'], 'border-t-emerald-500 text-emerald-700', 'Entradas das vendas (linha 1).'],
                        ['Margem de contribuição', $totais['margemContribuicao'], 'border-t-indigo-500 text-indigo-700', $pctF($totais['margemContribuicaoPct']) . ' da receita fica para pagar o fixo e dar lucro.'],
                        ['Resultado operacional', $totais['resultadoOperacional'], 'border-t-sky-500 text-sky-700', 'Lucro da operação · ' . $pctF($totais['margemOperacionalPct']) . ' da receita.'],
                        ['Geração de caixa', $totais['geracaoCaixa'], 'border-t-slate-700 text-slate-700', 'Depois de R$ ' . $fmt($totais['destinacoes']) . ' em destinações.'],
                    ] as [$rot, $v, $tom, $sub])
                        <div class="{{ $card }} p-5 border-t-4 {{ $tom }}">
                            <p class="text-xs font-semibold uppercase tracking-wide">{{ $rot }}</p>
                            <p class="text-2xl font-bold mt-2 {{ $v < 0 ? 'text-rose-600' : 'text-slate-900' }}">R$ {{ $fmt($v) }}</p>
                            <p class="text-xs text-slate-500 mt-2">{{ $sub }}</p>
                        </div>
                    @endforeach
                </div>

                @include('dre.partials.glossario', ['modo' => 'web'])

                <!-- COMPARATIVO MENSAL -->
                <div class="{{ $card }} overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-base font-bold text-slate-900">Comparativo mês a mês: {{ $ano }}</h3>
                        <span class="text-xs text-slate-500">Margem de contribuição no ano {{ $pctF($totais['margemContribuicaoPct']) }} &middot; role para o lado no celular</span>
                    </div>
                    <div class="w-full overflow-x-auto">
                        <table class="w-full tabela-anual">
                            <thead class="text-[10.5px] uppercase tracking-wide text-slate-500">
                                <tr class="bg-slate-50 border-b border-slate-200">
                                    <th class="bg-slate-50 min-w-[220px] font-semibold">Indicador</th>
                                    @foreach($mesesCurtos as $nome) <th class="font-semibold">{{ $nome }}</th> @endforeach
                                    <th class="bg-slate-100 font-bold text-slate-700">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($secoes as $secao)
                                    <tr>
                                        <td colspan="14" class="{{ $tons[$secao['tom']] }} border-l-4 !text-left !py-2 text-xs font-bold uppercase tracking-wide">
                                            {{ $secao['titulo'] }} <span class="ml-1 font-medium normal-case tracking-normal opacity-70">{{ $secao['sub'] }}</span>
                                        </td>
                                    </tr>
                                    @foreach($secao['linhas'] as [$rotulo, $chave, $total, $classe, $resultado])
                                        <tr class="border-b border-slate-100 {{ $resultado ? 'bg-slate-900 text-white' : 'bg-white hover:bg-slate-50 ' . $classe }}">
                                            <td class="{{ $resultado ? 'bg-slate-900 font-bold' : 'bg-white ' . $classe }}">{{ $rotulo }}</td>
                                            @for($m = 1; $m <= 12; $m++)
                                                @php $v = $mesesData[$m][$chave]; @endphp
                                                <td class="{{ $resultado ? ($v < 0 ? 'text-rose-300 font-semibold' : 'text-emerald-300 font-semibold') : ((float) $v == 0.0 ? 'text-slate-300' : '') }}">{{ $fmt($v) }}</td>
                                            @endfor
                                            <td class="{{ $resultado ? 'bg-black font-bold ' . ($total < 0 ? 'text-rose-300' : 'text-emerald-300') : 'bg-slate-50 font-bold text-slate-800' }}">
                                                {{ $total === null ? '–' : $fmt($total) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="px-6 py-3 text-xs text-slate-500 border-t border-slate-100 bg-slate-50/60">
                        Leitura em cascata: <strong class="text-slate-700">1 − 2 = 3</strong>, <strong class="text-slate-700">3 − 4 = 5</strong> (margem de contribuição), <strong class="text-slate-700">5 − 6 = 7</strong> (lucro da operação),
                        <strong class="text-slate-700">7 + 8 = 9</strong> e <strong class="text-slate-700">9 − 10 = 11</strong> (quanto o caixa cresceu). Transferências entre suas contas ficam fora.
                        "A receber" considera só as vendas deste ano ainda não depositadas.
                    </p>
                </div>

            @else
                <!-- ============================================== -->
                <!-- LAYOUT MENSAL -->
                <!-- ============================================== -->

                @php
                    $pctF = fn ($v) => $v === null ? '–' : number_format($v, 1, ',', '.') . '%';
                    $lucrou = $resultadoOperacional >= 0;
                @endphp

                <!-- LEITURA EM UMA FRASE -->
                <div class="rounded-2xl bg-slate-900 text-white p-6 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Resumo de {{ $nomesMeses[$mes] }}</p>
                    @if($receitaBruta == 0 && $destinacoes == 0 && $despesasFixas == 0)
                        <p class="text-lg font-semibold mt-2">Nenhum lançamento classificado neste mês ainda.</p>
                    @else
                        <p class="text-lg sm:text-xl font-semibold leading-snug mt-2">
                            A operação {{ $lucrou ? 'deu lucro de' : 'teve prejuízo de' }}
                            <span class="{{ $lucrou ? 'text-emerald-300' : 'text-rose-300' }}">R$ {{ $fmt(abs($resultadoOperacional)) }}</span>@if($margemOperacionalPct !== null) ({{ $pctF($margemOperacionalPct) }} das vendas)@endif.
                            @if($destinacoes > 0)
                                Você destinou <span class="text-amber-300">R$ {{ $fmt($destinacoes) }}</span> (pró-labore, lucro e reservas)
                            @endif
                            e o caixa {{ $geracaoCaixa >= 0 ? 'cresceu' : 'diminuiu' }}
                            <span class="{{ $geracaoCaixa >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">R$ {{ $fmt(abs($geracaoCaixa)) }}</span>.
                        </p>
                        @if(! $lucrou && $destinacoes > 0)
                            <p class="text-sm text-slate-400 mt-2">O prejuízo é da operação, antes das retiradas: confira as despesas fixas e os custos variáveis.</p>
                        @elseif($geracaoCaixa < 0 && $lucrou)
                            <p class="text-sm text-slate-400 mt-2">A operação deu lucro; o caixa só caiu porque as destinações foram maiores que esse lucro.</p>
                        @endif
                    @endif
                    <p class="text-sm text-slate-400 mt-3">Saldo em conta no fim do mês: <strong class="text-white">R$ {{ $fmt($saldoFinalTotal) }}</strong> (Bradesco R$ {{ $fmt($saldoFinalBradesco) }} + Itaú R$ {{ $fmt($saldoFinalItau) }})</p>
                </div>

                <!-- MÉTRICAS PRINCIPAIS -->
                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                    @foreach([
                        ['Receita bruta', $receitaBruta, 'border-t-emerald-500 text-emerald-700', 'Entradas das vendas no mês.'],
                        ['Margem de contribuição', $margemContribuicao, 'border-t-indigo-500 text-indigo-700', $pctF($margemContribuicaoPct) . ' da receita sobra para pagar o fixo.'],
                        ['Resultado operacional', $resultadoOperacional, 'border-t-sky-500 text-sky-700', 'Lucro da operação · ' . $pctF($margemOperacionalPct) . ' da receita.'],
                        ['Geração de caixa', $geracaoCaixa, 'border-t-slate-700 text-slate-700', 'Depois das destinações e do resultado financeiro.'],
                    ] as [$rot, $v, $tom, $sub])
                        <div class="{{ $card }} p-5 border-t-4 {{ $tom }}">
                            <p class="text-xs font-semibold uppercase tracking-wide">{{ $rot }}</p>
                            <p class="text-2xl font-bold mt-2 {{ $v < 0 ? 'text-rose-600' : 'text-slate-900' }}">R$ {{ $fmt($v) }}</p>
                            <p class="text-xs text-slate-500 mt-2">{{ $sub }}</p>
                        </div>
                    @endforeach
                </div>

                @if($projecao)
                    @include('dre.partials.saude-caixa', ['p' => $projecao])
                @elseif($ano < now()->year || ($ano === now()->year && $mes < now()->month))
                    <p class="text-xs text-slate-500 -mt-2">A projeção "Saúde do caixa" aparece no mês atual: <a href="{{ route('dre.index', ['mes' => now()->month, 'ano' => now()->year]) }}" class="font-semibold text-indigo-600 hover:underline">ver {{ $nomesMeses[now()->month] }}/{{ now()->year }}</a>.</p>
                @endif

                @include('dre.partials.glossario', ['modo' => 'web'])

                <!-- DRE EM CASCATA -->
                <div class="{{ $card }} overflow-hidden">
                    <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap justify-between items-baseline gap-2">
                        <h3 class="text-base font-bold text-slate-900">DRE em cascata: {{ $nomesMeses[$mes] }}/{{ $ano }}</h3>
                        <span class="text-xs text-slate-500">Clique numa linha para ver as categorias que a compõem</span>
                    </div>
                    <div class="px-6 pt-3 pb-1 text-[11px] font-bold uppercase tracking-wider text-emerald-700">
                        Como foi a operação <span class="font-medium normal-case tracking-normal text-slate-500">· o que o negócio gerou</span>
                    </div>
                    @include('dre.partials.cascata', ['d' => $dados, 'linhas' => $linhas, 'anterior' => $anterior, 'modo' => 'web'])

                    <!-- Conferência: extrato x módulo de Potes -->
                    <div class="px-6 py-5 border-t border-slate-100 bg-slate-50/60">
                        <p class="text-xs font-semibold text-slate-500 mb-3">Conferência com o módulo de Potes</p>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                            @foreach(['lucro' => ['Lucro', 'border-t-amber-400', 'Retiradas registradas'], 'reinvestimento' => ['Reinvestimento', 'border-t-sky-400', 'Retiradas registradas'], 'investimento' => ['Investimento', 'border-t-emerald-400', 'Aporte − retiradas']] as $p => [$nome, $borda, $rotReg])
                                @php $c = $conferenciaPotes[$p]; @endphp
                                <div class="rounded-xl bg-white ring-1 ring-slate-200 border-t-4 {{ $borda }} p-4 text-xs space-y-1.5">
                                    <div class="flex justify-between items-center mb-1">
                                        <span class="font-bold text-slate-800 text-sm">{{ $nome }}</span>
                                        @if($c['diverge'])
                                            <span class="bg-rose-100 text-rose-700 font-semibold rounded-full px-2 py-0.5">diverge</span>
                                        @else
                                            <span class="bg-emerald-100 text-emerald-700 font-semibold rounded-full px-2 py-0.5">ok</span>
                                        @endif
                                    </div>
                                    <div class="flex justify-between text-slate-500"><span>Planejado (divisão)</span><span>R$ {{ $fmt($c['planejado']) }}</span></div>
                                    <div class="flex justify-between text-slate-600"><span>{{ $rotReg }}</span><span>R$ {{ $fmt($c['registrado']) }}</span></div>
                                    <div class="flex justify-between font-semibold text-slate-800"><span>Identificado no extrato</span><span>R$ {{ $fmt($c['extrato']) }}</span></div>
                                    @if($p === 'reinvestimento' && $prioridadesConcluidas > 0)
                                        <div class="flex justify-between text-sky-700"><span>Prioridades concluídas</span><span>R$ {{ $fmt($prioridadesConcluidas) }}</span></div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @if(collect($conferenciaPotes)->contains('diverge', true))
                            <p class="text-xs text-rose-600 mt-3">Há diferença entre o que foi registrado nos Potes e o que foi classificado no extrato. Confira na Importação se as retiradas estão com a categoria de destinação certa.</p>
                        @endif
                        @if($transferenciasInternas > 0)
                            <p class="text-xs text-slate-500 mt-3">R$ {{ $fmt($transferenciasInternas) }} em transferências entre contas (movimento neutro) ficaram fora do DRE: não são receita nem despesa.</p>
                        @endif
                    </div>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-5 gap-6">
                    <!-- MAQUININHA -->
                    <div class="{{ $card }} p-6 lg:col-span-5">
                        <h3 class="text-base font-bold text-slate-900">Maquininha: vendido x recebido</h3>
                        <p class="text-xs text-slate-500 mt-1">Informativo: o depósito da maquininha já entrou na receita (linha 1), já sem a taxa.</p>
                        <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 mt-4">
                            @foreach([
                                ['Vendas no mês', 'bruto', $vendasBrutas, 'bg-slate-50 text-slate-800'],
                                ['Recebido no mês', 'bruto', $recebimentosBrutos, 'bg-slate-50 text-slate-800'],
                                ['Taxas retidas', 'custo do cartão', $taxasMaquininha, 'bg-rose-50 text-rose-700'],
                                ['Líquido recebido', 'caiu na conta', $recebimentosLiquidos, 'bg-emerald-50 text-emerald-800'],
                                ['A receber', 'líquido estimado', $aReceberLiquido, 'bg-violet-50 text-violet-800'],
                            ] as [$rot, $sub, $v, $tom])
                                <div class="rounded-xl p-3 {{ $tom }}">
                                    <p class="text-[11px] font-semibold opacity-80">{{ $rot }}</p>
                                    <p class="text-base font-bold mt-1 whitespace-nowrap">R$ {{ $fmt($v) }}</p>
                                    <p class="text-[10px] opacity-60">{{ $sub }}</p>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-5">
                            <div class="flex justify-between text-xs text-slate-500 mb-1.5">
                                <span>Recebido das vendas do ano: <strong class="text-slate-700">R$ {{ $fmt($recebidoAcum) }}</strong> de R$ {{ $fmt($vendasAcum) }}</span>
                                <span class="font-semibold text-slate-700">{{ $pct($pctRecebido) }}</span>
                            </div>
                            <div class="w-full h-2 rounded-full bg-violet-100 overflow-hidden">
                                <div class="bg-violet-500 h-2 rounded-full" style="width: {{ number_format($pctRecebido, 2, '.', '') }}%"></div>
                            </div>
                            <p class="text-[11px] text-slate-400 mt-2">A receber = vendas acumuladas no ano − o que já foi depositado, descontada a taxa média. Parcelas de vendas de anos anteriores não entram.</p>
                        </div>
                    </div>
                </div>

                <!-- CONTAS BANCÁRIAS -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    @foreach([
                        ['Conta Bradesco', 'border-t-blue-500', 'text-blue-900', $saldoInicialBradesco, $entradasBradesco, $saidasBradesco, $saldoFinalBradesco],
                        ['Conta Itaú', 'border-t-orange-500', 'text-orange-900', $saldoInicialItau, $entradasItau, $saidasItau, $saldoFinalItau],
                        ['Total das contas', 'border-t-slate-700', 'text-slate-900', $saldoInicialTotal, $entradasTotalContas, $saidasTotalContas, $saldoFinalTotal],
                    ] as [$nome, $borda, $cor, $ini, $ent, $sai, $fim])
                        <div class="{{ $card }} p-5 border-t-4 {{ $borda }}">
                            <h4 class="font-bold {{ $cor }} mb-3">{{ $nome }}</h4>
                            <dl class="space-y-1.5 text-sm">
                                <div class="flex justify-between"><dt class="text-slate-500">Saldo inicial</dt><dd class="font-medium text-slate-700">R$ {{ $fmt($ini) }}</dd></div>
                                <div class="flex justify-between"><dt class="text-emerald-700">Entradas (+)</dt><dd class="font-medium text-emerald-700">R$ {{ $fmt($ent) }}</dd></div>
                                <div class="flex justify-between"><dt class="text-rose-600">Saídas (−)</dt><dd class="font-medium text-rose-600">R$ {{ $fmt($sai) }}</dd></div>
                                <div class="flex justify-between pt-2 mt-1 border-t border-slate-100"><dt class="font-semibold {{ $cor }}">Saldo final</dt><dd class="font-bold {{ $cor }}">R$ {{ $fmt($fim) }}</dd></div>
                            </dl>
                        </div>
                    @endforeach
                </div>
            @endif

        </div>
    </div>
</x-app-layout>
