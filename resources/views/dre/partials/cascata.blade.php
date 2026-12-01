{{--
    DRE em cascata (11 linhas do DreService::LINHAS) de um período.
    Recebe: $d (dados do mês ou totais do ano), $linhas, $anterior (mês anterior ou null), $modo ('web' | 'print').
    Linhas com grupo abrem o detalhe por categoria; linhas "=" são resultados.
--}}
@php
    $modo = $modo ?? 'web';
    $anterior = $anterior ?? null;
    $fmt = fn ($v) => number_format((float) $v, 2, ',', '.');
    $web = $modo === 'web';
    // Linhas que somam negativo na cascata mostram "−"
    $menos = ['deducoes', 'custosVariaveis', 'despesasFixas', 'destinacoes'];
    $destaque = ['resultadoOperacional' => true, 'geracaoCaixa' => true];
    $variacao = function (string $k) use ($d, $anterior) {
        if (! $anterior || abs((float) $anterior[$k]) < 0.005) {
            return null;
        }
        return ($d[$k] - $anterior[$k]) / abs($anterior[$k]) * 100;
    };
@endphp

<table class="w-full {{ $web ? 'text-sm' : 'text-[11px]' }}">
    <tbody>
        @foreach($linhas as $k => [$num, $rotulo, $sinal, $explica, $grupo])
            @if($k === 'destinacoes')
                {{-- Separação visual: operação acima, decisões suas abaixo --}}
                <tr>
                    <td colspan="3" class="{{ $web ? 'px-6 pt-6 pb-2' : 'px-4 pt-3 pb-1' }} text-[11px] font-bold uppercase tracking-wider text-amber-700">
                        Para onde foi o dinheiro <span class="font-medium normal-case tracking-normal text-slate-500">· decisões suas, não são prejuízo</span>
                    </td>
                </tr>
            @endif

            @php
                $v = (float) $d[$k];
                $resultado = $grupo === null;
                $itens = $d['detalhes'][$k] ?? [];
                $var = $variacao($k);
                $pct = match ($k) {
                    'margemContribuicao' => $d['margemContribuicaoPct'],
                    'resultadoOperacional' => $d['margemOperacionalPct'],
                    'geracaoCaixa' => $d['geracaoCaixaPct'],
                    default => null,
                };
                $classeLinha = match (true) {
                    isset($destaque[$k]) => 'bg-slate-900 text-white',
                    $resultado => 'bg-slate-100 text-slate-900',
                    default => 'bg-white text-slate-700',
                };
                $classeValor = match (true) {
                    isset($destaque[$k]) => $v < 0 ? 'text-rose-300' : 'text-emerald-300',
                    $resultado => $v < 0 ? 'text-rose-700' : 'text-slate-900',
                    in_array($k, $menos, true) => 'text-rose-700',
                    default => $v < 0 ? 'text-rose-700' : 'text-emerald-700',
                };
            @endphp

            <tr class="{{ $classeLinha }} border-b {{ isset($destaque[$k]) ? 'border-slate-800' : 'border-slate-100' }}">
                <td class="{{ $web ? 'px-6 py-3' : 'px-4 py-1.5' }} align-top">
                    <div class="flex items-baseline gap-2">
                        <span class="w-6 shrink-0 text-right font-mono text-[11px] {{ isset($destaque[$k]) ? 'text-slate-400' : 'text-slate-400' }}">{{ $num }}</span>
                        <div class="min-w-0">
                            @if($web && $itens !== [])
                                <details class="group">
                                    <summary class="cursor-pointer list-none {{ $resultado ? 'font-bold' : 'font-semibold' }}">
                                        <span class="text-slate-400 mr-0.5">{{ $sinal === '=' ? '=' : '(' . $sinal . ')' }}</span>
                                        {{ $rotulo }}
                                        <span class="ml-1 text-[11px] font-medium text-indigo-600 group-open:hidden">ver {{ count($itens) }} {{ count($itens) === 1 ? 'categoria' : 'categorias' }}</span>
                                        <span class="ml-1 text-[11px] font-medium text-indigo-600 hidden group-open:inline">ocultar</span>
                                    </summary>
                                    <ul class="mt-2 mb-1 space-y-1 border-l-2 border-slate-200 pl-3">
                                        @foreach($itens as $cat => $valor)
                                            <li class="flex justify-between gap-6 text-[12px] text-slate-600">
                                                <span class="truncate">{{ $cat }}</span>
                                                <span class="tabular-nums {{ $valor < 0 ? 'text-rose-600' : '' }}">R$ {{ $fmt($valor) }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            @else
                                <p class="{{ $resultado ? 'font-bold' : 'font-semibold' }}">
                                    <span class="{{ isset($destaque[$k]) ? 'text-slate-500' : 'text-slate-400' }} mr-0.5">{{ $sinal === '=' ? '=' : '(' . $sinal . ')' }}</span>
                                    {{ $rotulo }}
                                </p>
                                @if(! $web && $itens !== [])
                                    <p class="text-[9px] text-slate-500">{{ collect($itens)->map(fn ($valor, $cat) => $cat . ' ' . $fmt($valor))->join(' · ') }}</p>
                                @endif
                            @endif
                            <p class="{{ $web ? 'text-xs' : 'text-[8.5px]' }} {{ isset($destaque[$k]) ? 'text-slate-400' : 'text-slate-500' }} font-normal">{{ $explica }}</p>
                        </div>
                    </div>
                </td>
                <td class="{{ $web ? 'px-3 py-3' : 'px-2 py-1.5' }} text-right align-top whitespace-nowrap text-xs">
                    @if($pct !== null)
                        <span class="{{ isset($destaque[$k]) ? 'text-slate-300' : 'text-slate-500' }}">{{ number_format($pct, 1, ',', '.') }}% da receita</span>
                    @endif
                    @if($var !== null && $web)
                        <span class="block {{ ($var >= 0) === ! in_array($k, $menos, true) ? 'text-emerald-600' : 'text-rose-600' }}" title="Comparado ao mês anterior">
                            {{ $var >= 0 ? '▲' : '▼' }} {{ number_format(abs($var), 0, ',', '.') }}% vs mês anterior
                        </span>
                    @endif
                </td>
                <td class="{{ $web ? 'px-6 py-3 text-base' : 'px-4 py-1.5' }} text-right align-top whitespace-nowrap font-bold tabular-nums {{ $classeValor }}">
                    {{-- linhas de subtração mostram "−"; se ficaram negativas (ex.: estorno maior que a despesa), somam: "+" --}}
                    {{ in_array($k, $menos, true) && $v != 0 ? ($v > 0 ? '− ' : '+ ') : '' }}R$ {{ $fmt(in_array($k, $menos, true) ? abs($v) : $v) }}
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
