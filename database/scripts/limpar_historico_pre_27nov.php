<?php
declare(strict_types=1);

/**
 * Projeto Repack - Script CLI de Purge de Dados de Teste Anteriores a 27/11/2026
 * Executa limpeza transacional de históricos mantendo 100% íntegros os cadastros e dados reais
 */

if (php_sapi_name() !== 'cli') {
    die("Acesso negado. Este script deve ser executado exclusivamente via CLI.\n");
}

require_once __DIR__ . '/../../app/config/config.php';
require_once __DIR__ . '/../../app/config/database.php';

$dataLimite = '2026-11-27 00:00:00';
$dryRun = in_array('--dry-run', $argv, true);

echo "====================================================================\n";
echo " PROJETO REPACK - LIMPEZA DE DADOS DE TESTE (ANTERIORES A 27/11/2026) \n";
echo "====================================================================\n";
echo "Modo: " . ($dryRun ? "[SIMULAÇÃO / DRY-RUN]" : "[EXECUÇÃO REAL]") . "\n";
echo "Data de Corte: < {$dataLimite}\n\n";

$pdo = Database::getConnection();

// Mapeamento das tabelas e consultas de contagem / deleção
$tabelas = [
    'pedido_itens' => [
        'count' => "SELECT COUNT(*) FROM pedido_itens pi JOIN pedidos p ON p.id = pi.pedido_id WHERE p.created_at < :limite",
        'delete' => "DELETE pi FROM pedido_itens pi JOIN pedidos p ON p.id = pi.pedido_id WHERE p.created_at < :limite"
    ],
    'pedidos' => [
        'count' => "SELECT COUNT(*) FROM pedidos WHERE created_at < :limite",
        'delete' => "DELETE FROM pedidos WHERE created_at < :limite"
    ],
    'carrinho_temporario' => [
        'count' => "SELECT COUNT(*) FROM carrinho_temporario WHERE created_at < :limite",
        'delete' => "DELETE FROM carrinho_temporario WHERE created_at < :limite"
    ],
    'apontamentos_bo' => [
        'count' => "SELECT COUNT(*) FROM apontamentos_bo WHERE created_at < :limite",
        'delete' => "DELETE FROM apontamentos_bo WHERE created_at < :limite"
    ],
    'apontamentos_produtividade' => [
        'count' => "SELECT COUNT(*) FROM apontamentos_produtividade WHERE created_at < :limite",
        'delete' => "DELETE FROM apontamentos_produtividade WHERE created_at < :limite"
    ],
    'inventarios_estoque_historico' => [
        'count' => "SELECT COUNT(*) FROM inventarios_estoque_historico WHERE created_at < :limite",
        'delete' => "DELETE FROM inventarios_estoque_historico WHERE created_at < :limite"
    ],
    'importacoes_csv_log' => [
        'count' => "SELECT COUNT(*) FROM importacoes_csv_log WHERE created_at < :limite",
        'delete' => "DELETE FROM importacoes_csv_log WHERE created_at < :limite"
    ],
    'reservas_gestao_historico' => [
        'count' => "SELECT COUNT(*) FROM reservas_gestao_historico WHERE created_at < :limite",
        'delete' => "DELETE FROM reservas_gestao_historico WHERE created_at < :limite"
    ],
    'baixas_administrativas' => [
        'count' => "SELECT COUNT(*) FROM baixas_administrativas WHERE created_at < :limite",
        'delete' => "DELETE FROM baixas_administrativas WHERE created_at < :limite"
    ],
    'logs_sistema' => [
        'count' => "SELECT COUNT(*) FROM logs_sistema WHERE created_at < :limite",
        'delete' => "DELETE FROM logs_sistema WHERE created_at < :limite"
    ]
];

$totalParaDeletar = 0;
$contagens = [];

echo "--- 1. Levantamento de Registros Anteriores a 27/11/2026 ---\n";
foreach ($tabelas as $nomeTabela => $sql) {
    $stmt = $pdo->prepare($sql['count']);
    $stmt->execute(['limite' => $dataLimite]);
    $qtd = (int)$stmt->fetchColumn();
    $contagens[$nomeTabela] = $qtd;
    $totalParaDeletar += $qtd;
    printf("  %-32s : %5d registros\n", $nomeTabela, $qtd);
}

echo "--------------------------------------------------------------------\n";
echo "Total de registros anteriores a 27/11 a serem removidos: {$totalParaDeletar}\n\n";

if ($totalParaDeletar === 0) {
    echo "Nenhum registro anterior a 27/11/2026 encontrado. A base já está limpa!\n";
    exit(0);
}

if ($dryRun) {
    echo "Modo simulação encerrado. Nenhuma exclusão foi realizada.\n";
    exit(0);
}

// Execução Transacional
echo "--- 2. Executando Exclusão Transacional (BEGIN / COMMIT) ---\n";
$pdo->beginTransaction();

try {
    foreach ($tabelas as $nomeTabela => $sql) {
        if ($contagens[$nomeTabela] > 0) {
            $stmtDel = $pdo->prepare($sql['delete']);
            $stmtDel->execute(['limite' => $dataLimite]);
            $afetados = $stmtDel->rowCount();
            echo "  [OK] Removidos {$afetados} registros de '{$nomeTabela}'\n";
        }
    }

    $pdo->commit();
    echo "\n[SUCESSO] Transação confirmada com sucesso no banco de dados!\n";
} catch (\Throwable $e) {
    $pdo->rollBack();
    echo "\n[ERRO FATAL] Falha durante a exclusão. Transação revertida (ROLLBACK): " . $e->getMessage() . "\n";
    exit(1);
}

// Conferência pós-limpeza
echo "\n--- 3. Conferência Pós-Limpeza (Registros Remanescentes < 27/11) ---\n";
$remanescentesTotal = 0;
foreach ($tabelas as $nomeTabela => $sql) {
    $stmt = $pdo->prepare($sql['count']);
    $stmt->execute(['limite' => $dataLimite]);
    $rem = (int)$stmt->fetchColumn();
    $remanescentesTotal += $rem;
    printf("  %-32s : %5d restantes\n", $nomeTabela, $rem);
}

echo "--------------------------------------------------------------------\n";
if ($remanescentesTotal === 0) {
    echo "Verificação concluída: 100% dos dados anteriores a 27/11 foram expurgados!\n";
} else {
    echo "ATENÇÃO: Ainda restam {$remanescentesTotal} registros!\n";
    exit(1);
}

echo "\nOperação concluída com sucesso.\n";
exit(0);
