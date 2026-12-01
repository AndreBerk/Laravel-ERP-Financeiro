{{-- Glossário do DRE. Uso: @include('dre.partials.glossario', ['modo' => 'web'|'print']) --}}
@php
    $modo = $modo ?? 'web';
    $itens = [
        [
            'titulo' => 'Receita bruta',
            'formula' => 'PIX + depósitos da maquininha + outras receitas',
            'texto' => 'Entradas das vendas que caíram nas contas no período (regime de caixa). Vale o dia em que o dinheiro entrou, não o dia da venda. Não entram saldo anterior, transferências entre suas contas, rendimentos nem resgates.',
            'cor' => 'emerald',
        ],
        [
            'titulo' => 'Margem de contribuição',
            'formula' => 'Receita líquida − custos variáveis',
            'texto' => 'Quanto sobra das vendas, depois de impostos, taxas e mercadoria, para pagar as despesas fixas. Em % mostra quantos centavos de cada R$ 1 vendido ficam para o fixo e o lucro.',
            'cor' => 'indigo',
        ],
        [
            'titulo' => 'Resultado operacional',
            'formula' => 'Margem de contribuição − despesas fixas',
            'texto' => 'O lucro (ou prejuízo) da operação da loja, antes de qualquer retirada. É o termômetro da saúde do negócio: positivo, a operação se paga e sobra.',
            'cor' => 'sky',
        ],
        [
            'titulo' => 'Destinações',
            'formula' => 'Pró-labore + distribuição de lucro + reinvestimento + reservas',
            'texto' => 'Não são despesas da loja: são decisões sobre o que fazer com o dinheiro gerado. Resgates de reserva abatem esta linha.',
            'cor' => 'amber',
        ],
        [
            'titulo' => 'Geração líquida de caixa',
            'formula' => 'Resultado antes da destinação − destinações',
            'texto' => 'Quanto o caixa cresceu (ou diminuiu) no período. Bate com a variação do saldo somado das contas. Negativo: as destinações usaram dinheiro que já estava na conta.',
            'cor' => 'slate',
        ],
        [
            'titulo' => 'Movimento neutro',
            'formula' => 'Transferências entre suas próprias contas',
            'texto' => 'Dinheiro que só mudou de conta. Fica fora do DRE (não é receita nem despesa), mas continua no fluxo de cada banco para o saldo bater com o extrato.',
            'cor' => 'violet',
        ],
    ];
    $tons = [
        'emerald' => ['borda' => 'border-emerald-400', 'titulo' => 'text-emerald-800', 'fundo' => 'bg-emerald-50'],
        'indigo' => ['borda' => 'border-indigo-400', 'titulo' => 'text-indigo-800', 'fundo' => 'bg-indigo-50'],
        'sky' => ['borda' => 'border-sky-400', 'titulo' => 'text-sky-800', 'fundo' => 'bg-sky-50'],
        'amber' => ['borda' => 'border-amber-400', 'titulo' => 'text-amber-800', 'fundo' => 'bg-amber-50'],
        'violet' => ['borda' => 'border-violet-400', 'titulo' => 'text-violet-800', 'fundo' => 'bg-violet-50'],
        'slate' => ['borda' => 'border-slate-400', 'titulo' => 'text-slate-800', 'fundo' => 'bg-slate-50'],
    ];
@endphp

@if($modo === 'print')
    <section class="glossario mt-5 pt-3 border-t-2 border-slate-800">
        <h2 class="text-[11px] font-black uppercase tracking-wide text-slate-900">Glossário financeiro: como ler este relatório</h2>
        <p class="text-[9px] text-slate-500 mt-0.5 mb-2">Este relatório usa o <strong>regime de caixa</strong>: conta o dinheiro na data em que entrou ou saiu do banco, não na data da venda ou da compra.</p>
        <div class="grid grid-cols-2 gap-2">
            @foreach($itens as $item)
                <div class="evitar-quebra border-l-4 {{ $tons[$item['cor']]['borda'] }} {{ $tons[$item['cor']]['fundo'] }} rounded-r px-2.5 py-1.5">
                    <p class="text-[10px] font-black {{ $tons[$item['cor']]['titulo'] }}">{{ $item['titulo'] }}</p>
                    <p class="text-[8.5px] font-semibold text-slate-600 italic">{{ $item['formula'] }}</p>
                    <p class="text-[8.5px] leading-snug text-slate-700 mt-0.5">{{ $item['texto'] }}</p>
                </div>
            @endforeach
        </div>
    </section>
@else
    <details class="group bg-white rounded-2xl ring-1 ring-slate-200 shadow-sm" open>
        <summary class="flex items-center justify-between gap-3 px-6 py-4 cursor-pointer select-none list-none">
            <div class="flex items-center gap-3">
                <span class="flex items-center justify-center w-8 h-8 rounded-full bg-slate-100 text-slate-600 text-sm font-bold">?</span>
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Entenda o cálculo</h3>
                    <p class="text-xs text-slate-500">Regime de caixa: vale a data em que o dinheiro entrou ou saiu do banco.</p>
                </div>
            </div>
            <span class="text-xs font-semibold text-slate-500 group-open:hidden">Mostrar</span>
            <span class="text-xs font-semibold text-slate-500 hidden group-open:inline">Ocultar</span>
        </summary>
        <div class="px-6 pb-6 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            @foreach($itens as $item)
                <div class="rounded-xl border-t-4 {{ $tons[$item['cor']]['borda'] }} {{ $tons[$item['cor']]['fundo'] }} p-4">
                    <p class="text-sm font-bold {{ $tons[$item['cor']]['titulo'] }}">{{ $item['titulo'] }}</p>
                    <p class="text-[11px] font-semibold text-slate-500 mt-1">{{ $item['formula'] }}</p>
                    <p class="text-xs leading-relaxed text-slate-700 mt-2">{{ $item['texto'] }}</p>
                </div>
            @endforeach
        </div>
    </details>
@endif
