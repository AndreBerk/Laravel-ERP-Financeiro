<?php

/**
 * Auditoria da tabela `conciliacoes` — SOMENTE LEITURA (só SELECT; não altera nem exclui nada).
 *
 * Rodar:   php artisan tinker scripts/auditoria-competencia.php
 * Outro mês na análise 3:   AUDIT_MES=10 AUDIT_ANO=2026 php artisan tinker scripts/auditoria-competencia.php
 * Listar repetidos do mesmo lote (2b): AUDIT_DETALHE=1 php artisan tinker scripts/auditoria-competencia.php
 * (No PowerShell: $env:AUDIT_MES=10; php artisan tinker scripts/auditoria-competencia.php)
 *
 * Obs.: a coluna de data desta tabela se chama `data_transacao` (gravada como 'Y-m-d').
 */

use App\Models\Conciliacao;
use Illuminate\Support\Facades\DB;

$mesAudit = (int) (getenv('AUDIT_MES') ?: 11);
$anoAudit = (int) (getenv('AUDIT_ANO') ?: 2026);

$brl = fn ($v) => 'R$ ' . number_format((float) $v, 2, ',', '.');
$linha = fn () => print(str_repeat('─', 110) . "\n");
$titulo = function (string $t) use ($linha) { echo "\n"; $linha(); echo "  {$t}\n"; $linha(); };

echo "\nBanco: " . DB::connection()->getDatabaseName() . ' · ' . DB::table('conciliacoes')->count() . " registros em conciliacoes\n";

// ─────────────────────────────────────────────────────────────────────────────
// 1. Vazamento de meses: lote (mes/ano_referencia) diferente do mês real da data
// ─────────────────────────────────────────────────────────────────────────────
$titulo('1. LOTES INVADIDOS — lançamentos cuja data não pertence ao mês do lote');

$vazamentos = DB::table('conciliacoes')
    ->selectRaw("origem, conta_instituicao as conta, ano_referencia as ano_lote, mes_referencia as mes_lote,
                 strftime('%m', data_transacao) as mes_real, strftime('%Y', data_transacao) as ano_real,
                 tipo, COUNT(*) as qtd, SUM(valor) as total")
    ->whereRaw("CAST(strftime('%m', data_transacao) AS INTEGER) != mes_referencia
                OR CAST(strftime('%Y', data_transacao) AS INTEGER) != ano_referencia")
    ->groupBy('origem', 'conta_instituicao', 'ano_referencia', 'mes_referencia', 'mes_real', 'ano_real', 'tipo')
    ->orderBy('ano_referencia')->orderBy('mes_referencia')->orderBy('ano_real')->orderBy('mes_real')
    ->get();

if ($vazamentos->isEmpty()) {
    echo "  Nenhum lote invadido.\n";
} else {
    foreach ($vazamentos as $v) {
        printf("  Lote: %02d/%d | %-20s | Mês real: %s/%s | %-7s | Qtd: %3d | Total: %s\n",
            $v->mes_lote, $v->ano_lote, "{$v->origem}/{$v->conta}", $v->mes_real, $v->ano_real, $v->tipo, $v->qtd, $brl($v->total));
    }
    printf("\n  Soma: %d linhas fora do mês do lote\n", $vazamentos->sum('qtd'));
}

// ─────────────────────────────────────────────────────────────────────────────
// 2. Duplicados exatos: mesma data + valor + tipo + descrição (e mesma conta)
//    2a. em LOTES DIFERENTES  -> o mesmo extrato importado mais de uma vez (lixo)
//    2b. dentro do MESMO lote -> pode ser legítimo (duas tarifas iguais no dia, duas vendas iguais)
// ─────────────────────────────────────────────────────────────────────────────
$duplicados = DB::table('conciliacoes')
    ->selectRaw("data_transacao, conta_instituicao as conta, origem, tipo, descricao, valor,
                 COUNT(*) as repeticoes,
                 COUNT(DISTINCT ano_referencia * 100 + mes_referencia) as qtd_lotes,
                 GROUP_CONCAT(printf('%02d/%d', mes_referencia, ano_referencia), ', ') as lotes")
    ->groupBy('data_transacao', 'conta_instituicao', 'origem', 'tipo', 'descricao', 'valor')
    ->havingRaw('COUNT(*) > 1')
    ->orderBy('data_transacao')->orderByDesc('repeticoes')
    ->get();

$entreLotes = $duplicados->where('qtd_lotes', '>', 1);
$mesmoLote = $duplicados->where('qtd_lotes', 1);
$resumo = fn ($grupo) => sprintf('%d grupos · %d cópias além da primeira · %s em cópias',
    $grupo->count(), $grupo->sum(fn ($d) => $d->repeticoes - 1), $brl($grupo->sum(fn ($d) => ($d->repeticoes - 1) * $d->valor)));
$listar = function ($grupo) use ($brl) {
    foreach ($grupo as $d) {
        printf("  %s | %-8s | %-7s | %s | x%-2d | %s\n      Lotes onde aparece: %s\n",
            $d->data_transacao, $d->conta, $d->tipo, str_pad($brl($d->valor), 14, ' ', STR_PAD_LEFT), $d->repeticoes,
            mb_strimwidth($d->descricao, 0, 60, '…'), $d->lotes);
    }
};

$titulo('2a. DUPLICADOS ENTRE LOTES — mesmo lançamento gravado em lotes diferentes');
if ($entreLotes->isEmpty()) {
    echo "  Nenhum.\n";
} else {
    $listar($entreLotes);
    echo "\n  " . $resumo($entreLotes) . "\n";
}

$titulo('2b. REPETIDOS DENTRO DO MESMO LOTE — conferir no extrato antes de mexer (podem ser legítimos)');
if ($mesmoLote->isEmpty()) {
    echo "  Nenhum.\n";
} else {
    echo "  " . $resumo($mesmoLote) . "\n";
    if (getenv('AUDIT_DETALHE')) {
        echo "\n";
        $listar($mesmoLote);
    } else {
        echo "  (Para listar um a um: AUDIT_DETALHE=1 php artisan tinker scripts/auditoria-competencia.php)\n";
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. Prova real do DRE para o mês auditado
// ─────────────────────────────────────────────────────────────────────────────
[$inicio, $fim] = Conciliacao::limitesDoMes($mesAudit, $anoAudit);
$titulo(sprintf('3. PROVA REAL DO DRE — %02d/%d (período %s até %s)', $mesAudit, $anoAudit, $inicio, $fim));

$somar = fn ($q) => $q->selectRaw("origem,
        COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN valor END), 0) as entradas,
        COALESCE(SUM(CASE WHEN tipo = 'saida' THEN valor END), 0) as saidas,
        COUNT(*) as qtd")
    ->groupBy('origem')->get()->keyBy('origem');

$antigo = $somar(Conciliacao::query()->where('mes_referencia', $mesAudit)->where('ano_referencia', $anoAudit));      // forma antiga (só o lote)
$soData = $somar(Conciliacao::query()->whereBetween('data_transacao', [$inicio, $fim]));                               // só a data real
$novo = $somar(Conciliacao::query()->daCompetencia($mesAudit, $anoAudit));                                             // escopo novo (lote + data)

$origens = $antigo->keys()->merge($soData->keys())->merge($novo->keys())->unique()->sort()->values();
if ($origens->isEmpty()) {
    echo "  Nenhum lançamento para esse mês.\n";
}
foreach ($origens as $o) {
    echo "\n  Origem: {$o}\n";
    printf("  %-26s %18s %18s %18s\n", '', 'Antigo (só lote)', 'Só data real', 'Novo (escopo DRE)');
    foreach (['entradas' => 'Entradas', 'saidas' => 'Saídas', 'qtd' => 'Lançamentos'] as $campo => $rotulo) {
        $fmt = fn ($c) => $campo === 'qtd' ? (string) (int) ($c[$o]->qtd ?? 0) : $brl($c[$o]->$campo ?? 0);
        printf("  %-26s %18s %18s %18s\n", $rotulo, $fmt($antigo), $fmt($soData), $fmt($novo));
    }
    $difE = ($antigo[$o]->entradas ?? 0) - ($novo[$o]->entradas ?? 0);
    $difS = ($antigo[$o]->saidas ?? 0) - ($novo[$o]->saidas ?? 0);
    printf("  %-26s %18s %18s\n", 'Diferença antigo − novo', $brl($difE), $brl($difS));
}

echo "\n  Leitura: 'Antigo' soma o lote inteiro (inclui dias do mês seguinte); 'Só data real' soma por data, mesmo\n"
   . "  de outros lotes (duplicados entram em dobro); 'Novo' é o que o DRE e o Dashboard usam agora: lote E data.\n\n";
