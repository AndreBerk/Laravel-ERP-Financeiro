{{-- Formulário do valor real a receber no mês. Recebe $p (projeção), $fmt, $botao. --}}
<form method="POST" action="{{ route('dre.recebivel.salvar') }}" class="flex flex-wrap items-end gap-2">
    @csrf
    <input type="hidden" name="mes" value="{{ $p['mes'] }}">
    <input type="hidden" name="ano" value="{{ $p['ano'] }}">
    <label class="block">
        <span class="block text-xs font-medium text-slate-600">A receber até o fim do mês (R$)</span>
        <input type="text" name="valor" inputmode="decimal" required autocomplete="off"
               value="{{ old('valor', $p['aReceberFonte'] === 'informado' ? $fmt($p['aReceber']) : '') }}"
               placeholder="ex.: 26.327,88"
               class="mt-1 w-44 rounded-lg border-slate-300 text-sm tabular-nums focus:border-indigo-500 focus:ring-indigo-500">
    </label>
    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2">
        {{ $botao }}
    </button>
</form>
