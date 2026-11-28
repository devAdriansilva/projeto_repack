<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/EstoqueLojinha.php';
require_once __DIR__ . '/../app/models/Pedido.php';

echo "=======================================================\n";
echo "TESTE AUTOMATIZADO: PRODUTOS DE SABORES MISTOS / SORTIDOS\n";
echo "=======================================================\n\n";

$pdo = Database::getConnection();

// 1. Verifica existência dos produtos mestres
$stmt = $pdo->prepare("SELECT id, codigo, nome FROM produtos WHERE codigo IN ('MIX-REFRI-200', 'MIX-BEATS-269')");
$stmt->execute();
$mestres = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (count($mestres) !== 2) {
    echo "[FALHA] Produtos mestres MIX-REFRI-200 e MIX-BEATS-269 não encontrados.\n";
    exit(1);
}
echo "[PASS] 2 Produtos mestres encontrados no banco de dados.\n";

$mapaMestres = [];
foreach ($mestres as $m) {
    $mapaMestres[$m['codigo']] = (int)$m['id'];
}

// 2. Verifica filhos vinculados ao MIX-REFRI-200
$stmt = $pdo->prepare("SELECT COUNT(*) FROM produtos WHERE produto_pai_id = :pai_id AND deleted_at IS NULL");
$stmt->execute(['pai_id' => $mapaMestres['MIX-REFRI-200']]);
$totalFilhosRefri = (int)$stmt->fetchColumn();

if ($totalFilhosRefri < 5) {
    echo "[FALHA] Quantidade inesperada de filhos para MIX-REFRI-200: {$totalFilhosRefri}\n";
    exit(1);
}
echo "[PASS] {$totalFilhosRefri} sabores vinculados a MIX-REFRI-200 (Caçulinha).\n";

// 3. Verifica filhos vinculados ao MIX-BEATS-269
$stmt = $pdo->prepare("SELECT COUNT(*) FROM produtos WHERE produto_pai_id = :pai_id AND deleted_at IS NULL");
$stmt->execute(['pai_id' => $mapaMestres['MIX-BEATS-269']]);
$totalFilhosBeats = (int)$stmt->fetchColumn();

if ($totalFilhosBeats < 5) {
    echo "[FALHA] Quantidade inesperada de filhos para MIX-BEATS-269: {$totalFilhosBeats}\n";
    exit(1);
}
echo "[PASS] {$totalFilhosBeats} sabores vinculados a MIX-BEATS-269 (Skol Beats).\n";

// 4. Verifica se listarProdutosVitrine exclui os filhos e inclui total_variacoes para os pais
// Adiciona temporariamente 10 unidades de estoque para o teste de vitrine se zerado
$pdo->prepare("UPDATE estoque_lojinha SET quantidade_total = 10 WHERE produto_id = :id")->execute(['id' => $mapaMestres['MIX-REFRI-200']]);

$loteId = (int)$pdo->query("SELECT id FROM lotes_venda WHERE deleted_at IS NULL LIMIT 1")->fetchColumn();
$usuarioId = (int)$pdo->query("SELECT id FROM usuarios WHERE deleted_at IS NULL LIMIT 1")->fetchColumn();

$vitrine = EstoqueLojinha::listarProdutosVitrine($loteId, $usuarioId, true);
$mestreNaVitrine = null;
$filhoNaVitrine = false;

foreach ($vitrine as $p) {
    if ($p['codigo'] === 'MIX-REFRI-200') {
        $mestreNaVitrine = $p;
    }
    // Garante que nenhum sabor filho vaze na vitrine
    if (in_array((string)$p['codigo'], ['18152', '19321', '18266', '4293', '18267', '18268'], true)) {
        $filhoNaVitrine = true;
    }
}

if (!$mestreNaVitrine) {
    echo "[FALHA] Produto mestre MIX-REFRI-200 não apareceu na vitrine.\n";
    exit(1);
}
echo "[PASS] Produto mestre MIX-REFRI-200 listado com sucesso na vitrine.\n";

if ($filhoNaVitrine) {
    echo "[FALHA] Sabores filhos vazaram na vitrine principal.\n";
    exit(1);
}
echo "[PASS] Sabores filhos devidamente isolados da vitrine pública.\n";

if (empty($mestreNaVitrine['total_variacoes']) || (int)$mestreNaVitrine['total_variacoes'] < 5) {
    echo "[FALHA] Campo total_variacoes não preenchido corretamente: " . ($mestreNaVitrine['total_variacoes'] ?? 'vazio') . "\n";
    exit(1);
}
echo "[PASS] total_variacoes ({$mestreNaVitrine['total_variacoes']}) informado para acionamento do badge 🎲 Sabores Sortidos.\n";

echo "\nTODOS OS TESTES DE PRODUTOS SORTIDOS PASSARAM COM SUCESSO!\n";
exit(0);
