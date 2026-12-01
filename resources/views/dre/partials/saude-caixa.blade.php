{{--
    Saúde do caixa e antecipação (mês atual). Recebe $p = DreService::projecaoCaixa().
    Caixa livre projetado = saldo atual + a receber até o fim do mês − despesas pendentes da aba Despesas.
--}}
@php
    $fmt = fn ($v) => number_format((float) $v, 2, ',', '.');
    $dia = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m') : '–';
    $deficit = $p['situacao'] === 'deficit';
    $vencidas = array_filter($p['pendentes'], fn ($x) => $x['vencida']);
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

    <!-- A conta, à vista -->
    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-px bg-white/60 border-y {{ $deficit ? 'border-rose-200' : 'border-emerald-200' }} text-sm">
        @foreach([
            ['Saldo atual nas contas', $p['saldoAtual'], '', 'extratos até ' . $dia($p['dataCorte'])],
            ['(+) A receber até o fim do mês', $p['aReceber'], 'text-emerald-700', 'parcelas da maquininha (estimado)'],
            ['(−) Despesas pendentes', $p['despesasPendentes'], 'text-rose-700', 'das quais R$ ' . $fmt($p['fixasPendentes']) . ' fixas'],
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
        <details class="group bg-white">
            <summary class="cursor-pointer list-none px-6 py-3 text-xs font-semibold text-indigo-600">
                <span class="group-open:hidden">Ver despesas do mês ({{ count($p['pendentes']) }} pendentes, {{ count($p['quitadas']) }} com baixa no extrato)</span>
                <span class="hidden group-open:inline">Ocultar despesas</span>
            </summary>
            <div class="px-6 pb-5 grid grid-cols-1 md:grid-cols-2 gap-6 text-sm">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-rose-700 mb-2">Pendentes</p>
                    <ul class="space-y-1">
                        @forelse($p['pendentes'] as $x)
                            <li class="flex justify-between gap-4">
                                <span class="min-w-0 truncate">
                                    {{ $x['descricao'] }}
                                    <span class="text-xs text-slate-500">vence {{ $dia($x['vencimento']) }}@if($x['recorrencia'] === 'fixa') · fixa @endif</span>
                                    @if($x['vencida'])
                                        <span class="ml-1 rounded bg-amber-100 px-1.5 text-[10px] font-semibold text-amber-800" title="Venceu antes do último dia importado e não achamos saída de mesmo valor no extrato">sem baixa no extrato</span>
                                    @endif
                                </span>
                                <span class="tabular-nums font-semibold">R$ {{ $fmt($x['valor']) }}</span>
                            </li>
                        @empty
                            <li class="text-slate-500">Nenhuma.</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-emerald-700 mb-2">Já pagas (baixa no extrato)</p>
                    <ul class="space-y-1">
                        @forelse($p['quitadas'] as $x)
                            <li class="flex justify-between gap-4 text-slate-600">
                                <span class="min-w-0 truncate">{{ $x['descricao'] }} <span class="text-xs text-slate-500">pago {{ $dia($x['pagoEm']) }}</span></span>
                                <span class="tabular-nums">R$ {{ $fmt($x['valor']) }}</span>
                            </li>
                        @empty
                            <li class="text-slate-500">Nenhuma ainda.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <p class="px-6 pb-4 text-[11px] text-slate-500">
                Como a baixa é feita: uma saída do extrato no mesmo mês e com o mesmo valor quita a despesa (cada saída quita uma só).
                Transferências entre contas e retiradas não quitam. Se pagou com valor diferente (juros, desconto), a despesa continua pendente aqui.
                @if($vencidas !== []) {{ count($vencidas) }} {{ count($vencidas) === 1 ? 'despesa venceu' : 'despesas venceram' }} sem baixa: confira se já foram pagas. @endif
            </p>
        </details>
    @endif
</section>
