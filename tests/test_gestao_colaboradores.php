<?php
declare(strict_types=1);

/**
 * Projeto Repack - Teste Automatizado da Gestão de Colaboradores e Ações em Lote
 * Baseado estritamente em docs/FSD.md e AGENTS.md
 */

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/Usuario.php';

echo "=== INICIANDO TESTES DA GESTÃO DE COLABORADORES E SETORES ===\n\n";

$sucessos = 0;
$falhas = 0;

function assertTest(bool $condicao, string $descricao): void {
    global $sucessos, $falhas;
    if ($condicao) {
        echo "  [PASS] {$descricao}\n";
        $sucessos++;
    } else {
        echo "  [FAIL] {$descricao}\n";
        $falhas++;
    }
}

$pdo = Database::getConnection();

// [1] Teste de listagem de setores
echo "[1] Testando Listagem Completa de Setores Corporativos...\n";
$setores = Usuario::listarTodosSetores();
assertTest(is_array($setores) && count($setores) >= 5, "Lista de setores unificada retornada com " . count($setores) . " setores");
assertTest(in_array('Repack', $setores), "Setor 'Repack' presente na lista");
assertTest(in_array('Armazém', $setores), "Setor 'Armazém' presente na lista");

// [2] Teste de criação de novo colaborador
echo "\n[2] Testando Criação de Novo Colaborador...\n";
$matriculaTeste1 = 'TESTE_' . time() . '_A';
$dadosNovo = [
    'matricula' => $matriculaTeste1,
    'nome' => 'Colaborador Teste Automatizado 1',
    'setor' => 'Logística',
    'perfil' => 'colaborador',
    'tipo_acesso_lojinha' => 'comum',
    'ativo' => 1
];

$idNovo1 = Usuario::salvar($dadosNovo);
assertTest($idNovo1 > 0, "Novo colaborador cadastrado com sucesso (ID: {$idNovo1})");

$uCriado = Usuario::buscarPorId($idNovo1);
assertTest($uCriado !== null, "Colaborador localizado no banco após cadastro");
assertTest($uCriado['matricula'] === $matriculaTeste1, "Matrícula gravada em maiúsculas: {$matriculaTeste1}");
assertTest($uCriado['setor'] === 'Logística', "Setor inicial 'Logística' gravado com sucesso");

// [3] Teste de prevenção de matrícula duplicada
echo "\n[3] Testando Prevenção contra Matrícula Duplicada...\n";
$duplicadaBloqueada = false;
try {
    Usuario::salvar([
        'matricula' => $matriculaTeste1,
        'nome' => 'Tentativa Duplicada',
        'setor' => 'Repack',
        'perfil' => 'colaborador'
    ]);
} catch (\InvalidArgumentException $e) {
    $duplicadaBloqueada = true;
}
assertTest($duplicadaBloqueada, "Tentativa de cadastrar colaborador com mesma matrícula bloqueada");

// [4] Teste de edição de informações e alteração individual de setor
echo "\n[4] Testando Edição de Colaborador e Alteração de Setor...\n";
$dadosEdicao = [
    'id' => $idNovo1,
    'matricula' => $matriculaTeste1,
    'nome' => 'Colaborador Teste Alterado',
    'setor' => 'Repack',
    'perfil' => 'operador',
    'tipo_acesso_lojinha' => 'master',
    'ativo' => 1
];

$idAtualizado = Usuario::salvar($dadosEdicao);
assertTest($idAtualizado === $idNovo1, "Colaborador editado com sucesso");

$uAlterado = Usuario::buscarPorId($idNovo1);
assertTest($uAlterado['nome'] === 'Colaborador Teste Alterado', "Nome atualizado com sucesso");
assertTest($uAlterado['setor'] === 'Repack', "Setor alterado para 'Repack' com sucesso");
assertTest($uAlterado['perfil'] === 'operador', "Perfil promovido para 'operador'");
assertTest($uAlterado['tipo_acesso_lojinha'] === 'master', "Acesso à Lojinha configurado como 'master'");

// [5] Teste de transferência em lote (Mover múltiplos colaboradores de setor)
echo "\n[5] Testando Transferência de Setor em Lote...\n";
$matriculaTeste2 = 'TESTE_' . time() . '_B';
$idNovo2 = Usuario::salvar([
    'matricula' => $matriculaTeste2,
    'nome' => 'Colaborador Teste Automatizado 2',
    'setor' => 'Armazém',
    'perfil' => 'colaborador'
]);

assertTest($idNovo2 > 0, "Segundo colaborador de teste cadastrado (ID: {$idNovo2})");

$totalMovidos = Usuario::moverSetorEmLote([$idNovo1, $idNovo2], 'Qualidade');
assertTest($totalMovidos === 2, "2 colaboradores transferidos em lote com sucesso");

$u1PosLote = Usuario::buscarPorId($idNovo1);
$u2PosLote = Usuario::buscarPorId($idNovo2);
assertTest($u1PosLote['setor'] === 'Qualidade', "Colaborador 1 agora pertence ao setor 'Qualidade'");
assertTest($u2PosLote['setor'] === 'Qualidade', "Colaborador 2 agora pertence ao setor 'Qualidade'");

// Limpeza dos registros de teste
$pdo->exec("DELETE FROM usuarios WHERE id IN ({$idNovo1}, {$idNovo2})");

echo "\n============================================\n";
echo "RESULTADO DOS TESTES DE GESTÃO DE COLABORADORES:\n";
echo "Sucessos: {$sucessos} | Falhas: {$falhas}\n";
echo "============================================\n";

if ($falhas > 0) {
    exit(1);
}
