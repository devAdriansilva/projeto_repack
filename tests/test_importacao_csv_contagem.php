<?php
declare(strict_types=1);

/**
 * Projeto Repack - Teste Automatizado de Importação de CSV de Contagem / Balanço de Estoque
 * Valida o fluxo de parsing, modo 1 cx = 1 un, resolução de acumulador e zeramento prévio
 */

if (php_sapi_name() !== 'cli') {
    die("Acesso negado. Apenas CLI.");
}

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/Usuario.php';
require_once __DIR__ . '/../app/models/Produto.php';
require_once __DIR__ . '/../app/models/EstoqueLojinha.php';
require_once __DIR__ . '/../app/models/LogSistema.php';

echo "=======================================================\n";
echo " TESTE AUTOMATIZADO: IMPORTAÇÃO CSV DE CONTAGEM ESTOQUE \n";
echo "=======================================================\n\n";

$passou = 0;
$falhou = 0;

function assertEqual($esperado, $atual, string $descricao, &$passou, &$falhou) {
    if ($esperado === $atual) {
        echo "  [PASS] {$descricao}\n";
        $passou++;
    } else {
        echo "  [FAIL] {$descricao} | Esperado: " . json_encode($esperado) . " | Obtido: " . json_encode($atual) . "\n";
        $falhou++;
    }
}

function assertTrue($condicao, string $descricao, &$passou, &$falhou) {
    assertEqual(true, (bool)$condicao, $descricao, $passou, $falhou);
}

// 1. Amostra fornecida pelo usuário
$csvUsuario = <<<CSV
Data_Hora;Setor;SKU;Descricao;Qtd_Caixas;Qtd_Avulsas;Codigo_Barras
"2026-11-27T11:23:22.869Z";"Repack (Lojinha )";"9068";"SKOL LATA 350ML SH C/12 NPAL";1;0;""
"2026-11-27T11:23:39.572Z";"Repack (Lojinha )";"9069";"BRAHMA CHOPP LATA 350ML SH C/12 NPAL";1;0;""
CSV;

echo "--- 1. Teste de Prévia com Modo 1 Caixa = 1 Unidade (Ajuste Ativo) ---\n";
$previa1 = EstoqueLojinha::analisarPreviaCsvContagem($csvUsuario, true);

assertTrue($previa1['status'] === 'success', "Status da prévia é 'success'", $passou, $falhou);
assertEqual(2, count($previa1['itens']), "Retornou 2 produtos reconhecidos", $passou, $falhou);
assertEqual(2, $previa1['resumo']['total_unidades'], "Total de unidades é 2 (1 + 1)", $passou, $falhou);
assertEqual(0, count($previa1['desconhecidos']), "Zero SKUs desconhecidos", $passou, $falhou);

$skus = array_column($previa1['itens'], 'sku');
assertTrue(in_array('9068', $skus, true), "SKU 9068 (Skol) reconhecido", $passou, $falhou);
assertTrue(in_array('9069', $skus, true), "SKU 9069 (Brahma) reconhecido", $passou, $falhou);

echo "\n--- 2. Teste de Prévia com Modo Fator Físico de Pacote (Futuro) ---\n";
$previa2 = EstoqueLojinha::analisarPreviaCsvContagem($csvUsuario, false);
assertTrue($previa2['resumo']['total_unidades'] >= 24, "Total de unidades no modo fator >= 24 (12 + 12)", $passou, $falhou);

echo "\n--- 3. Teste com SKU Desconhecido e Linhas Repetidas ---\n";
$csvComDesconhecido = <<<CSV
Data_Hora;Setor;SKU;Descricao;Qtd_Caixas;Qtd_Avulsas;Codigo_Barras
"2026-11-27T11:23:22.869Z";"Repack";"9068";"SKOL LATA 350ML";2;3;""
"2026-11-27T11:24:00.000Z";"Repack";"9068";"SKOL LATA 350ML";1;2;""
"2026-11-27T11:25:00.000Z";"Repack";"SKU_INEXISTENTE_999";"PRODUTO FANTASMA";5;0;""
CSV;

$previa3 = EstoqueLojinha::analisarPreviaCsvContagem($csvComDesconhecido, true);
assertEqual(1, count($previa3['itens']), "Apenas 1 produto reconhecido (agrupado)", $passou, $falhou);
assertEqual(8, $previa3['itens'][0]['unidades_calculadas'], "Soma de 9068: (2 cx + 3 av) + (1 cx + 2 av) = 8 un", $passou, $falhou);
assertEqual(1, count($previa3['desconhecidos']), "1 SKU desconhecido capturado", $passou, $falhou);
assertEqual('SKU_INEXISTENTE_999', $previa3['desconhecidos'][0]['sku'], "Código do SKU desconhecido correto", $passou, $falhou);

echo "\n--- 4. Teste de Importação Definitiva com Zeramento Prévio (Transacional) ---\n";
$pdo = Database::getConnection();

// Garante usuário gestor para auditoria
$stmtUser = $pdo->query("SELECT id FROM usuarios WHERE perfil = 'gestor' LIMIT 1");
$gestor = $stmtUser->fetch(PDO::FETCH_ASSOC);
$gestorId = $gestor ? (int)$gestor['id'] : 1;

// Define saldo artificial em um terceiro produto para verificar se ele será zerado
$stmtProdExtra = $pdo->query("SELECT id, codigo FROM produtos WHERE codigo NOT IN ('9068', '9069') AND deleted_at IS NULL LIMIT 1");
$prodExtra = $stmtProdExtra->fetch(PDO::FETCH_ASSOC);

if ($prodExtra) {
    $pdo->prepare("INSERT INTO estoque_lojinha (produto_id, quantidade_total, updated_at) VALUES (:pid, 50, NOW()) ON DUPLICATE KEY UPDATE quantidade_total = 50")->execute(['pid' => $prodExtra['id']]);
}

$resultadoImport = EstoqueLojinha::processarImportacaoContagemCsv(
    $csvUsuario,
    $gestorId,
    true, // Zerar antes
    true, // 1 cx = 1 un
    'teste_contagem_unitario.csv'
);

assertTrue($resultadoImport['status'] === 'success', "Importação concluída com sucesso", $passou, $falhou);
assertEqual(2, $resultadoImport['total_produtos'], "2 produtos importados", $passou, $falhou);
assertEqual(2, $resultadoImport['total_unidades'], "2 unidades no total", $passou, $falhou);

// Verifica saldos no banco de dados
$stmtSaldo9068 = $pdo->prepare("SELECT el.quantidade_total FROM estoque_lojinha el JOIN produtos p ON p.id = el.produto_id WHERE p.codigo = '9068'");
$stmtSaldo9068->execute();
$saldo9068 = (int)$stmtSaldo9068->fetchColumn();
assertEqual(1, $saldo9068, "Saldo do SKU 9068 atualizado para 1 un", $passou, $falhou);

$stmtSaldo9069 = $pdo->prepare("SELECT el.quantidade_total FROM estoque_lojinha el JOIN produtos p ON p.id = el.produto_id WHERE p.codigo = '9069'");
$stmtSaldo9069->execute();
$saldo9069 = (int)$stmtSaldo9069->fetchColumn();
assertEqual(1, $saldo9069, "Saldo do SKU 9069 atualizado para 1 un", $passou, $falhou);

if ($prodExtra) {
    $stmtSaldoExtra = $pdo->prepare("SELECT quantidade_total FROM estoque_lojinha WHERE produto_id = :pid");
    $stmtSaldoExtra->execute(['pid' => $prodExtra['id']]);
    $saldoExtra = (int)$stmtSaldoExtra->fetchColumn();
    assertEqual(0, $saldoExtra, "Produto extra não presente na contagem foi zerado com sucesso", $passou, $falhou);
}

// Verifica auditoria em inventarios_estoque_historico
$stmtAuditoria = $pdo->prepare("
    SELECT COUNT(*) FROM inventarios_estoque_historico 
    WHERE detalhes_contagem LIKE '%teste_contagem_unitario.csv%'
");
$stmtAuditoria->execute();
$totalAuditados = (int)$stmtAuditoria->fetchColumn();
assertTrue($totalAuditados >= 2, "Auditoria gravada para os produtos importados", $passou, $falhou);

echo "\n=======================================================\n";
echo " RESULTADO: {$passou} PASSOU | {$falhou} FALHOU\n";
echo "=======================================================\n";

if ($falhou > 0) {
    exit(1);
}
exit(0);
