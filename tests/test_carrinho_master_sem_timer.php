<?php
declare(strict_types=1);

/**
 * Projeto Repack - Teste Automatizado de Isenção de Timer e Expiração para Usuário Master
 */

if (php_sapi_name() !== 'cli') {
    die("Acesso negado. Apenas CLI.\n");
}

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/Usuario.php';
require_once __DIR__ . '/../app/models/Produto.php';
require_once __DIR__ . '/../app/models/LoteVenda.php';
require_once __DIR__ . '/../app/models/EstoqueLojinha.php';
require_once __DIR__ . '/../app/models/Pedido.php';

echo "===============================================================\n";
echo " TESTE AUTOMATIZADO: CARRINHO MASTER SEM CRONÔMETRO / EXPIRAÇÃO \n";
echo "===============================================================\n\n";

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

$pdo = Database::getConnection();

// 1. Identifica ou prepara usuário Master e usuário Comum
$stmtMaster = $pdo->query("SELECT id, nome, tipo_acesso_lojinha FROM usuarios WHERE tipo_acesso_lojinha = 'master' AND ativo = 1 LIMIT 1");
$userMaster = $stmtMaster->fetch(PDO::FETCH_ASSOC);

if (!$userMaster) {
    // Busca gestor e garante tipo_acesso_lojinha = 'master'
    $stmtGestor = $pdo->query("SELECT id FROM usuarios WHERE perfil = 'gestao' LIMIT 1");
    $idGestor = (int)$stmtGestor->fetchColumn();
    $pdo->prepare("UPDATE usuarios SET tipo_acesso_lojinha = 'master' WHERE id = :id")->execute(['id' => $idGestor]);
    $userMaster = ['id' => $idGestor, 'nome' => 'Gestora Teste', 'tipo_acesso_lojinha' => 'master'];
}

$stmtComum = $pdo->query("SELECT id, nome, tipo_acesso_lojinha FROM usuarios WHERE (tipo_acesso_lojinha = 'comum' OR tipo_acesso_lojinha IS NULL) AND perfil = 'operador' AND ativo = 1 LIMIT 1");
$userComum = $stmtComum->fetch(PDO::FETCH_ASSOC);

// Identifica lote ativo ou cria/utiliza lote teste
$stmtLote = $pdo->query("SELECT id, tempo_carrinho_minutos FROM lotes_venda WHERE status = 'aberto' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
$lote = $stmtLote->fetch(PDO::FETCH_ASSOC);
if (!$lote) {
    $stmtAnyLote = $pdo->query("SELECT id, tempo_carrinho_minutos FROM lotes_venda WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 1");
    $lote = $stmtAnyLote->fetch(PDO::FETCH_ASSOC);
}
$loteId = (int)$lote['id'];

// Produto com estoque
$stmtProd = $pdo->query("SELECT p.id FROM produtos p JOIN estoque_lojinha el ON el.produto_id = p.id WHERE el.quantidade_total > 5 AND p.deleted_at IS NULL LIMIT 1");
$prodId = (int)$stmtProd->fetchColumn();

echo "--- 1. Teste de Adição ao Carrinho para Usuário Master ---\n";
// Limpa carrinho prévio de teste do Master
$pdo->prepare("DELETE FROM carrinho_temporario WHERE usuario_id = :uid")->execute(['uid' => $userMaster['id']]);

$resMaster = Pedido::adicionarAoCarrinho($loteId, (int)$userMaster['id'], $prodId, 2, 'sess_master_test');
$carrinhoIdMaster = (int)$resMaster['carrinho_id'];
assertTrue($carrinhoIdMaster > 0, "Item adicionado ao carrinho do Master com ID {$carrinhoIdMaster}", $passou, $falhou);

// Verifica expiração no banco
$stmtCtMaster = $pdo->prepare("SELECT expiracao_em, TIMESTAMPDIFF(DAY, NOW(), expiracao_em) AS dias_restantes FROM carrinho_temporario WHERE id = :id");
$stmtCtMaster->execute(['id' => $carrinhoIdMaster]);
$rowCtMaster = $stmtCtMaster->fetch(PDO::FETCH_ASSOC);

assertTrue((int)$rowCtMaster['dias_restantes'] >= 30, "Expiração do Master configurada a longo prazo (> 30 dias: " . $rowCtMaster['dias_restantes'] . " dias)", $passou, $falhou);

echo "\n--- 2. Teste de Isenção na Rotina de Limpeza Automática ---\n";
// Simula artificialmente que o carrinho do Master expirou no passado
$pdo->prepare("UPDATE carrinho_temporario SET expiracao_em = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = :id")->execute(['id' => $carrinhoIdMaster]);

// Executa a limpeza
Pedido::limparCarrinhosExpirados();

// Confere se o item do Master foi PRESERVADO
$stmtCheckPreservado = $pdo->prepare("SELECT COUNT(*) FROM carrinho_temporario WHERE id = :id");
$stmtCheckPreservado->execute(['id' => $carrinhoIdMaster]);
assertEqual(1, (int)$stmtCheckPreservado->fetchColumn(), "Carrinho do Master foi PRESERVADO pela rotina de limpeza mesmo com data retroativa", $passou, $falhou);

echo "\n--- 3. Teste de Listagem e Resumo para Master ---\n";
$itensMaster = Pedido::listarCarrinho($loteId, (int)$userMaster['id']);
assertEqual(1, count($itensMaster), "listarCarrinho retornou o item preservado do Master", $passou, $falhou);

$resumoMaster = Pedido::obterResumoComprador($loteId, (int)$userMaster['id']);
assertEqual(0, $resumoMaster['segundos_restantes'], "segundos_restantes é 0 para Master (sem timer ativo)", $passou, $falhou);
assertEqual('master', $resumoMaster['tipo_acesso'], "tipo_acesso é 'master'", $passou, $falhou);

echo "\n--- 4. Teste de Contraste com Usuário Comum (Com Expiração Ativa) ---\n";
if ($userComum) {
    $pdo->prepare("DELETE FROM carrinho_temporario WHERE usuario_id = :uid")->execute(['uid' => $userComum['id']]);
    $resComum = Pedido::adicionarAoCarrinho($loteId, (int)$userComum['id'], $prodId, 1, 'sess_comum_test');
    $carrinhoIdComum = (int)$resComum['carrinho_id'];
    
    // Simula expiração retroativa para usuário comum
    $pdo->prepare("UPDATE carrinho_temporario SET expiracao_em = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE id = :id")->execute(['id' => $carrinhoIdComum]);
    
    // Executa a limpeza
    Pedido::limparCarrinhosExpirados();
    
    $stmtCheckRemovido = $pdo->prepare("SELECT COUNT(*) FROM carrinho_temporario WHERE id = :id");
    $stmtCheckRemovido->execute(['id' => $carrinhoIdComum]);
    assertEqual(0, (int)$stmtCheckRemovido->fetchColumn(), "Carrinho do usuário Comum foi devidamente EXPIRADO e removido", $passou, $falhou);
}

// Limpeza de testes
$pdo->prepare("DELETE FROM carrinho_temporario WHERE id = :id")->execute(['id' => $carrinhoIdMaster]);

echo "\n===============================================================\n";
echo " RESULTADO: {$passou} PASSOU | {$falhou} FALHOU\n";
echo "===============================================================\n";

if ($falhou > 0) {
    exit(1);
}
exit(0);
