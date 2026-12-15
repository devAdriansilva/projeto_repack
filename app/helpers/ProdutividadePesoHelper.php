<?php
declare(strict_types=1);

/**
 * Projeto Repack - Helper de Ponderação Temporal por Tipo de Produto e Normalização de Operador
 *
 * Calibrado conforme ritmo real da bancada de Repack:
 * - Pacotes menores (latas, caçulinha 200ml, multipacks, displays): 3,0 a 4,0 min/pacote
 * - Itens intermediários (Long Neck Six-Pack / Novo Pack 330ml): 4,5 min/pacote
 * - Itens maiores (garrafas 1L, 1,5L, 2L, 2,5L, vidro 600ml-1L, caixas 24un): 5,0 a 6,0 min/pacote
 *
 * Utilizado tanto no salvamento de novos lotes consolidados (ApontamentoProdutividade::salvarLote)
 * quanto no recálculo de lotes históricos na exportação XLSX padrão Microsoft Forms.
 */
class ProdutividadePesoHelper
{
    /**
     * Peso de referência (em minutos por pacote) baseado em pacote_padrao + nome do produto.
     *
     * @param string      $nome              Nome/descrição do produto
     * @param string|null $pacotePadrao      Valor de produtos.pacote_padrao
     * @param float|null  $mediaHistoricaMin Média histórica dedicada do SKU em minutos/pacote (opcional)
     * @return float Peso relativo (minutos de referência por pacote)
     */
    public static function calcularPesoProduto(
        string $nome,
        ?string $pacotePadrao = null,
        ?float $mediaHistoricaMin = null
    ): float {
        $texto = mb_strtoupper(trim($nome . ' ' . ($pacotePadrao ?? '')), 'UTF-8');

        $pesoBase = 3.5; // Referência padrão (pacote pequeno / lata 350ml)

        // 1. Caixas pesadas de vidro (20-24un), garrafeiras, PET 3,3L / 5L (6,0 min)
        if (
            preg_match('/PET\s*3[,.]3|PET\s*5\s*L|(?<![\d,.])5\s*L\b|GARRAFEIRA/u', $texto)
            || (preg_match('/LONG[\s\-]*NECK|\bLN\b|ONE[\s\-]*WAY|\bOW\b|GARRAFA|\bGFA\b|VD\b|VIDRO/u', $texto)
                && preg_match('/C\/?\s*2[034]\b|CX\s*C\/?\s*2[034]\b|CX\s*2[034]\b|SH\s*C\/?\s*4\b|SHRINK\s*C\/?\s*4\b|BANDEJA\s*C\/?\s*4\b|CX\s*C\/?\s*4\b/u', $texto))
        ) {
            $pesoBase = 6.0;
        }
        // 2. Garrafas PET grandes 2L / 2,5L (5,5 min)
        elseif (preg_match('/PET\s*2[,.]5|(?<![\d,.])2[,.]5\s*L\b|PET\s*2\s*L?\b|(?<![\d,.])2\s*L\b|PLAST\s*2\s*L|1[,.]75\s*L/u', $texto)) {
            $pesoBase = 5.5;
        }
        // 3. Garrafas de 1L / 1,5L / 600ml-998ml vidro / Tetra Pak 1L (5,0 min)
        elseif (preg_match('/PET\s*1[,.]5|PET\s*1500|(?<![\d,.])1[,.]5\s*L\b|PET\s*1\s*L?\b|(?<![\d,.])1\s*L\b|RET\.?\s*1000|600\s*ML|700\s*ML|750\s*ML|900\s*ML|965\s*ML|998\s*ML|670\s*ML|550\s*ML|CAIXA\s*1\s*L|TETRA\s*PAK\s*1\s*L/u', $texto)) {
            $pesoBase = 5.0;
        }
        // 4. Long Neck Six-Pack / Novo Pack LN 330ml-355ml / Vidro 275ml-355ml menor (4,5 min)
        elseif (preg_match('/LONG[\s\-]*NECK|\bLN\b|ONE[\s\-]*WAY|\bOW\b|GARRAFA\s*VD|GFA\s*VD/u', $texto)) {
            $pesoBase = 4.5;
        }
        // 5. Lata 473ml (latão) ou PET 500ml / 510ml fardo c/ 12 (4,0 min)
        elseif (
            preg_match('/473\s*ML|LATA\s*473/u', $texto)
            || (preg_match('/PET\s*500|PET\s*510|500\s*ML|510\s*ML/u', $texto) && preg_match('/C\/?\s*12\b|FD\s*C\/?\s*12\b|12\s*UN/u', $texto))
        ) {
            $pesoBase = 4.0;
        }
        // 6. Itens muito leves / pequenos: Caçulinha PET 200ml, Lata 269ml / 250ml, Four-Pack, displays/snacks (3,0 min)
        elseif (preg_match('/PET\s*200|200\s*ML|269\s*ML|LATA\s*269|250\s*ML|LATA\s*250|FOUR\s*PACK|ENVELOPE|DISPLAY|PCT\s*\d+\s*G|PACOTE\s*\d+\s*G|COPO/u', $texto)) {
            $pesoBase = 3.0;
        }
        // 7. Latas 350ml / Sleek 350ml / Lata 310ml / PET 500ml c/ 6 / Multipacks (3,5 min)
        elseif (preg_match('/350\s*ML|355\s*ML|310\s*ML|LATA|SLEEK|MULTIPACK|M\.?\s*PACK|PET\s*500|PET\s*300/u', $texto)) {
            $pesoBase = 3.5;
        }

        // Blending moderado com histórico real dedicado do SKU (quando disponível e válido)
        if ($mediaHistoricaMin !== null && $mediaHistoricaMin > 0.2) {
            $histClamped = max(1.5, min(8.0, $mediaHistoricaMin));
            $pesoFinal = (0.65 * $pesoBase) + (0.35 * $histClamped);
            return round($pesoFinal, 3);
        }

        return $pesoBase;
    }

    /**
     * Formata o nome do operador para a coluna H ("Nome ") do relatório Forms.
     * Padroniza variações do operador Adriano para "Adriano Silva" e mantém os demais
     * nomes cadastrados de forma limpa e legível.
     *
     * @param string|null $nomeBruto
     * @param string|null $nomeFallback
     * @return string
     */
    public static function formatarNomeOperadorParaForms(?string $nomeBruto, ?string $nomeFallback = null): string
    {
        $nome = trim((string)($nomeBruto ?? ''));
        if ($nome === '') {
            $nome = trim((string)($nomeFallback ?? ''));
        }
        if ($nome === '') {
            return 'Adriano Silva';
        }

        $semAcento = self::removerAcentos(mb_strtoupper($nome, 'UTF-8'));
        $semAcento = preg_replace('/\s+/', ' ', trim($semAcento)) ?? $semAcento;

        // Padronização solicitada para o operador principal do Repack
        if (
            $semAcento === 'JOSE ADRIANO S SILVA'
            || $semAcento === 'JOSE ADRIANO SANTOS SILVA'
            || $semAcento === 'JOSE ADRIANO SILVA'
            || $semAcento === 'ADRIANO SILVA'
        ) {
            return 'Adriano Silva';
        }

        // Se o nome estiver todo em MAIÚSCULAS no cadastro, converte para Title Case legível
        if (mb_strtoupper($nome, 'UTF-8') === $nome) {
            $minusculo = mb_strtolower($nome, 'UTF-8');
            $palavras = preg_split('/\s+/', $minusculo) ?: [];
            $preposicoes = ['de', 'da', 'do', 'dos', 'das', 'e'];
            foreach ($palavras as $idx => &$p) {
                if ($idx > 0 && in_array($p, $preposicoes, true)) {
                    continue;
                }
                $p = mb_strtoupper(mb_substr($p, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($p, 1, null, 'UTF-8');
            }
            unset($p);
            return implode(' ', $palavras);
        }

        return $nome;
    }

    /**
     * Distribui a duração total [inicioTs, fimTs] proporcionalmente a (peso * quantidade)
     * para uma lista de itens de um lote consolidado, preservando rigorosamente
     * inicioTs no 1º item e fimTs no último item.
     *
     * @param array<int, array<string, mixed>> $itens Cada item deve conter 'pacotes_refeitos' e 'peso'
     * @param int $inicioTs Timestamp inicial exato do lote
     * @param int $fimTs    Timestamp final exato do lote
     * @return array<int, array{inicio_ts: int, fim_ts: int, duracao_segundos: int}>
     */
    public static function distribuirDuracaoPonderada(array $itens, int $inicioTs, int $fimTs): array
    {
        $n = count($itens);
        if ($n === 0) {
            return [];
        }

        $duracaoTotal = max(1, $fimTs - $inicioTs);
        if ($n === 1) {
            return [[
                'inicio_ts'        => $inicioTs,
                'fim_ts'           => $inicioTs + $duracaoTotal,
                'duracao_segundos' => $duracaoTotal,
            ]];
        }

        // Calcula esforço ponderado de cada item
        $esforcos = [];
        $esforcoTotal = 0.0;
        foreach ($itens as $idx => $item) {
            $qtd = max(1, (int)($item['pacotes_refeitos'] ?? 1));
            $peso = max(0.1, (float)($item['peso'] ?? 3.5));
            $esforco = $qtd * $peso;
            $esforcos[$idx] = $esforco;
            $esforcoTotal += $esforco;
        }

        // Garante piso de 60s por item quando a duração do lote comportar (evita 0 min em HH:MM)
        $pisoPorItem = ($duracaoTotal >= $n * 60) ? 60 : 1;
        $saldoDistribuivel = $duracaoTotal - ($n * $pisoPorItem);

        // Distribuição via método dos maiores restos (precisão absoluta sem viés no último item)
        $alocados = [];
        $restos = [];
        $somaAlocada = 0;

        foreach ($esforcos as $idx => $esforco) {
            $exato = ($esforcoTotal > 0.0) ? ($esforco / $esforcoTotal) * $saldoDistribuivel : 0.0;
            $inteiro = (int)floor($exato);
            $alocados[$idx] = $pisoPorItem + $inteiro;
            $restos[$idx] = $exato - $inteiro;
            $somaAlocada += $alocados[$idx];
        }

        $falta = $duracaoTotal - $somaAlocada;
        if ($falta > 0) {
            arsort($restos, SORT_NUMERIC);
            foreach (array_keys($restos) as $idx) {
                if ($falta <= 0) {
                    break;
                }
                $alocados[$idx]++;
                $falta--;
            }
        }

        // Constrói cadeia contígua de timestamps fechando exatamente em fimTs
        $resultado = [];
        $cursor = $inicioTs;
        $chaves = array_keys($itens);
        $ultimoIdx = $chaves[$n - 1];

        foreach ($chaves as $idx) {
            $dur = max(1, (int)$alocados[$idx]);
            $itemIni = $cursor;
            $itemFim = ($idx === $ultimoIdx) ? ($inicioTs + $duracaoTotal) : ($itemIni + $dur);
            $durReal = max(1, $itemFim - $itemIni);

            $resultado[$idx] = [
                'inicio_ts'        => $itemIni,
                'fim_ts'           => $itemFim,
                'duracao_segundos' => $durReal,
            ];
            $cursor = $itemFim;
        }

        return $resultado;
    }

    /**
     * Identifica lotes consolidados dentro da lista de registros ordenados cronologicamente,
     * preserva Hora inicial do 1º item e Hora final do último item de cada lote,
     * redistribui horários intermediários proporcionalmente ao peso do produto * quantidade
     * e normaliza o nome do operador do Repack.
     *
     * @param array<int, array<string, mixed>> $registros
     * @param array<string, float>             $mediasHistoricasPorSku Mapa [codigo_produto => minutos_por_pacote]
     * @param string|null                      $nomeOperadorPadrao     Fallback caso registro esteja sem operador ou sob perfil gestao
     * @return array<int, array<string, mixed>>
     */
    public static function recalcularHorariosLotesParaExportacao(
        array $registros,
        array $mediasHistoricasPorSku = [],
        ?string $nomeOperadorPadrao = null
    ): array {
        if (empty($registros)) {
            return [];
        }

        // 1. Agrupa em ondas/lotes contíguos da mesma data, mesmo operador e mesma submissão
        $lotes = [];
        $loteAtual = [];

        foreach ($registros as $reg) {
            if (empty($loteAtual)) {
                $loteAtual[] = $reg;
                continue;
            }

            $anterior = $loteAtual[count($loteAtual) - 1];
            if (self::pertencemAoMesmoLote($anterior, $reg)) {
                $loteAtual[] = $reg;
            } else {
                $lotes[] = $loteAtual;
                $loteAtual = [$reg];
            }
        }
        if (!empty($loteAtual)) {
            $lotes[] = $loteAtual;
        }

        // 2. Processa cada lote
        $saida = [];
        foreach ($lotes as $lote) {
            if (count($lote) === 1) {
                $item = $lote[0];
                $item['operador_nome'] = self::resolverNomeOperadorRegistro($item, $nomeOperadorPadrao);
                $saida[] = $item;
                continue;
            }

            $primeiroIniStr = (string)($lote[0]['data_hora_inicio'] ?? '');
            $ultimoFimStr = (string)($lote[count($lote) - 1]['data_hora_fim'] ?? '');
            $inicioTs = self::parseTimestampUtc($primeiroIniStr);
            $fimTs = self::parseTimestampUtc($ultimoFimStr);

            if ($inicioTs === null || $fimTs === null || $fimTs <= $inicioTs) {
                foreach ($lote as $item) {
                    $item['operador_nome'] = self::resolverNomeOperadorRegistro($item, $nomeOperadorPadrao);
                    $saida[] = $item;
                }
                continue;
            }

            $itensParaDistribuir = [];
            foreach ($lote as $idx => $item) {
                $sku = (string)($item['codigo_produto'] ?? ($item['produto_codigo'] ?? ''));
                $mediaSku = ($sku !== '' && isset($mediasHistoricasPorSku[$sku]))
                    ? (float)$mediasHistoricasPorSku[$sku]
                    : null;

                $peso = self::calcularPesoProduto(
                    (string)($item['produto_nome'] ?? ($item['nome_produto'] ?? '')),
                    isset($item['pacote_padrao']) ? (string)$item['pacote_padrao'] : null,
                    $mediaSku
                );

                $itensParaDistribuir[$idx] = [
                    'pacotes_refeitos' => max(1, (int)($item['pacotes_refeitos'] ?? 1)),
                    'peso'             => $peso,
                ];
            }

            $distribuicao = self::distribuirDuracaoPonderada($itensParaDistribuir, $inicioTs, $fimTs);

            foreach ($lote as $idx => $item) {
                $faixa = $distribuicao[$idx];
                $item['data_hora_inicio'] = gmdate('Y-m-d H:i:s', $faixa['inicio_ts']);
                $item['data_hora_fim'] = gmdate('Y-m-d H:i:s', $faixa['fim_ts']);
                $item['duracao_segundos'] = $faixa['duracao_segundos'];
                $item['peso_calculado'] = $itensParaDistribuir[$idx]['peso'];
                $item['operador_nome'] = self::resolverNomeOperadorRegistro($item, $nomeOperadorPadrao);
                $saida[] = $item;
            }
        }

        return $saida;
    }

    /**
     * Resolve o nome do operador para um registro, evitando expor nome de conta 'gestao'
     * quando gravado por engano no lugar do operador do Repack.
     *
     * @param array<string, mixed> $item
     * @param string|null          $nomeOperadorPadrao
     * @return string
     */
    private static function resolverNomeOperadorRegistro(array $item, ?string $nomeOperadorPadrao): string
    {
        $perfil = strtolower(trim((string)($item['operador_perfil'] ?? '')));
        $nome = trim((string)($item['operador_nome'] ?? ''));

        if ($nome === '' || $perfil === 'gestao') {
            return self::formatarNomeOperadorParaForms($nomeOperadorPadrao, 'Adriano Silva');
        }

        return self::formatarNomeOperadorParaForms($nome, $nomeOperadorPadrao);
    }

    /**
     * Verifica se dois registros consecutivos pertencem ao mesmo lote consolidado.
     *
     * @param array<string, mixed> $anterior
     * @param array<string, mixed> $atual
     * @return bool
     */
    private static function pertencemAoMesmoLote(array $anterior, array $atual): bool
    {
        // Mesmo operador (se ambos definidos)
        $uAnt = (int)($anterior['usuario_id'] ?? 0);
        $uAtu = (int)($atual['usuario_id'] ?? 0);
        if ($uAnt > 0 && $uAtu > 0 && $uAnt !== $uAtu) {
            return false;
        }

        // Mesma data de produção
        $dataAnt = substr((string)($anterior['data_hora_inicio'] ?? ''), 0, 10);
        $dataAtu = substr((string)($atual['data_hora_inicio'] ?? ''), 0, 10);
        if ($dataAnt === '' || $dataAnt !== $dataAtu) {
            return false;
        }

        // Mesma submissão (created_at dentro de 10s) E onda contígua (fim anterior ~ inicio atual dentro de 10s)
        $crAnt = self::parseTimestampUtc((string)($anterior['created_at'] ?? ''));
        $crAtu = self::parseTimestampUtc((string)($atual['created_at'] ?? ''));
        if ($crAnt === null || $crAtu === null || abs($crAtu - $crAnt) > 10) {
            return false;
        }

        $fimAnt = self::parseTimestampUtc((string)($anterior['data_hora_fim'] ?? ''));
        $iniAtu = self::parseTimestampUtc((string)($atual['data_hora_inicio'] ?? ''));
        if ($fimAnt === null || $iniAtu === null || abs($iniAtu - $fimAnt) > 10) {
            return false;
        }

        return true;
    }

    /**
     * Converte string MySQL 'Y-m-d H:i:s' para timestamp UTC (sem deslocamento de fuso).
     */
    private static function parseTimestampUtc(string $mysqlDateTime): ?int
    {
        $mysqlDateTime = trim($mysqlDateTime);
        if ($mysqlDateTime === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($mysqlDateTime, new DateTimeZone('UTC'));
            return $dt->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Remove acentos comuns em português para normalização de comparação.
     */
    private static function removerAcentos(string $texto): string
    {
        $mapa = [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ç' => 'C',
        ];
        return strtr($texto, $mapa);
    }
}
