<?php

/**
 * Limpeza das cópias de lançamentos gravadas no lote errado (tabela `conciliacoes`).
 *
 * O que é "cópia": linha cuja data NÃO pertence ao mês do lote (ex.: 16/10 dentro do lote 03/2026)
 * E que tem um "gêmeo" idêntico no lote do próprio mês (mesma origem, conta, data, tipo, descrição
 * e valor). Só essas são apagadas; o gêmeo no lote certo fica.
 *
 * Nada é apagado se a linha:
 *   - não tiver gêmeo no lote certo (apagar perderia o lançamento);
 *   - tiver categoria diferente da do gêmeo (você pode ter classificado a cópia à mão).
 * Essas aparecem no relatório para você decidir.
 *
 * Modo padrão = SIMULAÇÃO (só lê e mostra o que seria apagado):
 *     php artisan tinker scripts/limpeza-lotes-invadidos.php
 *
 * Executar de verdade (faz backup do arquivo .sqlite antes e apaga numa transação):
 *     PowerShell:  $env:CONFIRMAR="1"; php artisan tinker scripts/limpeza-lotes-invadidos.php; Remove-Item Env:CONFIRMAR
 *     Bash:        CONFIRMAR=1 php artisan tinker scripts/limpeza-lotes-invadidos.php
 */

use Illuminate\Support\Facades\DB;

$executar = getenv('CONFIRMAR') === '1';
$brl = fn ($v) => 'R$ ' . number_format((float) $v, 2, ',', '.');
$linha = fn () => print(str_repeat('─', 100) . "\n");

if (DB::connection()->getDriverName() !== 'sqlite') {
    echo "Este script foi feito para SQLite.\n";
    return;
}

// Linhas fora do mês do lote, com o id do gêmeo no lote certo (se existir)
$candidatas = DB::select(<<<'SQL'
    SELECT c.id, c.origem, c.conta_instituicao AS conta, c.mes_referencia AS mes_lote, c.ano_referencia AS ano_lote,
           c.data_transacao, c.tipo, c.descricao, c.valor, c.categoria, c.categoria_manual,
           (SELECT g.id FROM conciliacoes g
             WHERE g.id <> c.id
               AND g.origem = c.origem AND g.conta_instituicao = c.conta_instituicao
               AND g.data_transacao = c.data_transacao AND g.tipo = c.tipo
               AND g.descricao = c.descricao AND g.valor = c.valor
               AND g.mes_referencia = CAST(strftime('%m', c.data_transacao) AS INTEGER)
               AND g.ano_referencia = CAST(strftime('%Y', c.data_transacao) AS INTEGER)
             ORDER BY g.id LIMIT 1) AS gemeo_id
      FROM conciliacoes c
     WHERE CAST(strftime('%m', c.data_transacao) AS INTEGER) <> c.mes_referencia
        OR CAST(strftime('%Y', c.data_transacao) AS INTEGER) <> c.ano_referencia
     ORDER BY c.ano_referencia, c.mes_referencia, c.data_transacao, c.id
SQL);

$gemeos = collect(DB::table('conciliacoes')->whereIn('id', array_filter(array_column($candidatas, 'gemeo_id')))->get(['id', 'categoria']))->keyBy('id');

$apagar = $semGemeo = $categoriaDiferente = [];
foreach ($candidatas as $c) {
    if (! $c->gemeo_id) {
        $semGemeo[] = $c;
    } elseif (mb_strtolower(trim((string) $c->categoria)) !== mb_strtolower(trim((string) $gemeos[$c->gemeo_id]->categoria))) {
        $categoriaDiferente[] = $c;
    } else {
        $apagar[] = $c;
    }
}

echo "\n" . ($executar ? '>>> EXECUÇÃO' : '>>> SIMULAÇÃO (nada será apagado)') . ' · banco: ' . DB::connection()->getDatabaseName() . "\n";
echo '    ' . DB::table('conciliacoes')->count() . ' registros · ' . count($candidatas) . " fora do mês do lote\n\n";

$linha();
echo '  A APAGAR: ' . count($apagar) . " cópias (têm gêmeo idêntico no lote do próprio mês)\n";
$linha();
foreach (collect($apagar)->groupBy(fn ($c) => sprintf('%d-%02d', $c->ano_lote, $c->mes_lote)) as $lote => $grupo) {
    $ent = collect($grupo)->where('tipo', 'entrada')->sum('valor');
    $sai = collect($grupo)->where('tipo', 'saida')->sum('valor');
    printf("  Lote %s | %2d linhas | entradas %s | saídas %s | ids %s\n",
        substr($lote, 5) . '/' . substr($lote, 0, 4), count($grupo), $brl($ent), $brl($sai), collect($grupo)->pluck('id')->implode(','));
}
printf("\n  Total: %d linhas · entradas %s · saídas %s\n",
    count($apagar), $brl(collect($apagar)->where('tipo', 'entrada')->sum('valor')), $brl(collect($apagar)->where('tipo', 'saida')->sum('valor')));

foreach (['MANTIDAS — sem gêmeo no lote certo (apagar perderia o lançamento)' => $semGemeo,
          'MANTIDAS — categoria diferente da do gêmeo (confira à mão)' => $categoriaDiferente] as $titulo => $grupo) {
    echo "\n";
    $linha();
    echo '  ' . $titulo . ': ' . count($grupo) . "\n";
    $linha();
    foreach ($grupo as $c) {
        printf("  id %-6d | lote %02d/%d | %s | %-7s | %12s | %s | cat: %s\n",
            $c->id, $c->mes_lote, $c->ano_lote, $c->data_transacao, $c->tipo, $brl($c->valor), mb_strimwidth($c->descricao, 0, 40, '…'), $c->categoria);
    }
}

if (! $executar) {
    echo "\n  Simulação concluída. Para apagar as " . count($apagar) . " cópias listadas, rode com CONFIRMAR=1 (o backup é feito antes).\n\n";
    return;
}

if ($apagar === []) {
    echo "\n  Nada a apagar.\n\n";
    return;
}

// Backup do arquivo inteiro antes de qualquer DELETE
$arquivo = DB::connection()->getDatabaseName();
$pastaBackup = dirname($arquivo) . DIRECTORY_SEPARATOR . 'backups';
if (! is_dir($pastaBackup)) {
    mkdir($pastaBackup, 0755, true);
}
DB::statement('PRAGMA wal_checkpoint(FULL)'); // garante que o .sqlite está completo antes de copiar
$backup = $pastaBackup . DIRECTORY_SEPARATOR . 'database-antes-limpeza-' . date('Ymd-His') . '.sqlite';
if (! copy($arquivo, $backup)) {
    echo "\n  Falha ao criar o backup em {$backup}. Nada foi apagado.\n\n";
    return;
}
echo "\n  Backup: {$backup}\n";

$ids = array_column($apagar, 'id');
$antes = DB::table('conciliacoes')->count();
DB::transaction(function () use ($ids) {
    $apagados = DB::table('conciliacoes')->whereIn('id', $ids)->delete();
    if ($apagados !== count($ids)) {
        throw new RuntimeException("Esperava apagar " . count($ids) . " e apagaria {$apagados}: nada foi alterado.");
    }
});
$depois = DB::table('conciliacoes')->count();

printf("  Apagadas %d linhas (%d → %d registros).\n", $antes - $depois, $antes, $depois);
echo "  Para desfazer: feche o app e copie o backup por cima de {$arquivo}.\n\n";
