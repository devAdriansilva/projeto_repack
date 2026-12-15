<?php
declare(strict_types=1);

/**
 * Projeto Repack - Exportador XLSX Nativo (Padrão Microsoft Forms)
 *
 * Gera arquivo .xlsx (OOXML / SpreadsheetML) em PHP puro, zero dependências externas,
 * contendo guia única 'Sheet1', Tabela Oficial 'Table1' (TableStyleMedium2 + autoFilter),
 * largura fixa 20 nas colunas A..M e ordem exata das 13 colunas do Microsoft Forms legado.
 *
 * Utiliza ZipArchive como motor primário e fallback PKZIP nativo (gzdeflate + crc32)
 * caso a extensão zip não esteja habilitada no ambiente local.
 */
require_once __DIR__ . '/ProdutividadePesoHelper.php';

class FormsXlsxExporter
{
    /**
     * Cabeçalhos exatos das 13 colunas (A..M), preservando o espaço final em "Nome " (H)
     * conforme especificação nativa do Microsoft Forms.
     */
    public const HEADERS = [
        'ID',
        'Hora de início',
        'Hora de conclusão',
        'Email',
        'Nome',
        'Hora da última modificação',
        'Data',
        'Nome ',
        'Código do produto',
        'Quantidade',
        'origem',
        'Hora inicial',
        'Hora final',
    ];

    /**
     * Gera o conteúdo binário do arquivo .xlsx em memória.
     *
     * @param array<int, array<string, mixed>> $registros               Registros vindos de ApontamentoProdutividade::listarParaExportacaoForms()
     * @param array<string, float>             $mediasHistoricasPorSku  Mapa opcional [codigo_produto => minutos/pacote] de ciclos dedicados
     * @param string|null                      $nomeOperadorPadrao      Fallback de operador do Repack (ex: Configuracao::obterOperadorPadrao()['nome'])
     * @return string Binário do arquivo .xlsx pronto para download ou gravação em disco
     */
    public static function gerarBinarioXlsx(
        array $registros,
        array $mediasHistoricasPorSku = [],
        ?string $nomeOperadorPadrao = null
    ): string {
        // Recalcula horários intermediários de lotes consolidados com ponderação por tipo de produto
        // e normaliza o nome do operador do Repack (preservando início/fim reais de cada lote)
        $registrosAjustados = ProdutividadePesoHelper::recalcularHorariosLotesParaExportacao(
            $registros,
            $mediasHistoricasPorSku,
            $nomeOperadorPadrao
        );

        $totalRegistros = count($registrosAjustados);
        // Tabela oficial do Excel exige ao menos 1 linha de dados abaixo do cabeçalho
        $ultimaLinhaTabela = max(2, $totalRegistros + 1);
        $intervaloTabela = 'A1:M' . $ultimaLinhaTabela;

        $arquivosXml = [
            '[Content_Types].xml'                 => self::gerarContentTypesXml(),
            '_rels/.rels'                         => self::gerarRootRelsXml(),
            'xl/workbook.xml'                     => self::gerarWorkbookXml(),
            'xl/_rels/workbook.xml.rels'          => self::gerarWorkbookRelsXml(),
            'xl/styles.xml'                       => self::gerarStylesXml(),
            'xl/worksheets/sheet1.xml'            => self::gerarSheet1Xml($registrosAjustados, $ultimaLinhaTabela),
            'xl/worksheets/_rels/sheet1.xml.rels' => self::gerarSheet1RelsXml(),
            'xl/tables/table1.xml'                => self::gerarTable1Xml($intervaloTabela),
        ];

        return self::empacotarZip($arquivosXml);
    }

    /**
     * Converte timestamp MySQL ('Y-m-d H:i:s') para serial numérico decimal do Excel
     * usando época 1899-12-30 em UTC para evitar desvios de fuso horário / DST.
     *
     * @param string|null $mysqlDateTime
     * @return float|null
     */
    public static function converterParaSerialDataHoraExcel(?string $mysqlDateTime): ?float
    {
        if ($mysqlDateTime === null || trim($mysqlDateTime) === '') {
            return null;
        }

        try {
            $utc = new DateTimeZone('UTC');
            $dt = new DateTimeImmutable(trim($mysqlDateTime), $utc);
            $epoch = new DateTimeImmutable('1899-12-30 00:00:00', $utc);
            $diffSegundos = $dt->getTimestamp() - $epoch->getTimestamp();
            return $diffSegundos / 86400.0;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Converte data ou timestamp MySQL para serial numérico inteiro do Excel (horário 00:00:00).
     *
     * @param string|null $mysqlDateOuDateTime
     * @return int|null
     */
    public static function converterParaSerialDataExcel(?string $mysqlDateOuDateTime): ?int
    {
        if ($mysqlDateOuDateTime === null || trim($mysqlDateOuDateTime) === '') {
            return null;
        }

        $apenasData = substr(trim($mysqlDateOuDateTime), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $apenasData)) {
            return null;
        }

        try {
            $utc = new DateTimeZone('UTC');
            $dt = new DateTimeImmutable($apenasData . ' 00:00:00', $utc);
            $epoch = new DateTimeImmutable('1899-12-30 00:00:00', $utc);
            return (int)round(($dt->getTimestamp() - $epoch->getTimestamp()) / 86400);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Extrai hora formatada HH:MM de um timestamp MySQL.
     *
     * @param string|null $mysqlDateTime
     * @return string
     */
    public static function extrairHoraMinuto(?string $mysqlDateTime): string
    {
        if ($mysqlDateTime === null || trim($mysqlDateTime) === '') {
            return '';
        }

        if (preg_match('/\b(\d{2}:\d{2})(?::\d{2})?/', $mysqlDateTime, $matches)) {
            return $matches[1];
        }

        $ts = strtotime($mysqlDateTime);
        return $ts !== false ? date('H:i', $ts) : '';
    }

    /**
     * Escapa texto para uso seguro dentro de elementos XML 1.0.
     */
    private static function escaparXml(string $valor): string
    {
        // Remove caracteres de controle proibidos em XML 1.0
        $limpo = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $valor) ?? '';
        return htmlspecialchars($limpo, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Monta célula de texto inlineStr (evita sharedStrings.xml e reduz uso de RAM).
     */
    private static function celulaTexto(string $ref, string $valor, int $estilo = 0): string
    {
        $escapado = self::escaparXml($valor);
        $preserve = ($valor !== '' && (trim($valor) !== $valor || strpos($valor, '  ') !== false))
            ? ' xml:space="preserve"'
            : '';

        return '<c r="' . $ref . '" t="inlineStr" s="' . $estilo . '"><is><t' . $preserve . '>' . $escapado . '</t></is></c>';
    }

    /**
     * Monta célula numérica (inteiro ou float serial Excel).
     */
    private static function celulaNumero(string $ref, int|float $valor, int $estilo = 0): string
    {
        $formatado = is_int($valor)
            ? (string)$valor
            : rtrim(rtrim(sprintf('%.10F', $valor), '0'), '.');

        return '<c r="' . $ref . '" s="' . $estilo . '"><v>' . $formatado . '</v></c>';
    }

    /**
     * Gera [Content_Types].xml
     */
    private static function gerarContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/tables/table1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml"/>'
            . '</Types>';
    }

    /**
     * Gera _rels/.rels
     */
    private static function gerarRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * Gera xl/workbook.xml com guia única Sheet1
     */
    private static function gerarWorkbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="Sheet1" sheetId="1" r:id="rId1"/>'
            . '</sheets>'
            . '</workbook>';
    }

    /**
     * Gera xl/_rels/workbook.xml.rels
     */
    private static function gerarWorkbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /**
     * Gera xl/styles.xml com formatos numéricos nativos:
     * - s="0": Geral
     * - s="1": m/d/yy h:mm:ss (colunas B e C)
     * - s="2": m/d/yyyy (coluna G)
     */
    private static function gerarStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="m/d/yy h:mm:ss"/>'
            . '<numFmt numFmtId="165" formatCode="m/d/yyyy"/>'
            . '</numFmts>'
            . '<fonts count="1">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="2">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '</fills>'
            . '<borders count="1">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'
            . '</cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1">'
            . '<cellStyle name="Normal" xfId="0" builtinId="0"/>'
            . '</cellStyles>'
            . '</styleSheet>';
    }

    /**
     * Gera xl/worksheets/sheet1.xml com largura 20 de A..M, dados inline e referência à Table1.
     *
     * @param array<int, array<string, mixed>> $registros
     * @param int $ultimaLinhaTabela
     * @return string
     */
    private static function gerarSheet1Xml(array $registros, int $ultimaLinhaTabela): string
    {
        $colunasLetras = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M'];

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:M' . $ultimaLinhaTabela . '"/>'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . '<cols><col min="1" max="13" width="20" customWidth="1"/></cols>'
            . '<sheetData>';

        // Linha 1: Cabeçalhos exatos das 13 colunas
        $xml .= '<row r="1">';
        foreach (self::HEADERS as $idx => $titulo) {
            $xml .= self::celulaTexto($colunasLetras[$idx] . '1', $titulo, 0);
        }
        $xml .= '</row>';

        if (empty($registros)) {
            // Linha 2 vazia para garantir integridade da Table1 (ref="A1:M2") quando não há dados
            $xml .= '<row r="2"/>';
        } else {
            $sequencial = 0;
            foreach ($registros as $row) {
                $sequencial++;
                $linhaNum = $sequencial + 1;

                $createdAt = isset($row['created_at']) ? (string)$row['created_at'] : null;
                $updatedAt = !empty($row['updated_at']) ? (string)$row['updated_at'] : $createdAt;
                $dataHoraInicio = isset($row['data_hora_inicio']) ? (string)$row['data_hora_inicio'] : null;
                $dataHoraFim = isset($row['data_hora_fim']) ? (string)$row['data_hora_fim'] : null;

                $serialInicioForms = self::converterParaSerialDataHoraExcel($createdAt);
                $serialConclusaoForms = self::converterParaSerialDataHoraExcel($updatedAt);
                $serialDataProducao = self::converterParaSerialDataExcel($dataHoraInicio);

                $operadorNome = (string)($row['operador_nome'] ?? '');
                $codigoProduto = (string)($row['codigo_produto'] ?? ($row['produto_codigo'] ?? ''));
                $quantidade = (int)($row['pacotes_refeitos'] ?? 0);
                $origemVal = (isset($row['origem']) && trim((string)$row['origem']) !== '')
                    ? trim((string)$row['origem'])
                    : 'Picking';
                $horaInicial = self::extrairHoraMinuto($dataHoraInicio);
                $horaFinal = self::extrairHoraMinuto($dataHoraFim);

                $xml .= '<row r="' . $linhaNum . '">';
                // A: ID sequencial 1..N
                $xml .= self::celulaNumero('A' . $linhaNum, $sequencial, 0);

                // B: Hora de início (created_at -> m/d/yy h:mm:ss)
                if ($serialInicioForms !== null) {
                    $xml .= self::celulaNumero('B' . $linhaNum, $serialInicioForms, 1);
                }

                // C: Hora de conclusão (updated_at -> m/d/yy h:mm:ss)
                if ($serialConclusaoForms !== null) {
                    $xml .= self::celulaNumero('C' . $linhaNum, $serialConclusaoForms, 1);
                }

                // D: Email ("anonymous")
                $xml .= self::celulaTexto('D' . $linhaNum, 'anonymous', 0);

                // E: Nome (célula vazia - metadado padrão do Forms)
                // F: Hora da última modificação (célula vazia - metadado padrão do Forms)

                // G: Data (DATE(data_hora_inicio) 00:00:00 -> serial inteiro m/d/yyyy)
                if ($serialDataProducao !== null) {
                    $xml .= self::celulaNumero('G' . $linhaNum, $serialDataProducao, 2);
                }

                // H: Nome  (nome do operador cadastrado no banco)
                if ($operadorNome !== '') {
                    $xml .= self::celulaTexto('H' . $linhaNum, $operadorNome, 0);
                }

                // I: Código do produto
                if ($codigoProduto !== '') {
                    $xml .= self::celulaTexto('I' . $linhaNum, $codigoProduto, 0);
                }

                // J: Quantidade (inteiro)
                $xml .= self::celulaNumero('J' . $linhaNum, $quantidade, 0);

                // K: origem ("Picking" por padrão)
                $xml .= self::celulaTexto('K' . $linhaNum, $origemVal, 0);

                // L: Hora inicial (HH:MM)
                if ($horaInicial !== '') {
                    $xml .= self::celulaTexto('L' . $linhaNum, $horaInicial, 0);
                }

                // M: Hora final (HH:MM)
                if ($horaFinal !== '') {
                    $xml .= self::celulaTexto('M' . $linhaNum, $horaFinal, 0);
                }

                $xml .= '</row>';
            }
        }

        $xml .= '</sheetData>'
            . '<tableParts count="1"><tablePart r:id="rId1"/></tableParts>'
            . '</worksheet>';

        return $xml;
    }

    /**
     * Gera xl/worksheets/_rels/sheet1.xml.rels vinculando Table1
     */
    private static function gerarSheet1RelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/table" Target="../tables/table1.xml"/>'
            . '</Relationships>';
    }

    /**
     * Gera xl/tables/table1.xml (Table1, TableStyleMedium2 e autoFilter)
     */
    private static function gerarTable1Xml(string $intervalo): string
    {
        $colunasXml = '';
        foreach (self::HEADERS as $idx => $titulo) {
            $colId = $idx + 1;
            $colunasXml .= '<tableColumn id="' . $colId . '" name="' . self::escaparXml($titulo) . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<table xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'id="1" name="Table1" displayName="Table1" ref="' . $intervalo . '" totalsRowShown="0">'
            . '<autoFilter ref="' . $intervalo . '"/>'
            . '<tableColumns count="' . count(self::HEADERS) . '">'
            . $colunasXml
            . '</tableColumns>'
            . '<tableStyleInfo name="TableStyleMedium2" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/>'
            . '</table>';
    }

    /**
     * Empacota o mapa [caminho_interno => conteudo] em um arquivo ZIP válido (.xlsx).
     * Usa ZipArchive nativo quando disponível; caso contrário, usa gerador PKZIP 2.0 puro em PHP.
     *
     * @param array<string, string> $arquivos
     * @return string
     */
    private static function empacotarZip(array $arquivos): string
    {
        if (class_exists('ZipArchive')) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'repack_xlsx_');
            if ($tmpFile === false) {
                throw new RuntimeException('Não foi possível criar arquivo temporário para geração do XLSX.');
            }

            $zip = new ZipArchive();
            $aberto = $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($aberto !== true) {
                @unlink($tmpFile);
                throw new RuntimeException('Falha ao inicializar ZipArchive para exportação XLSX.');
            }

            try {
                foreach ($arquivos as $nomeInterno => $conteudo) {
                    $zip->addFromString($nomeInterno, $conteudo);
                }
                $zip->close();
                $binario = file_get_contents($tmpFile);
                if ($binario === false) {
                    throw new RuntimeException('Falha ao ler binário XLSX gerado.');
                }
                return $binario;
            } finally {
                @unlink($tmpFile);
            }
        }

        // Fallback PKZIP 2.0 puro em memória (sem extensão php_zip, utilizando apenas zlib/crc32 nativos)
        return self::construirZipPuroEmMemoria($arquivos);
    }

    /**
     * Construtor PKZIP 2.0 minimalista em PHP puro (compatível com Excel, LibreOffice e ZipArchive).
     *
     * @param array<string, string> $arquivos
     * @return string
     */
    private static function construirZipPuroEmMemoria(array $arquivos): string
    {
        $dadosLocais = '';
        $diretorioCentral = '';
        $offset = 0;
        $totalEntradas = 0;

        // Data/hora DOS atual
        $agora = getdate();
        $dosTime = (($agora['hours'] << 11) | ($agora['minutes'] << 5) | ($agora['seconds'] >> 1)) & 0xFFFF;
        $dosDate = ((max(0, $agora['year'] - 1980) << 9) | ($agora['mon'] << 5) | $agora['mday']) & 0xFFFF;

        $usaDeflate = function_exists('gzdeflate');

        foreach ($arquivos as $nome => $conteudo) {
            $nomeBytes = str_replace('\\', '/', $nome);
            $nomeLen = strlen($nomeBytes);
            $uncompLen = strlen($conteudo);
            $crc = crc32($conteudo) & 0xFFFFFFFF;

            if ($usaDeflate) {
                $comp = gzdeflate($conteudo, 6);
                if ($comp === false) {
                    $comp = $conteudo;
                    $metodo = 0; // Store
                } else {
                    $metodo = 8; // Deflate
                }
            } else {
                $comp = $conteudo;
                $metodo = 0; // Store
            }

            $compLen = strlen($comp);

            // Local file header (PK\x03\x04)
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50, // Assinatura
                20,         // Versão necessária (2.0)
                0x0800,     // Flag UTF-8 (bit 11)
                $metodo,    // Método de compressão
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nomeLen,
                0           // Extra field length
            );

            $dadosLocais .= $localHeader . $nomeBytes . $comp;

            // Central directory file header (PK\x01\x02)
            $diretorioCentral .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, // Assinatura
                20,         // Version made by
                20,         // Version needed
                0x0800,     // Flag UTF-8
                $metodo,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nomeLen,
                0,          // Extra field length
                0,          // File comment length
                0,          // Disk number start
                0,          // Internal file attributes
                0,          // External file attributes
                $offset     // Relative offset of local header
            ) . $nomeBytes;

            $offset += strlen($localHeader) + $nomeLen + $compLen;
            $totalEntradas++;
        }

        // End of central directory record (PK\x05\x06)
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,                // Assinatura
            0,                         // Number of this disk
            0,                         // Disk where central directory starts
            $totalEntradas,            // Entries on this disk
            $totalEntradas,            // Total entries
            strlen($diretorioCentral), // Size of central directory
            $offset,                   // Offset of start of central directory
            0                          // Comment length
        );

        return $dadosLocais . $diretorioCentral . $eocd;
    }
}
