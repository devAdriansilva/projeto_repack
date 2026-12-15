<?php
declare(strict_types=1);

/**
 * Teste Automatizado: Exportação XLSX Padrão Microsoft Forms (Produtividade do Repack)
 * Valida integridade OOXML/ZIP, guia única Sheet1, Table1 (TableStyleMedium2 + autoFilter),
 * largura 20 nas colunas A..M, ordem exata das 13 colunas, datas seriais Excel e horários HH:MM.
 */

require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/helpers/FormsXlsxExporter.php';
require_once __DIR__ . '/../app/helpers/ProdutividadePesoHelper.php';
require_once __DIR__ . '/../app/controllers/ProdutividadeController.php';

echo "=================================================================\n";
echo "TESTE AUTOMATIZADO: EXPORTAÇÃO XLSX PADRÃO FORMS (PRODUTIVIDADE)\n";
echo "=================================================================\n\n";

$passou = 0;
$falhou = 0;

function assertCheck(bool $condicao, string $mensagem): void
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

/**
 * Extrai entradas de um binário ZIP usando ZipArchive (se disponível) ou parser PKZIP nativo.
 *
 * @param string $binarioZip
 * @return array<string, string>
 */
function lerEntradasZip(string $binarioZip): array
{
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($tmp, $binarioZip);
        $zip = new ZipArchive();
        $ok = $zip->open($tmp);
        if ($ok !== true) {
            @unlink($tmp);
            throw new RuntimeException('ZipArchive falhou ao abrir XLSX gerado.');
        }
        $entradas = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nome = $zip->getNameIndex($i);
            $entradas[$nome] = (string)$zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($tmp);
        return $entradas;
    }

    // Parser PKZIP 2.0 leve para ambientes sem extensão php_zip
    $entradas = [];
    $pos = 0;
    $len = strlen($binarioZip);
    while ($pos + 30 <= $len) {
        $sig = unpack('V', substr($binarioZip, $pos, 4))[1];
        if ($sig !== 0x04034b50) {
            break;
        }
        $hdr = unpack('vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcomp/Vuncomp/vnamelen/vextralen', substr($binarioZip, $pos + 4, 26));
        $nome = substr($binarioZip, $pos + 30, $hdr['namelen']);
        $dataStart = $pos + 30 + $hdr['namelen'] + $hdr['extralen'];
        $compData = substr($binarioZip, $dataStart, $hdr['comp']);
        $conteudo = ($hdr['method'] === 8) ? (string)gzinflate($compData) : $compData;
        if ((crc32($conteudo) & 0xFFFFFFFF) !== ($hdr['crc'] & 0xFFFFFFFF)) {
            throw new RuntimeException("CRC32 inválido para entrada ZIP: {$nome}");
        }
        $entradas[$nome] = $conteudo;
        $pos = $dataStart + $hdr['comp'];
    }
    return $entradas;
}

// -----------------------------------------------------------------
// 1. Testes de conversão de data/hora serial Excel e extração HH:MM
// -----------------------------------------------------------------
echo "[1] Validando conversões de data/hora Excel e HH:MM...\n";

// 2026-11-26 00:00:00 => serial inteiro exato 46352 (época 1899-12-30)
$serialData = FormsXlsxExporter::converterParaSerialDataExcel('2026-11-26 14:30:00');
assertCheck($serialData === 46352, "Data 2026-11-26 14:30:00 convertida para serial inteiro 46352 (obtido: {$serialData})");

// 2026-11-26 12:00:00 => 46352.5
$serialMeioDia = FormsXlsxExporter::converterParaSerialDataHoraExcel('2026-11-26 12:00:00');
assertCheck($serialMeioDia !== null && abs($serialMeioDia - 46352.5) < 0.000001, 'Timestamp 2026-11-26 12:00:00 convertido para serial decimal 46352.5');

assertCheck(FormsXlsxExporter::extrairHoraMinuto('2026-11-26 14:30:00') === '14:30', 'Hora inicial extraída como 14:30');
assertCheck(FormsXlsxExporter::extrairHoraMinuto('2026-11-26 16:45:59') === '16:45', 'Hora final extraída como 16:45');

// -----------------------------------------------------------------
// 2. Geração de XLSX com registros realistas (3 linhas)
// -----------------------------------------------------------------
echo "\n[2] Validando estrutura OOXML completa com 3 registros...\n";

$amostra = [
    [
        'id'               => 257,
        'created_at'       => '2026-11-27 07:14:48',
        'updated_at'       => '2026-11-27 07:14:48',
        'data_hora_inicio' => '2026-11-26 14:30:00',
        'data_hora_fim'    => '2026-11-26 16:45:00',
        'operador_nome'    => 'JOSE ADRIANO S SILVA',
        'codigo_produto'   => '38406',
        'pacotes_refeitos' => 64,
    ],
    [
        'id'               => 258,
        'created_at'       => '2026-11-27 07:59:13',
        'updated_at'       => null, // testa fallback para created_at
        'data_hora_inicio' => '2026-11-27 07:20:00',
        'data_hora_fim'    => '2026-11-27 08:00:00',
        'operador_nome'    => 'JOSE ADRIANO S SILVA',
        'codigo_produto'   => '9068',
        'pacotes_refeitos' => 20,
    ],
    [
        'id'               => 301,
        'created_at'       => '2026-12-01 12:00:41',
        'updated_at'       => '2026-12-01 12:05:00',
        'data_hora_inicio' => '2026-12-01 10:45:00',
        'data_hora_fim'    => '2026-12-01 11:55:00',
        'operador_nome'    => 'PEDRO CRUZ & CIA',
        'codigo_produto'   => 'MIX-REFRI-200',
        'pacotes_refeitos' => 5,
        'origem'           => 'Devolução',
    ],
];

$binario = FormsXlsxExporter::gerarBinarioXlsx($amostra);
assertCheck(substr($binario, 0, 2) === 'PK', 'Binário gerado possui assinatura PKZIP válida');

$entradas = lerEntradasZip($binario);
$arquivosEsperados = [
    '[Content_Types].xml',
    '_rels/.rels',
    'xl/workbook.xml',
    'xl/_rels/workbook.xml.rels',
    'xl/styles.xml',
    'xl/worksheets/sheet1.xml',
    'xl/worksheets/_rels/sheet1.xml.rels',
    'xl/tables/table1.xml',
];

foreach ($arquivosEsperados as $arq) {
    assertCheck(isset($entradas[$arq]), "Entrada OOXML presente: {$arq}");
}
assertCheck(count($entradas) === 8, 'Exatamente 8 partes XML internas (sem sharedStrings, gráficos ou guias extras)');

// Valida xl/workbook.xml
$wbXml = simplexml_load_string($entradas['xl/workbook.xml']);
assertCheck($wbXml !== false, 'xl/workbook.xml é XML bem-formado');
$sheets = $wbXml->sheets->sheet;
assertCheck(count($sheets) === 1 && (string)$sheets[0]['name'] === 'Sheet1', 'Workbook contém exclusivamente 1 guia chamada Sheet1');

// Valida xl/styles.xml
$stylesXml = simplexml_load_string($entradas['xl/styles.xml']);
assertCheck($stylesXml !== false, 'xl/styles.xml é XML bem-formado');
assertCheck(
    strpos($entradas['xl/styles.xml'], 'formatCode="m/d/yy h:mm:ss"') !== false
    && strpos($entradas['xl/styles.xml'], 'formatCode="m/d/yyyy"') !== false,
    'Estilos de data/hora m/d/yy h:mm:ss e data m/d/yyyy presentes em xl/styles.xml'
);

// Valida xl/tables/table1.xml
$tableXml = simplexml_load_string($entradas['xl/tables/table1.xml']);
assertCheck($tableXml !== false, 'xl/tables/table1.xml é XML bem-formado');
assertCheck((string)$tableXml['name'] === 'Table1', 'Tabela oficial nomeada como Table1');
assertCheck((string)$tableXml['ref'] === 'A1:M4', 'Intervalo da Table1 configurado como A1:M4 (N+1 = 4)');
assertCheck((string)$tableXml->autoFilter['ref'] === 'A1:M4', 'autoFilter da Table1 configurado como A1:M4');
assertCheck((string)$tableXml->tableStyleInfo['name'] === 'TableStyleMedium2', 'Estilo oficial da tabela é TableStyleMedium2');

$colunasTabela = [];
foreach ($tableXml->tableColumns->tableColumn as $tc) {
    $colunasTabela[] = (string)$tc['name'];
}
assertCheck($colunasTabela === FormsXlsxExporter::HEADERS, 'Ordem e grafia exatas das 13 colunas na Table1 (incluindo "Nome " na coluna H)');

// Valida xl/worksheets/sheet1.xml
$sheetXml = simplexml_load_string($entradas['xl/worksheets/sheet1.xml']);
assertCheck($sheetXml !== false, 'xl/worksheets/sheet1.xml é XML bem-formado');
assertCheck((string)$sheetXml->cols->col['min'] === '1' && (string)$sheetXml->cols->col['max'] === '13' && (string)$sheetXml->cols->col['width'] === '20', 'Largura padrão 20 aplicada nas colunas A (1) até M (13)');
assertCheck(strpos($entradas['xl/worksheets/sheet1.xml'], '<t xml:space="preserve">Nome </t>') !== false, 'Cabeçalho H1 preserva o espaço final ("Nome ") via xml:space="preserve"');

// Mapeia células da linha 2 (primeiro registro) e linha 4 (terceiro registro)
$mapaCelulas = [];
foreach ($sheetXml->sheetData->row as $rowXml) {
    foreach ($rowXml->c as $c) {
        $ref = (string)$c['r'];
        $tipo = (string)$c['t'];
        $estilo = (string)$c['s'];
        $valor = ($tipo === 'inlineStr') ? (string)$c->is->t : (string)$c->v;
        $mapaCelulas[$ref] = ['t' => $tipo, 's' => $estilo, 'v' => $valor];
    }
}

assertCheck(($mapaCelulas['A2']['v'] ?? null) === '1' && ($mapaCelulas['A4']['v'] ?? null) === '3', 'Coluna A possui IDs sequenciais 1..3 (não os IDs 257/301 do banco)');
assertCheck(isset($mapaCelulas['B2']) && $mapaCelulas['B2']['s'] === '1' && strpos($mapaCelulas['B2']['v'], '.') !== false, 'Coluna B (Hora de início) usa serial decimal com estilo s=1');
assertCheck(isset($mapaCelulas['C3']) && $mapaCelulas['C3']['v'] === $mapaCelulas['B3']['v'], 'Coluna C usa fallback para created_at quando updated_at é nulo');
assertCheck(($mapaCelulas['D2']['v'] ?? null) === 'anonymous', 'Coluna D (Email) preenchida com "anonymous"');
assertCheck(!isset($mapaCelulas['E2']) && !isset($mapaCelulas['F2']), 'Colunas E (Nome) e F (Hora da última modificação) permanecem vazias');
assertCheck(($mapaCelulas['G2']['v'] ?? null) === '46352' && $mapaCelulas['G2']['s'] === '2', 'Coluna G (Data) usa serial inteiro 46352 com estilo s=2 (m/d/yyyy)');
assertCheck(($mapaCelulas['H2']['v'] ?? null) === 'Adriano Silva', 'Coluna H (Nome ) normaliza JOSE ADRIANO S SILVA para "Adriano Silva"');
assertCheck(($mapaCelulas['H4']['v'] ?? null) === 'Pedro Cruz & Cia', 'Caracteres especiais (&) escapados corretamente e nome formatado com legibilidade');
assertCheck(($mapaCelulas['I2']['v'] ?? null) === '38406' && ($mapaCelulas['I4']['v'] ?? null) === 'MIX-REFRI-200', 'Coluna I (Código do produto) preserva códigos numéricos e alfanuméricos');
assertCheck(($mapaCelulas['J2']['v'] ?? null) === '64' && $mapaCelulas['J2']['t'] === '', 'Coluna J (Quantidade) gravada como número inteiro');
assertCheck(($mapaCelulas['K2']['v'] ?? null) === 'Picking' && ($mapaCelulas['K4']['v'] ?? null) === 'Devolução', 'Coluna K (origem) usa "Picking" por padrão e respeita valor quando informado');
assertCheck(($mapaCelulas['L2']['v'] ?? null) === '14:30' && ($mapaCelulas['M2']['v'] ?? null) === '16:45', 'Colunas L e M respeitam rigorosamente os horários HH:MM de data_hora_inicio e data_hora_fim');

// -----------------------------------------------------------------
// 3. Caso de borda: conjunto vazio (0 registros)
// -----------------------------------------------------------------
echo "\n[3] Validando geração segura para período sem registros...\n";
$binarioVazio = FormsXlsxExporter::gerarBinarioXlsx([]);
$entradasVazio = lerEntradasZip($binarioVazio);
$tableVazioXml = simplexml_load_string($entradasVazio['xl/tables/table1.xml']);
assertCheck((string)$tableVazioXml['ref'] === 'A1:M2', 'Com 0 registros, Table1 usa ref="A1:M2" (evita aviso de reparo no Excel)');

// -----------------------------------------------------------------
// 4. Verificação de integração nas camadas MVC (Model, Controller, Rota e View)
// -----------------------------------------------------------------
echo "\n[4] Validando integração em Model, Controller, Roteador e View...\n";
$modelSrc = (string)file_get_contents(__DIR__ . '/../app/models/ApontamentoProdutividade.php');
assertCheck(
    strpos($modelSrc, 'function listarParaExportacaoForms') !== false
    && strpos($modelSrc, 'ap.deleted_at IS NULL') !== false
    && strpos($modelSrc, 'ap.data_hora_inicio >= :data_inicio') !== false
    && strpos($modelSrc, 'ap.data_hora_inicio <= :data_fim') !== false,
    'ApontamentoProdutividade::listarParaExportacaoForms() implementa filtro por data_hora_inicio e deleted_at IS NULL'
);

$ctrlSrc = (string)file_get_contents(__DIR__ . '/../app/controllers/RelatorioController.php');
assertCheck(strpos($ctrlSrc, 'function exportarProdutividadeXlsx') !== false, 'RelatorioController::exportarProdutividadeXlsx() implementado');

$indexSrc = (string)file_get_contents(__DIR__ . '/../public/index.php');
assertCheck(strpos($indexSrc, "'/gestao/relatorios/exportar-produtividade-xlsx'") !== false, 'Rota /gestao/relatorios/exportar-produtividade-xlsx registrada em public/index.php');

$viewSrc = (string)file_get_contents(__DIR__ . '/../app/views/gestao/relatorios.php');
assertCheck(strpos($viewSrc, '/gestao/relatorios/exportar-produtividade-xlsx') !== false, 'Botão/link de exportação XLSX presente em app/views/gestao/relatorios.php');

// -----------------------------------------------------------------
// 5. Ponderação por Tipo de Produto (3-4 min vs 5-6 min) e Lote Misto
// -----------------------------------------------------------------
echo "\n[5] Validando calibração de pesos (3-4 min vs 5-6 min) e redistribuição temporal...\n";

$pesoCaculinha = ProdutividadePesoHelper::calcularPesoProduto('GUARANA CHP ANTARCTICA PET 200ML SH C/12', 'Cx/Fardo c/ 12 (182 - PET 200ML)');
$pesoLata350   = ProdutividadePesoHelper::calcularPesoProduto('SKOL LATA 350ML SH C/12 NPAL', 'Cx/Fardo c/ 12 (032 - LATA 355)');
$pesoLata473   = ProdutividadePesoHelper::calcularPesoProduto('ORIGINAL LT 473ML CX CARTAO C/12', 'Cx/Fardo c/ 12 (038 - LATA 473)');
$pesoPet1L     = ProdutividadePesoHelper::calcularPesoProduto('GUARANA CHP ANTARCTICA PET 1L CAIXA C/12', 'Cx/Fardo c/ 12 (024 - PET 1)');
$pesoPet2L     = ProdutividadePesoHelper::calcularPesoProduto('GUARANA CHP ANTARCTICA PET 2L CAIXA C/6', 'Cx/Fardo c/ 6 (025 - PET 2)');
$pesoLn24      = ProdutividadePesoHelper::calcularPesoProduto('BUDWEISER OW 330ML CX C/24', 'Unidade');

assertCheck($pesoCaculinha >= 3.0 && $pesoCaculinha <= 3.5, "Caçulinha PET 200ml calibrado em faixa 3-4 min (obtido: {$pesoCaculinha} min)");
assertCheck($pesoLata350 >= 3.0 && $pesoLata350 <= 4.0, "Lata 350ml calibrada em faixa 3-4 min (obtido: {$pesoLata350} min)");
assertCheck($pesoLata473 >= 3.5 && $pesoLata473 <= 4.0, "Lata 473ml calibrada em faixa 3-4 min (obtido: {$pesoLata473} min)");
assertCheck($pesoPet1L >= 5.0 && $pesoPet1L <= 6.0, "PET 1L calibrado em faixa 5-6 min (obtido: {$pesoPet1L} min)");
assertCheck($pesoPet2L >= 5.0 && $pesoPet2L <= 6.0, "PET 2L calibrado em faixa 5-6 min (obtido: {$pesoPet2L} min)");
assertCheck($pesoLn24 >= 5.5 && $pesoLn24 <= 6.0, "Long Neck CX C/24 (mesmo com pacote_padrao='Unidade') calibrado em faixa 5-6 min (obtido: {$pesoLn24} min)");
assertCheck($pesoPet2L > $pesoLata350 && $pesoLn24 > $pesoCaculinha, 'Itens maiores (>=1L / vidro 24un) possuem peso estritamente maior que latas/caçulinha');

// Lote misto com 3 itens de 1 pacote cada, originalmente com rateio plano (10:00 -> 10:30 = 30 min = 1800s)
$loteMisto = [
    [
        'id' => 501,
        'usuario_id' => 2,
        'operador_nome' => 'JOSE ADRIANO S SILVA',
        'operador_perfil' => 'operador',
        'codigo_produto' => '18152',
        'produto_nome' => 'GUARANA CHP ANTARCTICA PET 200ML SH C/12',
        'pacote_padrao' => 'Cx/Fardo c/ 12 (182 - PET 200ML)',
        'pacotes_refeitos' => 1,
        'data_hora_inicio' => '2026-12-03 10:00:00',
        'data_hora_fim'    => '2026-12-03 10:10:00',
        'duracao_segundos' => 600,
        'created_at'       => '2026-12-03 11:00:00',
        'updated_at'       => '2026-12-03 11:00:00',
    ],
    [
        'id' => 502,
        'usuario_id' => 2,
        'operador_nome' => 'JOSE ADRIANO S SILVA',
        'operador_perfil' => 'operador',
        'codigo_produto' => '9068',
        'produto_nome' => 'SKOL LATA 350ML SH C/12 NPAL',
        'pacote_padrao' => 'Cx/Fardo c/ 12 (032 - LATA 355)',
        'pacotes_refeitos' => 1,
        'data_hora_inicio' => '2026-12-03 10:10:00',
        'data_hora_fim'    => '2026-12-03 10:20:00',
        'duracao_segundos' => 600,
        'created_at'       => '2026-12-03 11:00:00',
        'updated_at'       => '2026-12-03 11:00:00',
    ],
    [
        'id' => 503,
        'usuario_id' => 2,
        'operador_nome' => 'JOSE ADRIANO S SILVA',
        'operador_perfil' => 'operador',
        'codigo_produto' => '2349',
        'produto_nome' => 'GUARANA CHP ANTARCTICA PET 2L CAIXA C/6',
        'pacote_padrao' => 'Cx/Fardo c/ 6 (025 - PET 2)',
        'pacotes_refeitos' => 1,
        'data_hora_inicio' => '2026-12-03 10:20:00',
        'data_hora_fim'    => '2026-12-03 10:30:00',
        'duracao_segundos' => 600,
        'created_at'       => '2026-12-03 11:00:00',
        'updated_at'       => '2026-12-03 11:00:00',
    ],
];

$recalculado = ProdutividadePesoHelper::recalcularHorariosLotesParaExportacao($loteMisto);
assertCheck($recalculado[0]['data_hora_inicio'] === '2026-12-03 10:00:00', 'Hora inicial do 1º item do lote preservada exatamente (10:00:00)');
assertCheck($recalculado[2]['data_hora_fim'] === '2026-12-03 10:30:00', 'Hora final do último item do lote preservada exatamente (10:30:00)');
assertCheck($recalculado[0]['data_hora_fim'] === $recalculado[1]['data_hora_inicio'] && $recalculado[1]['data_hora_fim'] === $recalculado[2]['data_hora_inicio'], 'Encadeamento contínuo preservado entre itens do lote');
assertCheck($recalculado[2]['duracao_segundos'] > $recalculado[1]['duracao_segundos'] && $recalculado[1]['duracao_segundos'] > $recalculado[0]['duracao_segundos'], "Durações ponderadas corretamente: PET 2L ({$recalculado[2]['duracao_segundos']}s) > Lata 350ml ({$recalculado[1]['duracao_segundos']}s) > Caçulinha ({$recalculado[0]['duracao_segundos']}s)");

// -----------------------------------------------------------------
// 6. Blindagem de Operador do Repack (nunca cair em perfil 'gestao')
// -----------------------------------------------------------------
echo "\n[6] Validando blindagem do Operador do Repack...\n";

$registroComGestor = [[
    'id' => 601,
    'usuario_id' => 1,
    'operador_nome' => 'Coordenadora Ana Silva',
    'operador_perfil' => 'gestao',
    'codigo_produto' => '9068',
    'produto_nome' => 'SKOL LATA 350ML SH C/12 NPAL',
    'pacote_padrao' => 'Cx/Fardo c/ 12 (032 - LATA 355)',
    'pacotes_refeitos' => 2,
    'data_hora_inicio' => '2026-12-03 14:00:00',
    'data_hora_fim'    => '2026-12-03 14:08:00',
    'created_at'       => '2026-12-03 15:00:00',
    'updated_at'       => '2026-12-03 15:00:00',
]];
$recalcGestor = ProdutividadePesoHelper::recalcularHorariosLotesParaExportacao($registroComGestor, [], 'JOSE ADRIANO S SILVA');
assertCheck($recalcGestor[0]['operador_nome'] === 'Adriano Silva', 'Registro vinculado por engano a perfil gestao resolve automaticamente para operador padrão ("Adriano Silva")');

// Testa ProdutividadeController::resolverOperadorId() rejeitando id=1 (gestao)
$idResolvido = ProdutividadeController::resolverOperadorId(['usuario_id' => 1]);
assertCheck($idResolvido !== 1 && $idResolvido > 0, "ProdutividadeController::resolverOperadorId() rejeita id=1 (gestao) e resolve para operador ativo #{$idResolvido}");

$idPedro = ProdutividadeController::resolverOperadorId(['operador_id' => 3]);
assertCheck($idPedro === 3, 'ProdutividadeController::resolverOperadorId() respeita operador explícito selecionado (#3 Pedro Cruz)');

echo "\n=================================================================\n";
echo "RESULTADO: {$passou} PASSOU | {$falhou} FALHOU\n";
echo "=================================================================\n";

exit($falhou > 0 ? 1 : 0);
