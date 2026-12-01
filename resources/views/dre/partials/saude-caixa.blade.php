{{--
    Saúde do caixa e antecipação (mês atual). Recebe $p = DreService::projecaoCaixa().
    Caixa livre projetado = saldo atual + a receber até o fim do mês − despesas pendentes da aba Despesas.
    A receber: valor real informado (portal da maquininha) ou, sem ele, a estimativa com alerta.
--}}
@php
    $fmt = fn ($v) => number_format((float) $v, 2, ',', '.');
    $dia = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m') : '–';
    $deficit = $p['situacao'] === 'deficit';
    $vencidas = array_filter($p['pendentes'], fn ($x) => $x['vencida']);
    $informadoReceber = $p['aReceberFonte'] === 'informado';
@endphp

<section class="rounded-2xl ring-1 shadow-sm overflow-hidden {{ $deficit ? 'ring-rose-200 bg-rose-50' : 'ring-emerald-200 bg-emerald-50' }}" aria-labelledby="saude-caixa-titulo">
    <div class="px-6 pt-5 pb-4">
        <p class="text-[11px] font-bold uppercase tracking-wider {{ $deficit ? 'text-rose-700' : 'text-emerald-700' }}">Saúde do caixa e antecipação</p>
        <h3 id="saude-caixa-titulo" class="text-lg font-bold leading-snug mt-1 {{ $deficit ? 'text-rose-900' : 'text-emerald-900' }}">
            @if($deficit)
                ⚠️ Atenção: para cobrir as despesas pendentes deste mês (R$ {{ $fmt($p['despesasPendentes']) }}), será necessário injetar
                <span class="whitespace-nowrap">R$ {{ $fmt($p['aporteNecessario']) }}</span> de dinheiro novo na operação.
            @else
                ✅ O mês está seguro e gerou R$ {{ $fmt($p['caixaLivre']) }} de caixa livre.
            @endif
        </h3>
        @unless($deficit)
            <p class="text-sm text-emerald-900 mt-2 leading-relaxed">
                Pela regra de segurança, <strong>R$ {{ $fmt($p['retidoCaixa']) }} ({{ $p['pctRetencao'] }}%)</strong> devem ser retidos no Fluxo de Caixa da empresa.
                O valor liberado para destinação é de <strong>R$ {{ $fmt($p['liberadoDestinacao']) }} ({{ 100 - $p['pctRetencao'] }}%)</strong>.
            </p>

            <!-- Trava 60/40, à vista -->
            <div class="mt-4" aria-hidden="true">
                <div class="flex h-3 w-full overflow-hidden rounded-full ring-1 ring-emerald-200">
                    <div class="bg-slate-700" style="width: {{ $p['pctRetencao'] }}%"></div>
                    <div class="bg-emerald-500" style="width: {{ $p['pctSocios'] }}%"></div>
                    <div class="bg-sky-500" style="width: {{ $p['pctReinvestimento'] }}%"></div>
                </div>
                <div class="mt-1 flex flex-wrap justify-between gap-x-4 text-[11px] font-semibold">
                    <span class="text-slate-700">🔒 {{ $p['pctRetencao'] }}% retido no caixa (capital de giro): não mexer</span>
                    <span><span class="text-emerald-700">{{ $p['pctSocios'] }}% sócios</span> · <span class="text-sky-700">{{ $p['pctReinvestimento'] }}% reinvestimento</span></span>
                </div>
            </div>

            <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="rounded-xl bg-white px-4 py-3 ring-1 ring-emerald-200">
                    <p class="text-xs text-slate-500">Lucro dos sócios ({{ $p['pctSocios'] }}% do caixa livre)</p>
                    <p class="text-lg font-bold tabular-nums text-emerald-800">R$ {{ $fmt($p['sugestaoSocios']) }}</p>
                </div>
                <div class="rounded-xl bg-white px-4 py-3 ring-1 ring-sky-200">
                    <p class="text-xs text-slate-500">Reinvestimento no negócio ({{ $p['pctReinvestimento'] }}% do caixa livre)</p>
                    <p class="text-lg font-bold tabular-nums text-sky-800">R$ {{ $fmt($p['sugestaoReinvestimento']) }}</p>
                </div>
            </div>
            <p class="mt-2 text-[11px] text-emerald-800">Os {{ $p['pctSocios'] + $p['pctReinvestimento'] }}% liberados (R$ {{ $fmt($p['liberadoDestinacao']) }}) se dividem em {{ $p['pctSocios'] }}% para os sócios e {{ $p['pctReinvestimento'] }}% para reinvestimento. Retido + sócios + reinvestimento = R$ {{ $fmt($p['caixaLivre']) }} (100%).</p>
        @endunless
    </div>

    <!-- A receber: valor real do portal da maquininha (manda) ou estimativa (plano B) -->
    <div id="recebivel" class="px-6 pb-4 scroll-mt-24">
        @if(session('success'))
            <p class="mb-2 text-xs font-semibold text-emerald-800" role="status">{{ session('success') }}</p>
        @endif
        @if($errors->has('valor'))
            <p class="mb-2 text-xs font-semibold text-rose-700" role="alert">{{ $errors->first('valor') }}</p>
        @endif

        @if($informadoReceber)
            <div class="rounded-xl bg-white px-4 py-3 ring-1 ring-slate-200 text-sm">
                <p class="text-slate-700">
                    <strong>A receber (valor real do portal da maquininha): R$ {{ $fmt($p['aReceber']) }}</strong>
                    <span class="text-xs text-slate-500">· informado em {{ $dia($p['aReceberInformadoEm']) }} · a estimativa seria R$ {{ $fmt($p['aReceberEstimado']) }}</span>
                </p>
                @if($p['aReceberDesatualizado'])
                    <p class="mt-1 text-xs font-semibold text-amber-800">Você importou extratos até {{ $dia($p['dataCorte']) }}, depois de informar este valor. O que já caiu na conta está no saldo: atualize o valor a receber para não contar duas vezes.</p>
                @endif
                <details class="mt-2 group" @if($errors->has('valor')) open @endif>
                    <summary class="cursor-pointer list-none text-xs font-semibold text-indigo-600">Atualizar valor</summary>
                    <div class="mt-2 flex flex-wrap items-end gap-3">
                        @include('dre.partials.recebivel-form', ['botao' => 'Salvar'])
                        <form method="POST" action="{{ route('dre.recebivel.excluir') }}">
                            @csrf @method('DELETE')
                            <input type="hidden" name="mes" value="{{ $p['mes'] }}">
                            <input type="hidden" name="ano" value="{{ $p['ano'] }}">
                            <button type="submit" class="text-xs font-semibold text-slate-500 hover:text-slate-800 underline">Voltar à estimativa</button>
                        </form>
                    </div>
                </details>
            </div>
        @else
            <div class="rounded-xl bg-amber-50 px-4 py-3 ring-1 ring-amber-300 text-sm" role="note">
                <p class="font-semibold text-amber-900">
                    ⚠️ A Receber Estimado (R$ {{ $fmt($p['aReceberEstimado']) }}). Para maior precisão no cálculo de distribuição de lucro, atualize este valor com o portal da maquininha.
                </p>
                <p class="mt-1 text-xs text-amber-800">Informe o total que ainda vai cair na conta até o fim do mês (agenda de recebimentos do portal), sem o que já entrou no extrato.</p>
                <div class="mt-3">@include('dre.partials.recebivel-form', ['botao' => 'Usar valor real'])</div>
            </div>
        @endif
    </div>

    <!-- A conta, à vista -->
    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-px bg-white/60 border-y {{ $deficit ? 'border-rose-200' : 'border-emerald-200' }} text-sm">
        @foreach([
            ['Saldo atual nas contas', $p['saldoAtual'], '', 'extratos até ' . $dia($p['dataCorte'])],
            ['(+) A receber até o fim do mês', $p['aReceber'], 'text-emerald-700', $informadoReceber ? 'valor real do portal da maquininha' : 'estimado: confirme no portal'],
            ['(−) Despesas pendentes', $p['despesasPendentes'] + $p['pagasForaDoExtrato'], 'text-rose-700', $p['pagasForaDoExtrato'] > 0
                ? 'inclui R$ ' . $fmt($p['pagasForaDoExtrato']) . ' pagos, ainda fora do extrato'
                : 'das quais R$ ' . $fmt($p['fixasPendentes']) . ' fixas'],
            ['(=) Caixa livre projetado', $p['caixaLivre'], $deficit ? 'text-rose-700' : 'text-emerald-800', 'no fim do mês'],
        ] as [$rot, $v, $cor, $sub])
            <div class="bg-white px-5 py-3">
                <dt class="text-xs text-slate-500">{{ $rot }}</dt>
                <dd class="text-base font-bold tabular-nums {{ $cor ?: ($v < 0 ? 'text-rose-700' : 'text-slate-900') }}">R$ {{ $fmt($v) }}</dd>
                <dd class="text-[11px] text-slate-500">{{ $sub }}</dd>
            </div>
        @endforeach
    </dl>

    @if($p['pendentes'] !== [] || $p['quitadas'] !== [])
        @php
            $manuais = count(array_filter($p['quitadas'], fn ($x) => $x['baixa'] === 'manual'));
            $abrir = session('abrirDespesas') || $errors->hasAny(['data_pagamento', 'valor_pago', 'pote_despesa_id']);
        @endphp
        <div x-data="{ baixa: null }" @keydown.escape.window="baixa = null">
        <details class="group bg-white" @if($abrir) open @endif>
            <summary class="cursor-pointer list-none px-6 py-3 text-xs font-semibold text-indigo-600">
                <span class="group-open:hidden">Ver despesas do mês ({{ count($p['pendentes']) }} pendentes, {{ count($p['quitadas']) }} pagas)</span>
                <span class="hidden group-open:inline">Ocultar despesas</span>
            </summary>
            @if($errors->hasAny(['data_pagamento', 'valor_pago', 'pote_despesa_id']))
                <div class="mx-6 mb-3 rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700 ring-1 ring-rose-200" role="alert">
                    @foreach($errors->only(['data_pagamento', 'valor_pago', 'pote_despesa_id']) as $erro)<p>{{ $erro }}</p>@endforeach
                </div>
            @endif
            <div class="px-6 pb-5 grid grid-cols-1 md:grid-cols-2 gap-6 text-sm">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-rose-700 mb-2">Pendentes</p>
                    <ul class="space-y-1.5">
                        @forelse($p['pendentes'] as $x)
                            <li class="flex items-center justify-between gap-3">
                                <span class="min-w-0 truncate">
                                    {{ $x['descricao'] }}
                                    <span class="text-xs text-slate-500">vence {{ $dia($x['vencimento']) }}@if($x['recorrencia'] === 'fixa') · fixa @endif</span>
                                    @if($x['vencida'])
                                        <span class="ml-1 rounded bg-amber-100 px-1.5 text-[10px] font-semibold text-amber-800" title="Venceu antes do último dia importado e não achamos saída de mesmo valor no extrato">sem baixa no extrato</span>
                                    @endif
                                </span>
                                <span class="flex shrink-0 items-center gap-2">
                                    <span class="tabular-nums font-semibold">R$ {{ $fmt($x['valor']) }}</span>
                                    <button type="button"
                                            @click="baixa = @js(['id' => $x['id'], 'descricao' => $x['descricao'], 'valor' => $fmt($x['valor'])])"
                                            class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-300 hover:bg-emerald-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                                            aria-label="Dar baixa em {{ $x['descricao'] }}">
                                        <span aria-hidden="true">✓</span> Dar baixa
                                    </button>
                                </span>
                            </li>
                        @empty
                            <li class="text-slate-500">Nenhuma.</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-emerald-700 mb-2">Já pagas</p>
                    <ul class="space-y-1.5">
                        @forelse($p['quitadas'] as $x)
                            <li class="flex items-start justify-between gap-3 text-slate-600">
                                <span class="min-w-0">
                                    <span class="block truncate">{{ $x['descricao'] }}</span>
                                    @if($x['baixa'] === 'manual')
                                        <span class="text-xs font-semibold text-emerald-700">(Baixa Manual em {{ $dia($x['pagoEm']) }})</span>
                                        @if($x['aguardandoExtrato'])
                                            <span class="ml-1 whitespace-nowrap rounded bg-slate-100 px-1.5 text-[10px] font-semibold text-slate-600" title="Pago depois do último extrato importado: o valor ainda está no saldo e por isso continua saindo do caixa livre">ainda fora do extrato</span>
                                        @endif
                                    @else
                                        <span class="text-xs text-slate-500">pago {{ $dia($x['pagoEm']) }} · baixa pelo extrato</span>
                                    @endif
                                </span>
                                <span class="flex shrink-0 items-center gap-2">
                                    <span class="tabular-nums text-right">
                                        R$ {{ $fmt($x['valorPago']) }}
                                        @if(abs($x['valorPago'] - $x['valor']) >= 0.005)
                                            <span class="block text-[10px] text-slate-400">previsto R$ {{ $fmt($x['valor']) }}</span>
                                        @endif
                                    </span>
                                    @if($x['baixa'] === 'manual')
                                        <form method="POST" action="{{ route('dre.baixa.excluir', $x['baixaId']) }}">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="text-[11px] font-semibold text-slate-400 underline hover:text-slate-700" aria-label="Desfazer baixa de {{ $x['descricao'] }}">desfazer</button>
                                        </form>
                                    @endif
                                </span>
                            </li>
                        @empty
                            <li class="text-slate-500">Nenhuma ainda.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <p class="px-6 pb-4 text-[11px] text-slate-500">
                Como a baixa é feita: primeiro vale a baixa manual (botão "Dar baixa"). Sem ela, uma saída do extrato no mesmo mês e com o mesmo valor quita a despesa.
                Cada saída quita uma só despesa; transferências entre contas e retiradas não quitam. Pagou com juros ou desconto? Use "Dar baixa" com o valor pago.
                @if($p['pagasForaDoExtrato'] > 0) R$ {{ $fmt($p['pagasForaDoExtrato']) }} já pagos ainda não aparecem no extrato importado: continuam saindo do caixa livre até você importar o extrato. @endif
                @if($vencidas !== []) {{ count($vencidas) }} {{ count($vencidas) === 1 ? 'despesa venceu' : 'despesas venceram' }} sem baixa: confira se já foram pagas. @endif
            </p>
        </details>

        <!-- Modal: baixa manual -->
        <div x-show="baixa" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4" @click.self="baixa = null">
            <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="baixa-titulo">
                <template x-if="baixa">
                    <form method="POST" action="{{ route('dre.baixa.salvar') }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="pote_despesa_id" :value="baixa.id">
                        <div>
                            <h4 id="baixa-titulo" class="text-base font-bold text-slate-900">Dar baixa</h4>
                            <p class="text-sm text-slate-600" x-text="baixa.descricao"></p>
                        </div>
                        <label class="block">
                            <span class="block text-xs font-medium text-slate-600">Data do pagamento</span>
                            <input type="date" name="data_pagamento" required value="{{ now()->toDateString() }}" x-init="$el.focus()"
                                   class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        </label>
                        <label class="block">
                            <span class="block text-xs font-medium text-slate-600">Valor pago (R$)</span>
                            <input type="text" name="valor_pago" inputmode="decimal" required autocomplete="off" :value="baixa.valor"
                                   class="mt-1 w-full rounded-lg border-slate-300 text-sm tabular-nums focus:border-indigo-500 focus:ring-indigo-500">
                            <span class="mt-1 block text-[11px] text-slate-500">Pagou com juros ou desconto? Altere para o valor exato.</span>
                        </label>
                        <div class="flex justify-end gap-2 pt-1">
                            <button type="button" @click="baixa = null" class="rounded-lg px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100">Cancelar</button>
                            <button type="submit" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2">Confirmar baixa</button>
                        </div>
                    </form>
                </template>
            </div>
        </div>
        </div>
    @endif
</section>
