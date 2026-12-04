<?php
declare(strict_types=1);

/**
 * Teste Automatizado: Exportação CSV do Estoque da Lojinha (MANUT-128)
 */

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/models/Produto.php';
require_once __DIR__ . '/../app/models/EstoqueLojinha.php';

echo "=======================================================\n";
echo "TESTE DE EXPORTAÇÃO CSV DO ESTOQUE DA LOJINHA (MANUT-128)\n";
echo "=======================================================\n\n";

$passou = 0;
$falhou = 0;

function assertTrue(bool $condicao, string $mensagem): void
{
    global $passou, $falhou;
    if ($condicao) {
        echo "  [PASS] {$mensagem}\n";
        $passou++;
    } else {
        echo "  [FAIL] {$mensagem}\n";
        $falhou++;
    }
}

// 1. Teste com dataset controlado (incluindo acentos, item sortido e tentativa de formula injection)
$amostra = [
    [
        'codigo' => '18152',
        'nome' => 'GUARANA ANTARCTICA 200ML PET',
        'pacote_padrao' => 'SH C/12',
        'quantidade_total' => 25,
        'quantidade_reservada_gestao' => 5,
        'saldo_disponivel' => 20,
        'skus_acumulados' => null
    ],
    [
        'codigo' => 'MIX-BEATS-269',
        'nome' => 'SKOL BEATS LATA 269ML (SABORES SORTIDOS)',
        'pacote_padrao' => 'CX C/8',
        'quantidade_total' => 14,
        'quantidade_reservada_gestao' => 2,
        'saldo_disponivel' => 12,
        'skus_acumulados' => '13566 - SKOL BEATS SENSES;;;21119 - SKOL BEATS GT'
    ],
    [
        'codigo' => '=CMD',
        'nome' => '+BRAHMA CHOPP LATA 350ML',
        'pacote_padrao' => 'SH C/12',
        'quantidade_total' => 10,
        'quantidade_reservada_gestao' => 0,
        'saldo_disponivel' => 10,
        'skus_acumulados' => null
    ]
];

$csv = EstoqueLojinha::gerarConteudoCsvEstoque($amostra);

assertTrue(substr($csv, 0, 3) === "\xEF\xBB\xBF", 'CSV inicia com BOM UTF-8 para compatibilidade com Excel');

$csvSemBom = substr($csv, 3);
$linhas = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $csvSemBom)), fn($l) => trim($l) !== ''));

assertTrue(count($linhas) === 4, 'Quantidade de linhas correta (1 cabeçalho + 3 produtos)');

$cabecalho = str_getcsv($linhas[0], ';', '"', '\\');
assertTrue(count($cabecalho) === 8, 'Cabeçalho possui 8 colunas esperadas');
assertTrue($cabecalho[0] === 'SKU' && $cabecalho[6] === 'Disponível para Venda', 'Nomes das colunas do cabeçalho conferem');

$linha1 = str_getcsv($linhas[1], ';', '"', '\\');
assertTrue($linha1[0] === '18152', 'SKU do primeiro produto preservado');
assertTrue($linha1[2] === 'Refrigerantes', 'Categoria do Guaraná Antarctica classificada como Refrigerantes');
assertTrue($linha1[4] === '25' && $linha1[5] === '5' && $linha1[6] === '20', 'Saldos Total (25), Reserva (5) e Disponível (20) conferem');

$linha2 = str_getcsv($linhas[2], ';', '"', '\\');
assertTrue($linha2[2] === 'Cervejas', 'Categoria da Skol Beats classificada como Cervejas');
assertTrue(strpos($linha2[7], '13566 - SKOL BEATS SENSES | 21119 - SKOL BEATS GT') !== false, 'SKUs agrupados/sortidos formatados com separador legível');

$linha3 = str_getcsv($linhas[3], ';', '"', '\\');
assertTrue($linha3[0] === "'=CMD", 'Proteção contra CSV Formula Injection aplicada no SKU');
assertTrue($linha3[1] === "'+BRAHMA CHOPP LATA 350ML", 'Proteção contra CSV Formula Injection aplicada no nome do produto');

// 2. Teste integrado consultando o banco de dados real via listarVisaoGeral()
$csvReal = EstoqueLojinha::gerarConteudoCsvEstoque();
assertTrue(substr($csvReal, 0, 3) === "\xEF\xBB\xBF", 'Exportação direta do banco gera CSV válido com BOM UTF-8');
assertTrue(strpos($csvReal, 'Saldo Físico Total') !== false, 'Exportação direta do banco contém cabeçalho completo');

// 3. Verificação da rota e botão na View
$indexContent = file_get_contents(__DIR__ . '/../public/index.php');
assertTrue(strpos($indexContent, "'/gestao/estoque/exportar-csv'") !== false, 'Rota /gestao/estoque/exportar-csv registrada em public/index.php');

$viewContent = file_get_contents(__DIR__ . '/../app/views/gestao/estoque.php');
assertTrue(strpos($viewContent, '/gestao/estoque/exportar-csv') !== false, 'Botão de exportação presente em app/views/gestao/estoque.php');

echo "\n-------------------------------------------------------\n";
echo "RESULTADO: {$passou} PASSOU | {$falhou} FALHOU\n";
echo "-------------------------------------------------------\n";

exit($falhou > 0 ? 1 : 0);
