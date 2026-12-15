<?php
declare(strict_types=1);

/**
 * Projeto Repack - Model ApontamentoProdutividade
 * Baseado estritamente em docs/FSD.md (Seções 6, 11, 13.2 e 14)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/ProdutividadePesoHelper.php';

class ApontamentoProdutividade
{
    /**
     * Salva um registro de produtividade
     * @param array $dados
     * @return array
     */
    public static function salvar(array $dados): array
    {
        $produtoId = (int)($dados['produto_id'] ?? 0);
        $usuarioId = (int)($dados['usuario_id'] ?? 0);
        $pacotesRefeitos = (int)($dados['pacotes_refeitos'] ?? 0);
        $dataInicio = (string)($dados['data_hora_inicio'] ?? '');
        $dataFim = (string)($dados['data_hora_fim'] ?? '');
        $origem = ($dados['origem_sincronizacao'] ?? 'online') === 'offline' ? 'offline' : 'online';

        if ($produtoId <= 0) {
            throw new InvalidArgumentException("Produto inválido.");
        }
        if ($usuarioId <= 0) {
            throw new InvalidArgumentException("Operador inválido.");
        }
        if ($pacotesRefeitos < 0) {
            throw new InvalidArgumentException("Quantidade de pacotes não pode ser negativa.");
        }
        if (empty($dataInicio) || empty($dataFim)) {
            throw new InvalidArgumentException("Timestamps de início e término são obrigatórios.");
        }

        $inicioTs = strtotime($dataInicio);
        $fimTs = strtotime($dataFim);

        if ($inicioTs === false || $fimTs === false || $fimTs < $inicioTs) {
            throw new InvalidArgumentException("Intervalo de tempo inválido para o ciclo de produtividade.");
        }

        // Duração calculada em segundos
        $duracaoSegundos = (int)($fimTs - $inicioTs);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            INSERT INTO apontamentos_produtividade (
                produto_id,
                usuario_id,
                data_hora_inicio,
                data_hora_fim,
                pacotes_refeitos,
                duracao_segundos,
                origem_sincronizacao,
                created_at
            ) VALUES (
                :produto_id,
                :usuario_id,
                :data_hora_inicio,
                :data_hora_fim,
                :pacotes_refeitos,
                :duracao_segundos,
                :origem_sincronizacao,
                :created_at
            )
        ");

        $createdAt = !empty($dados['created_at']) 
            ? date('Y-m-d H:i:s', strtotime($dados['created_at'])) 
            : date('Y-m-d H:i:s');

        $stmt->execute([
            'produto_id' => $produtoId,
            'usuario_id' => $usuarioId,
            'data_hora_inicio' => date('Y-m-d H:i:s', $inicioTs),
            'data_hora_fim' => date('Y-m-d H:i:s', $fimTs),
            'pacotes_refeitos' => $pacotesRefeitos,
            'duracao_segundos' => $duracaoSegundos,
            'origem_sincronizacao' => $origem,
            'created_at' => $createdAt
        ]);

        return [
            'status' => 'success',
            'id' => (int)$pdo->lastInsertId(),
            'duracao_segundos' => $duracaoSegundos,
            'pacotes_refeitos' => $pacotesRefeitos,
            'message' => 'Produtividade registrada com sucesso.'
        ];
    }

    /**
     * Salva um lote consolidado de múltiplos produtos em um período/turno,
     * calculando o rateio proporcional de duração entre os itens.
     * @param array $dadosLote
     * @return array
     */
    public static function salvarLote(array $dadosLote): array
    {
        $usuarioId = (int)($dadosLote['usuario_id'] ?? 0);
        $dataInicio = (string)($dadosLote['data_hora_inicio'] ?? '');
        $dataFim = (string)($dadosLote['data_hora_fim'] ?? '');
        $itens = (array)($dadosLote['itens'] ?? []);
        $origem = ($dadosLote['origem_sincronizacao'] ?? 'online') === 'offline' ? 'offline' : 'online';

        if ($usuarioId <= 0) {
            throw new InvalidArgumentException("Operador inválido.");
        }
        if (empty($dataInicio) || empty($dataFim)) {
            throw new InvalidArgumentException("Horários de início e término são obrigatórios.");
        }
        if (empty($itens)) {
            throw new InvalidArgumentException("Nenhum item informado para o lote.");
        }

        $inicioTs = strtotime($dataInicio);
        $fimTs = strtotime($dataFim);

        if ($inicioTs === false || $fimTs === false || $fimTs <= $inicioTs) {
            throw new InvalidArgumentException("Intervalo de tempo inválido para o lote.");
        }

        $duracaoTotalSegundos = (int)($fimTs - $inicioTs);

        // Valida e filtra itens válidos do lote
        $itensValidos = [];
        $totalPacotes = 0;
        $produtoIds = [];
        foreach ($itens as $item) {
            $pid = (int)($item['produto_id'] ?? 0);
            $qtd = (int)($item['pacotes_refeitos'] ?? 0);
            if ($pid <= 0 || $qtd <= 0) {
                continue;
            }
            $itensValidos[] = [
                'produto_id'       => $pid,
                'pacotes_refeitos' => $qtd,
            ];
            $produtoIds[$pid] = $pid;
            $totalPacotes += $qtd;
        }

        if ($totalPacotes <= 0 || empty($itensValidos)) {
            throw new InvalidArgumentException("O lote deve conter pelo menos 1 pacote reembalado.");
        }

        $tempoMedioPorPacote = (float)($duracaoTotalSegundos / $totalPacotes);

        $pdo = Database::getConnection();

        // Carrega metadados dos produtos (nome, codigo, pacote_padrao) para ponderação por embalagem
        $mapaProdutos = [];
        $idsLista = array_values($produtoIds);
        $placeholders = implode(',', array_fill(0, count($idsLista), '?'));
        $stmtProds = $pdo->prepare("SELECT id, codigo, nome, pacote_padrao FROM produtos WHERE id IN ({$placeholders})");
        $stmtProds->execute($idsLista);
        foreach ($stmtProds->fetchAll() as $pRow) {
            $mapaProdutos[(int)$pRow['id']] = $pRow;
        }

        // Carrega médias históricas de ciclos dedicados (sem rateio artificial) para refinar pesos
        $mediasHistoricas = self::obterMediasHistoricasDedicadas();

        // Calcula o peso de cada item do lote
        foreach ($itensValidos as $idx => &$itemVal) {
            $meta = $mapaProdutos[$itemVal['produto_id']] ?? null;
            $sku = $meta ? (string)$meta['codigo'] : '';
            $mediaSku = ($sku !== '' && isset($mediasHistoricas[$sku])) ? (float)$mediasHistoricas[$sku] : null;
            $itemVal['peso'] = ProdutividadePesoHelper::calcularPesoProduto(
                $meta ? (string)$meta['nome'] : '',
                $meta ? ($meta['pacote_padrao'] ?? null) : null,
                $mediaSku
            );
        }
        unset($itemVal);

        $distribuicao = ProdutividadePesoHelper::distribuirDuracaoPonderada($itensValidos, $inicioTs, $fimTs);

        $pdo->beginTransaction();

        try {
            $idsCriados = [];
            $createdAt = !empty($dadosLote['created_at']) 
                ? date('Y-m-d H:i:s', strtotime($dadosLote['created_at'])) 
                : date('Y-m-d H:i:s');

            $stmt = $pdo->prepare("
                INSERT INTO apontamentos_produtividade (
                    produto_id,
                    usuario_id,
                    data_hora_inicio,
                    data_hora_fim,
                    pacotes_refeitos,
                    duracao_segundos,
                    origem_sincronizacao,
                    created_at
                ) VALUES (
                    :produto_id,
                    :usuario_id,
                    :data_hora_inicio,
                    :data_hora_fim,
                    :pacotes_refeitos,
                    :duracao_segundos,
                    :origem_sincronizacao,
                    :created_at
                )
            ");

            foreach ($itensValidos as $idx => $item) {
                $faixa = $distribuicao[$idx];

                $stmt->execute([
                    'produto_id' => $item['produto_id'],
                    'usuario_id' => $usuarioId,
                    'data_hora_inicio' => date('Y-m-d H:i:s', $faixa['inicio_ts']),
                    'data_hora_fim' => date('Y-m-d H:i:s', $faixa['fim_ts']),
                    'pacotes_refeitos' => $item['pacotes_refeitos'],
                    'duracao_segundos' => $faixa['duracao_segundos'],
                    'origem_sincronizacao' => $origem,
                    'created_at' => $createdAt
                ]);

                $idsCriados[] = (int)$pdo->lastInsertId();
            }

            $pdo->commit();

            return [
                'status' => 'success',
                'ids' => $idsCriados,
                'total_pacotes' => $totalPacotes,
                'duracao_total_segundos' => $duracaoTotalSegundos,
                'tempo_medio_segundos' => $tempoMedioPorPacote,
                'message' => 'Lote de produtividade registrado com sucesso.'
            ];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Sincronização em lote de produtividade offline
     * @param array $apontamentos
     * @return array
     */
    public static function sincronizarLote(array $apontamentos): array
    {
        $resultados = [
            'processados' => 0,
            'sucessos' => 0,
            'falhas' => 0,
            'itens' => []
        ];

        foreach ($apontamentos as $item) {
            $resultados['processados']++;
            try {
                $item['origem_sincronizacao'] = 'offline';
                $resp = self::salvar($item);
                $resultados['sucessos']++;
                $resultados['itens'][] = [
                    'local_id' => $item['local_id'] ?? null,
                    'status' => 'success',
                    'id' => $resp['id']
                ];
            } catch (\Throwable $e) {
                $resultados['falhas']++;
                $resultados['itens'][] = [
                    'local_id' => $item['local_id'] ?? null,
                    'status' => 'error',
                    'error' => $e->getMessage()
                ];
            }
        }

        return $resultados;
    }

    /**
     * Extrato Analítico de Produtividade da Equipe de Repack
     * Conforme docs/FSD.md Seções 6 e 22.3
     * @param string|null $dataInicio
     * @param string|null $dataFim
     * @return array
     */
    public static function obterExtratoAnalitico(?string $dataInicio = null, ?string $dataFim = null): array
    {
        $pdo = Database::getConnection();

        $where = "WHERE ap.deleted_at IS NULL";
        $params = [];

        if (!empty($dataInicio)) {
            $where .= " AND ap.created_at >= :data_inicio";
            $params['data_inicio'] = $dataInicio . ' 00:00:00';
        }
        if (!empty($dataFim)) {
            $where .= " AND ap.created_at <= :data_fim";
            $params['data_fim'] = $dataFim . ' 23:59:59';
        }

        // 1. Totais Gerais
        $stmtTotais = $pdo->prepare("
            SELECT 
                COUNT(*) AS total_ciclos,
                COALESCE(SUM(ap.pacotes_refeitos), 0) AS total_pacotes,
                COALESCE(SUM(ap.duracao_segundos), 0) AS total_segundos
            FROM apontamentos_produtividade ap
            {$where}
        ");
        $stmtTotais->execute($params);
        $totais = $stmtTotais->fetch();

        $totalCiclos = (int)($totais['total_ciclos'] ?? 0);
        $totalPacotes = (int)($totais['total_pacotes'] ?? 0);
        $totalSegundos = (int)($totais['total_segundos'] ?? 0);

        $totalHoras = $totalSegundos > 0 ? round($totalSegundos / 3600, 2) : 0.0;
        $mediaGeralPacotesPorHora = $totalHoras > 0 ? round($totalPacotes / $totalHoras, 1) : 0.0;
        $tempoMedioGeralPorPacote = $totalPacotes > 0 ? round($totalSegundos / $totalPacotes, 1) : 0.0;

        // 2. Produtividade por Operador
        $stmtOperadores = $pdo->prepare("
            SELECT 
                u.id AS usuario_id,
                u.matricula AS usuario_matricula,
                u.nome AS usuario_nome,
                COUNT(ap.id) AS total_ciclos,
                COALESCE(SUM(ap.pacotes_refeitos), 0) AS total_pacotes,
                COALESCE(SUM(ap.duracao_segundos), 0) AS total_segundos
            FROM apontamentos_produtividade ap
            INNER JOIN usuarios u ON u.id = ap.usuario_id
            {$where}
            GROUP BY u.id, u.matricula, u.nome
            ORDER BY total_pacotes DESC
        ");
        $stmtOperadores->execute($params);
        $linhasOperadores = $stmtOperadores->fetchAll();

        $porOperador = [];
        foreach ($linhasOperadores as $op) {
            $segundos = (int)$op['total_segundos'];
            $pacotes = (int)$op['total_pacotes'];
            $ciclos = (int)$op['total_ciclos'];
            $horas = $segundos > 0 ? ($segundos / 3600) : 0;
            $pacotesHora = $horas > 0 ? round($pacotes / $horas, 1) : 0.0;
            $tempoMedioCiclo = $ciclos > 0 ? round($segundos / $ciclos, 0) : 0;
            $tempoMedioPacote = $pacotes > 0 ? round($segundos / $pacotes, 1) : 0.0;

            $porOperador[] = [
                'usuario_id' => (int)$op['usuario_id'],
                'matricula' => $op['usuario_matricula'],
                'nome' => $op['usuario_nome'],
                'total_ciclos' => $ciclos,
                'total_pacotes' => $pacotes,
                'total_segundos' => $segundos,
                'total_horas' => round($horas, 2),
                'pacotes_por_hora' => $pacotesHora,
                'tempo_medio_ciclo' => (int)$tempoMedioCiclo,
                'tempo_medio_pacote' => $tempoMedioPacote
            ];
        }

        // 3. Tempo Médio de Ciclo por Produto
        $stmtProdutos = $pdo->prepare("
            SELECT 
                pr.id AS produto_id,
                pr.codigo AS produto_codigo,
                pr.nome AS produto_nome,
                pr.pacote_padrao,
                COUNT(ap.id) AS total_ciclos,
                COALESCE(SUM(ap.pacotes_refeitos), 0) AS total_pacotes,
                COALESCE(SUM(ap.duracao_segundos), 0) AS total_segundos
            FROM apontamentos_produtividade ap
            INNER JOIN produtos pr ON pr.id = ap.produto_id
            {$where}
            GROUP BY pr.id, pr.codigo, pr.nome, pr.pacote_padrao
            ORDER BY total_pacotes DESC
        ");
        $stmtProdutos->execute($params);
        $linhasProdutos = $stmtProdutos->fetchAll();

        $porProduto = [];
        foreach ($linhasProdutos as $p) {
            $segundos = (int)$p['total_segundos'];
            $pacotes = (int)$p['total_pacotes'];
            $ciclos = (int)$p['total_ciclos'];
            $horas = $segundos > 0 ? ($segundos / 3600) : 0;
            $tempoMedioPacote = $pacotes > 0 ? round($segundos / $pacotes, 1) : 0.0;
            $pacotesHora = $horas > 0 ? round($pacotes / $horas, 1) : 0.0;

            $porProduto[] = [
                'produto_id' => (int)$p['produto_id'],
                'codigo' => $p['produto_codigo'],
                'nome' => $p['produto_nome'],
                'pacote_padrao' => $p['pacote_padrao'],
                'total_ciclos' => $ciclos,
                'total_pacotes' => $pacotes,
                'total_segundos' => $segundos,
                'tempo_medio_pacote_segundos' => $tempoMedioPacote,
                'pacotes_por_hora' => $pacotesHora
            ];
        }

        return [
            'total_ciclos' => $totalCiclos,
            'total_pacotes' => $totalPacotes,
            'total_segundos' => $totalSegundos,
            'total_horas' => $totalHoras,
            'media_geral_pacotes_por_hora' => $mediaGeralPacotesPorHora,
            'tempo_medio_geral_por_pacote' => $tempoMedioGeralPorPacote,
            'por_operador' => $porOperador,
            'por_produto' => $porProduto
        ];
    }

    /**
     * Lista apontamentos de produtividade com filtros dinâmicos de período, operador e produto
     * Utiliza Prepared Statements nativos e índices para alta performance em tempo real
     * @param array $filtros ['data_inicio', 'data_fim', 'usuario_id', 'produto_id', 'limite']
     * @return array
     */
    public static function listarComFiltros(array $filtros = []): array
    {
        $pdo = Database::getConnection();
        $sql = "
            SELECT ap.*, 
                   p.nome AS produto_nome, p.codigo AS produto_codigo, p.pacote_padrao,
                   u.nome AS operador_nome, u.matricula AS operador_matricula
            FROM apontamentos_produtividade ap
            INNER JOIN produtos p ON p.id = ap.produto_id
            INNER JOIN usuarios u ON u.id = ap.usuario_id
            WHERE ap.deleted_at IS NULL
        ";
        $params = [];

        if (!empty($filtros['data_inicio'])) {
            $sql .= " AND ap.created_at >= :data_inicio";
            $params['data_inicio'] = $filtros['data_inicio'] . ' 00:00:00';
        }
        if (!empty($filtros['data_fim'])) {
            $sql .= " AND ap.created_at <= :data_fim";
            $params['data_fim'] = $filtros['data_fim'] . ' 23:59:59';
        }
        if (!empty($filtros['produto_id'])) {
            $sql .= " AND ap.produto_id = :produto_id";
            $params['produto_id'] = (int)$filtros['produto_id'];
        }
        if (!empty($filtros['usuario_id'])) {
            $sql .= " AND ap.usuario_id = :usuario_id";
            $params['usuario_id'] = (int)$filtros['usuario_id'];
        }

        $sql .= " ORDER BY ap.created_at DESC, ap.id DESC";

        $limite = (int)($filtros['limite'] ?? 50);
        $sql .= " LIMIT " . max(1, min(500, $limite));

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Lista todos os registros válidos de produtividade para exportação XLSX padrão Microsoft Forms.
     * Filtra rigorosamente por ap.data_hora_inicio (00:00:00 até 23:59:59) e ap.deleted_at IS NULL,
     * sem limite artificial de linhas e em ordem cronológica ascendente.
     *
     * @param string|null $dataInicio Formato YYYY-MM-DD
     * @param string|null $dataFim Formato YYYY-MM-DD
     * @return array
     */
    public static function listarParaExportacaoForms(?string $dataInicio = null, ?string $dataFim = null): array
    {
        $pdo = Database::getConnection();

        $sql = "
            SELECT
                ap.id,
                ap.produto_id,
                ap.usuario_id,
                ap.data_hora_inicio,
                ap.data_hora_fim,
                ap.pacotes_refeitos,
                ap.duracao_segundos,
                ap.origem_sincronizacao,
                ap.created_at,
                ap.updated_at,
                p.codigo AS codigo_produto,
                p.nome AS produto_nome,
                p.pacote_padrao,
                u.nome AS operador_nome,
                u.matricula AS operador_matricula,
                u.perfil AS operador_perfil
            FROM apontamentos_produtividade ap
            LEFT JOIN produtos p ON p.id = ap.produto_id
            LEFT JOIN usuarios u ON u.id = ap.usuario_id
            WHERE ap.deleted_at IS NULL
        ";

        $params = [];

        if (!empty($dataInicio)) {
            $sql .= " AND ap.data_hora_inicio >= :data_inicio";
            $params['data_inicio'] = $dataInicio . ' 00:00:00';
        }
        if (!empty($dataFim)) {
            $sql .= " AND ap.data_hora_inicio <= :data_fim";
            $params['data_fim'] = $dataFim . ' 23:59:59';
        }

        $sql .= " ORDER BY ap.data_hora_inicio ASC, ap.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Calcula a média real em minutos por pacote apenas para SKUs que possuem
     * ciclos dedicados (1 único produto naquela submissão), evitando contaminação
     * por rateios planos antigos.
     *
     * @return array<string, float> Mapa [codigo_produto => media_minutos_por_pacote]
     */
    public static function obterMediasHistoricasDedicadas(): array
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("
                SELECT
                    p.codigo AS codigo_produto,
                    SUM(ap.duracao_segundos) AS total_segundos,
                    SUM(ap.pacotes_refeitos) AS total_pacotes
                FROM apontamentos_produtividade ap
                INNER JOIN produtos p ON p.id = ap.produto_id
                INNER JOIN (
                    SELECT usuario_id, created_at
                    FROM apontamentos_produtividade
                    WHERE deleted_at IS NULL
                    GROUP BY usuario_id, created_at
                    HAVING COUNT(*) = 1
                ) dedicados
                    ON dedicados.usuario_id = ap.usuario_id
                   AND dedicados.created_at = ap.created_at
                WHERE ap.deleted_at IS NULL
                  AND ap.pacotes_refeitos > 0
                  AND ap.duracao_segundos > 0
                GROUP BY p.codigo
            ");

            $medias = [];
            foreach ($stmt->fetchAll() as $row) {
                $pct = (int)$row['total_pacotes'];
                $seg = (int)$row['total_segundos'];
                if ($pct > 0 && $seg > 0) {
                    $medias[(string)$row['codigo_produto']] = round(($seg / $pct) / 60.0, 3);
                }
            }
            return $medias;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
