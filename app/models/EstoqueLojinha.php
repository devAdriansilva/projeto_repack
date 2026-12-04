<?php
declare(strict_types=1);

/**
 * Projeto Repack - Model EstoqueLojinha
 * Baseado estritamente em docs/FSD.md (Seções 6, 9, 10, 11, 12.3 e 17)
 */

require_once __DIR__ . '/../config/database.php';

class EstoqueLojinha
{
    /**
     * Incrementa a quantidade total do produto na lojinha (proveniente de B.O. leve)
     * @param int $produtoId
     * @param int $quantidade
     * @return bool
     */
    public static function incrementarSaldo(int $produtoId, int $quantidade): bool
    {
        if ($quantidade <= 0) {
            return false;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            INSERT INTO estoque_lojinha (produto_id, quantidade_total, quantidade_reservada_gestao) 
            VALUES (:produto_id, :quantidade, 0)
            ON DUPLICATE KEY UPDATE 
                quantidade_total = quantidade_total + VALUES(quantidade_total),
                updated_at = NOW()
        ");

        return $stmt->execute([
            'produto_id' => $produtoId,
            'quantidade' => $quantidade
        ]);
    }

    /**
     * Obtém o saldo do estoque de um produto
     * @param int $produtoId
     * @return array|null
     */
    public static function obterPorProdutoId(int $produtoId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, produto_id, quantidade_total, quantidade_reservada_gestao, updated_at 
            FROM estoque_lojinha 
            WHERE produto_id = :produto_id 
            LIMIT 1
        ");
        $stmt->execute(['produto_id' => $produtoId]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * Retorna a visão consolidada de estoque de todos os produtos ativos
     * Fórmula: Disponível = Total - Reserva Oculta
     * @return array
     */
    public static function listarVisaoGeral(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT p.id AS produto_id, p.codigo, p.nome, p.foto_url, p.pacote_padrao, p.ativo,
                   (SELECT GROUP_CONCAT(CONCAT(fil.codigo, ' - ', fil.nome) SEPARATOR ';;;') 
                    FROM produtos fil 
                    WHERE fil.produto_pai_id = p.id AND fil.deleted_at IS NULL) AS skus_acumulados,
                   COALESCE(el.quantidade_total, 0) AS quantidade_total,
                   COALESCE(el.quantidade_reservada_gestao, 0) AS quantidade_reservada_gestao,
                   GREATEST(0, COALESCE(el.quantidade_total, 0) - COALESCE(el.quantidade_reservada_gestao, 0)) AS saldo_disponivel
            FROM produtos p
            LEFT JOIN estoque_lojinha el ON el.produto_id = p.id
            WHERE p.deleted_at IS NULL
              AND p.produto_pai_id IS NULL
              AND COALESCE(el.quantidade_total, 0) > 0
            ORDER BY p.nome ASC
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Ajusta a quantidade da Reserva Oculta da Gestão com histórico formal
     * @param int $produtoId
     * @param int $novaQuantidadeReserva
     * @param int $usuarioId
     * @param string $motivo
     * @return bool
     * @throws InvalidArgumentException
     */
    public static function ajustarReservaOculta(int $produtoId, int $novaQuantidadeReserva, int $usuarioId, string $motivo): bool
    {
        if ($novaQuantidadeReserva < 0) {
            throw new InvalidArgumentException("A reserva não pode ser um valor negativo.");
        }
        $motivo = trim($motivo);
        if ($motivo === '') {
            $motivo = 'Ajuste manual de reserva';
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            // Verifica o saldo total atual do produto
            $estoqueAtual = self::obterPorProdutoId($produtoId);
            $totalFisico = (int)($estoqueAtual['quantidade_total'] ?? 0);

            if ($novaQuantidadeReserva > $totalFisico) {
                throw new InvalidArgumentException("A reserva ({$novaQuantidadeReserva}) não pode ser superior ao saldo total físico em estoque ({$totalFisico}).");
            }

            // 1. Registra no histórico de reservas da gestão
            $stmtHist = $pdo->prepare("
                INSERT INTO reservas_gestao_historico (produto_id, usuario_id, quantidade, motivo, created_at)
                VALUES (:produto_id, :usuario_id, :quantidade, :motivo, NOW())
            ");
            $stmtHist->execute([
                'produto_id' => $produtoId,
                'usuario_id' => $usuarioId,
                'quantidade' => $novaQuantidadeReserva,
                'motivo' => $motivo
            ]);

            // 2. Atualiza a tabela estoque_lojinha
            $stmtEstoque = $pdo->prepare("
                INSERT INTO estoque_lojinha (produto_id, quantidade_total, quantidade_reservada_gestao)
                VALUES (:produto_id, 0, :reserva)
                ON DUPLICATE KEY UPDATE 
                    quantidade_reservada_gestao = :reserva_update,
                    updated_at = NOW()
            ");
            $stmtEstoque->execute([
                'produto_id' => $produtoId,
                'reserva' => $novaQuantidadeReserva,
                'reserva_update' => $novaQuantidadeReserva
            ]);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Registra Baixa Administrativa (perdas na sala de espera) com abatimento direto de estoque total
     * @param int $produtoId
     * @param int $quantidadeBaixa
     * @param int $usuarioId
     * @param string $motivo
     * @return bool
     * @throws InvalidArgumentException
     */
    public static function registrarBaixaAdministrativa(int $produtoId, int $quantidadeBaixa, int $usuarioId, string $motivo): bool
    {
        if ($quantidadeBaixa <= 0) {
            throw new InvalidArgumentException("A quantidade da baixa deve ser maior que zero.");
        }
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new InvalidArgumentException("O motivo da baixa administrativa é obrigatório.");
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $estoqueAtual = self::obterPorProdutoId($produtoId);
            $totalFisico = (int)($estoqueAtual['quantidade_total'] ?? 0);
            $reservaAtual = (int)($estoqueAtual['quantidade_reservada_gestao'] ?? 0);

            if ($quantidadeBaixa > $totalFisico) {
                throw new InvalidArgumentException("A quantidade da baixa ({$quantidadeBaixa}) excede o saldo físico total em estoque ({$totalFisico}).");
            }

            // 1. Registra na tabela de baixas administrativas
            $stmtBaixa = $pdo->prepare("
                INSERT INTO baixas_administrativas (produto_id, usuario_id, quantidade, motivo, created_at)
                VALUES (:produto_id, :usuario_id, :quantidade, :motivo, NOW())
            ");
            $stmtBaixa->execute([
                'produto_id' => $produtoId,
                'usuario_id' => $usuarioId,
                'quantidade' => $quantidadeBaixa,
                'motivo' => $motivo
            ]);

            // 2. Abate do saldo total na lojinha
            $novoTotal = $totalFisico - $quantidadeBaixa;
            $novaReserva = min($reservaAtual, $novoTotal); // ajusta reserva se novo total ficou menor

            $stmtEstoque = $pdo->prepare("
                UPDATE estoque_lojinha 
                SET quantidade_total = :novo_total,
                    quantidade_reservada_gestao = :nova_reserva,
                    updated_at = NOW()
                WHERE produto_id = :produto_id
            ");
            $stmtEstoque->execute([
                'novo_total' => $novoTotal,
                'nova_reserva' => $novaReserva,
                'produto_id' => $produtoId
            ]);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Retorna histórico de ajustes de reservas
     * @param int|null $produtoId
     * @param int $limite
     * @return array
     */
    public static function listarHistoricoReservas(?int $produtoId = null, int $limite = 50): array
    {
        $pdo = Database::getConnection();
        $sql = "
            SELECT r.*, p.nome AS produto_nome, p.codigo AS produto_codigo, u.nome AS usuario_nome
            FROM reservas_gestao_historico r
            INNER JOIN produtos p ON p.id = r.produto_id
            INNER JOIN usuarios u ON u.id = r.usuario_id
        ";
        $params = [];
        if ($produtoId !== null) {
            $sql .= " WHERE r.produto_id = :produto_id";
            $params['produto_id'] = $produtoId;
        }
        $sql .= " ORDER BY r.created_at DESC LIMIT " . (int)$limite;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Retorna histórico de baixas administrativas
     * @param int|null $produtoId
     * @param int $limite
     * @return array
     */
    public static function listarHistoricoBaixas(?int $produtoId = null, int $limite = 50): array
    {
        $pdo = Database::getConnection();
        $sql = "
            SELECT b.*, p.nome AS produto_nome, p.codigo AS produto_codigo, u.nome AS usuario_nome
            FROM baixas_administrativas b
            INNER JOIN produtos p ON p.id = b.produto_id
            INNER JOIN usuarios u ON u.id = b.usuario_id
        ";
        $params = [];
        if ($produtoId !== null) {
            $sql .= " WHERE b.produto_id = :produto_id";
            $params['produto_id'] = $produtoId;
        }
        $sql .= " ORDER BY b.created_at DESC LIMIT " . (int)$limite;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Realiza o Inventário / Balanço de Estoque com suporte a substituição total ou incremento parcial
     * @param int $produtoId
     * @param int $quantidadeContada
     * @param string $tipoOperacao 'substituicao' ou 'incremento'
     * @param int $usuarioId
     * @param string $motivo
     * @param string|null $detalhesContagem
     * @return bool
     * @throws InvalidArgumentException
     */
    public static function realizarInventario(
        int $produtoId,
        int $quantidadeContada,
        string $tipoOperacao,
        int $usuarioId,
        string $motivo,
        ?string $detalhesContagem = null
    ): bool {
        if ($quantidadeContada < 0) {
            throw new InvalidArgumentException("A quantidade contada não pode ser negativa.");
        }
        $motivo = trim($motivo);
        if ($motivo === '') {
            $motivo = 'Inventário periódico de estoque';
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $estoqueAtual = self::obterPorProdutoId($produtoId);
            $saldoAnterior = (int)($estoqueAtual['quantidade_total'] ?? 0);
            $reservaAtual = (int)($estoqueAtual['quantidade_reservada_gestao'] ?? 0);

            if ($tipoOperacao === 'incremento') {
                $novoSaldo = $saldoAnterior + $quantidadeContada;
                $diferenca = $quantidadeContada;
            } else {
                $novoSaldo = $quantidadeContada;
                $diferenca = $novoSaldo - $saldoAnterior;
            }

            if ($novoSaldo < 0) {
                throw new InvalidArgumentException("O saldo resultante não pode ser negativo.");
            }

            // Ajusta a reserva se o novo saldo total físico for menor que a reserva oculta
            $novaReserva = min($reservaAtual, $novoSaldo);

            // 1. Atualiza ou insere o estoque_lojinha
            $stmtEstoque = $pdo->prepare("
                INSERT INTO estoque_lojinha (produto_id, quantidade_total, quantidade_reservada_gestao, updated_at)
                VALUES (:produto_id, :novo_saldo, :nova_reserva, NOW())
                ON DUPLICATE KEY UPDATE
                    quantidade_total = :novo_saldo_up,
                    quantidade_reservada_gestao = :nova_reserva_up,
                    updated_at = NOW()
            ");
            $stmtEstoque->execute([
                'produto_id' => $produtoId,
                'novo_saldo' => $novoSaldo,
                'nova_reserva' => $novaReserva,
                'novo_saldo_up' => $novoSaldo,
                'nova_reserva_up' => $novaReserva
            ]);

            // 2. Grava histórico auditado de inventário
            $stmtHist = $pdo->prepare("
                INSERT INTO inventarios_estoque_historico (
                    produto_id, usuario_id, saldo_anterior, novo_saldo, diferenca,
                    tipo_operacao, detalhes_contagem, motivo, created_at
                ) VALUES (
                    :produto_id, :usuario_id, :saldo_anterior, :novo_saldo, :diferenca,
                    :tipo_operacao, :detalhes_contagem, :motivo, NOW()
                )
            ");
            $stmtHist->execute([
                'produto_id' => $produtoId,
                'usuario_id' => $usuarioId,
                'saldo_anterior' => $saldoAnterior,
                'novo_saldo' => $novoSaldo,
                'diferenca' => $diferenca,
                'tipo_operacao' => $tipoOperacao === 'incremento' ? 'incremento' : 'substituicao',
                'detalhes_contagem' => $detalhesContagem,
                'motivo' => $motivo
            ]);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Retorna o histórico de inventários e balanços
     * @param int|null $produtoId
     * @param int $limite
     * @return array
     */
    public static function listarHistoricoInventarios(?int $produtoId = null, int $limite = 50): array
    {
        $pdo = Database::getConnection();
        $sql = "
            SELECT i.*, p.nome AS produto_nome, p.codigo AS produto_codigo, u.nome AS usuario_nome
            FROM inventarios_estoque_historico i
            INNER JOIN produtos p ON p.id = i.produto_id
            INNER JOIN usuarios u ON u.id = i.usuario_id
        ";
        $params = [];
        if ($produtoId !== null) {
            $sql .= " WHERE i.produto_id = :produto_id";
            $params['produto_id'] = $produtoId;
        }
        $sql .= " ORDER BY i.created_at DESC LIMIT " . (int)$limite;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Retorna a lista de produtos formatada para a Vitrine da Lojinha
     * Fórmula obrigatória: Disponível = Total - Reserva Oculta - Bloqueios em Carrinho Ativo
     * Conforme docs/FSD.md Seções 6.3, 9, 12.2, 13.3 e 26
     * @param int $loteId
     * @param int $usuarioId
     * @return array
     */
    public static function listarProdutosVitrine(int $loteId, int $usuarioId, bool $isMaster = false): array
    {
        $pdo = Database::getConnection();

        // 1. Limpa carrinhos expirados
        $pdo->exec("DELETE FROM carrinho_temporario WHERE expiracao_em < NOW()");

        // 2. Consulta os produtos ativos com saldos dinâmicos
        $sqlCalculoSaldo = $isMaster 
            ? "GREATEST(0, COALESCE(el.quantidade_total, 0) - COALESCE((
                   SELECT SUM(ct.quantidade)
                   FROM carrinho_temporario ct
                   WHERE ct.produto_id = p.id 
                     AND ct.expiracao_em > NOW()
               ), 0))"
            : "GREATEST(0, COALESCE(el.quantidade_total, 0) - COALESCE(el.quantidade_reservada_gestao, 0) - COALESCE((
                   SELECT SUM(ct.quantidade)
                   FROM carrinho_temporario ct
                   WHERE ct.produto_id = p.id 
                     AND ct.expiracao_em > NOW()
               ), 0))";

        $sqlWhere = "WHERE quantidade_total > 0";

        $stmt = $pdo->prepare("
            SELECT * FROM (
                SELECT p.id AS produto_id, p.codigo, p.nome, p.foto_url, p.pacote_padrao,
                       (SELECT COUNT(*) FROM produtos fil WHERE fil.produto_pai_id = p.id AND fil.deleted_at IS NULL) AS total_variacoes,
                       (SELECT GROUP_CONCAT(fil.nome SEPARATOR ';;;') FROM produtos fil WHERE fil.produto_pai_id = p.id AND fil.deleted_at IS NULL) AS skus_acumulados_nomes,
                       COALESCE(el.quantidade_total, 0) AS quantidade_total,
                       COALESCE(el.quantidade_reservada_gestao, 0) AS quantidade_reservada_gestao,
                       COALESCE((
                           SELECT SUM(ct.quantidade)
                           FROM carrinho_temporario ct
                           WHERE ct.produto_id = p.id 
                             AND ct.expiracao_em > NOW()
                             AND ct.usuario_id != :uid_outros_1
                       ), 0) AS bloqueios_outros_carrinhos,
                       COALESCE((
                           SELECT SUM(ct.quantidade)
                           FROM carrinho_temporario ct
                           WHERE ct.produto_id = p.id 
                             AND ct.usuario_id = :uid_meu 
                             AND ct.lote_id = :lote_id 
                             AND ct.expiracao_em > NOW()
                       ), 0) AS no_meu_carrinho,
                       {$sqlCalculoSaldo} AS saldo_disponivel
                FROM produtos p
                LEFT JOIN estoque_lojinha el ON el.produto_id = p.id
                WHERE p.ativo = 1 
                  AND p.deleted_at IS NULL
                  AND p.produto_pai_id IS NULL
                  AND COALESCE(el.quantidade_total, 0) > 0
            ) AS vitrine
            {$sqlWhere}
            ORDER BY saldo_disponivel DESC, nome ASC
        ");

        $stmt->execute([
            'uid_outros_1' => $usuarioId,
            'uid_meu' => $usuarioId,
            'lote_id' => $loteId
        ]);

        return $stmt->fetchAll();
    }

    /**
     * Retorna array associativo [produto_id => saldo_disponivel] para sincronização em tempo real (Smart Polling)
     * @param bool $isMaster
     * @return array<int, int>
     */
    public static function listarSaldosCompactos(bool $isMaster = false): array
    {
        $pdo = Database::getConnection();
        $pdo->exec("DELETE FROM carrinho_temporario WHERE expiracao_em < NOW()");

        $subReserva = $isMaster ? "0" : "COALESCE(el.quantidade_reservada_gestao, 0)";

        $stmt = $pdo->query("
            SELECT p.id AS produto_id,
                   GREATEST(0, COALESCE(el.quantidade_total, 0) - {$subReserva} - COALESCE((
                       SELECT SUM(ct.quantidade)
                       FROM carrinho_temporario ct
                       WHERE ct.produto_id = p.id 
                         AND ct.expiracao_em > NOW()
                   ), 0)) AS saldo_disponivel
            FROM produtos p
            LEFT JOIN estoque_lojinha el ON el.produto_id = p.id
            WHERE p.ativo = 1 
              AND p.deleted_at IS NULL
              AND p.produto_pai_id IS NULL
              AND COALESCE(el.quantidade_total, 0) > 0
        ");

        $saldos = [];
        while ($row = $stmt->fetch()) {
            $saldos[(int)$row['produto_id']] = (int)$row['saldo_disponivel'];
        }
        return $saldos;
    }

    /**
     * Retorna o saldo disponível atualizado de um produto específico
     * @param int $produtoId
     * @return int
     */
    public static function obterSaldoDisponivel(int $produtoId): int
    {
        $pdo = Database::getConnection();
        $pdo->exec("DELETE FROM carrinho_temporario WHERE expiracao_em < NOW()");

        $stmt = $pdo->prepare("
            SELECT GREATEST(0, COALESCE(el.quantidade_total, 0) - COALESCE(el.quantidade_reservada_gestao, 0) - COALESCE((
                SELECT SUM(ct.quantidade)
                FROM carrinho_temporario ct
                WHERE ct.produto_id = :produto_id_ct 
                AND ct.expiracao_em > NOW()
            ), 0)) AS saldo_disponivel
            FROM produtos p
            LEFT JOIN estoque_lojinha el ON el.produto_id = p.id
            WHERE p.id = :produto_id_p AND p.ativo = 1 AND p.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([
            'produto_id_ct' => $produtoId,
            'produto_id_p' => $produtoId
        ]);
        $val = $stmt->fetchColumn();
        return $val !== false ? max(0, (int)$val) : 0;
    }

    /**
     * Calcula representação amigável de tempo decorrido
     * @param string $dataHora
     * @return string
     */
    public static function calcularTempoRelativo(string $dataHora): string
    {
        $ts = strtotime($dataHora);
        if ($ts === false) {
            return date('d/m/Y');
        }

        $tempo = time() - $ts;

        // Se a data estiver no futuro ou relógio ligeiramente adiantado
        if ($tempo < 0) {
            return ($tempo > -120) ? "há instantes" : date('d/m/Y H:i', $ts);
        }

        if ($tempo < 60) {
            return "há instantes";
        }
        $minutos = (int)round($tempo / 60);
        if ($minutos < 60) {
            return "há " . $minutos . " min";
        }
        $horas = (int)round($tempo / 3600);
        if ($horas < 24) {
            return "há " . $horas . ($horas === 1 ? " hora" : " horas");
        }
        $dias = (int)round($tempo / 86400);
        if ($dias < 30) {
            return "há " . $dias . ($dias === 1 ? " dia" : " dias");
        }
        return date('d/m/Y', $ts);
    }

    /**
     * Retorna o registro da última importação CSV realizada
     * @return array|null
     */
    public static function obterUltimaImportacaoCsv(): ?array
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT i.*, u.nome AS usuario_nome
                FROM importacoes_csv_log i
                LEFT JOIN usuarios u ON u.id = i.usuario_id
                WHERE i.created_at <= NOW()
                ORDER BY i.created_at DESC, i.id DESC
                LIMIT 1
            ");
            $stmt->execute();
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }

            $row['data_formatada'] = date('d/m/Y H:i', strtotime($row['created_at']));
            $row['tempo_relativo'] = self::calcularTempoRelativo($row['created_at']);
            return $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Retorna informações sobre a última entrada de mercadorias no estoque da lojinha
     * Consolida importações CSV, B.O.s leves da bancada de repack e inventários com saldo positivo
     * @return array|null
     */
    public static function obterUltimaEntradaEstoque(): ?array
    {
        try {
            $pdo = Database::getConnection();
            $entradas = [];

            // 1. Última importação CSV com unidades para a lojinha
            $stmtCsv = $pdo->query("
                SELECT i.id, i.nome_arquivo, i.unidades_lojinha, i.created_at, u.nome AS usuario_nome,
                       'importacao_csv' AS tipo,
                       CONCAT('Importação CSV (', i.nome_arquivo, ')') AS descricao,
                       i.unidades_lojinha AS quantidade,
                       'Importação CSV' AS canal
                FROM importacoes_csv_log i
                LEFT JOIN usuarios u ON u.id = i.usuario_id
                WHERE i.unidades_lojinha > 0 AND i.created_at <= NOW()
                ORDER BY i.created_at DESC, i.id DESC
                LIMIT 1
            ");
            if ($stmtCsv && ($csv = $stmtCsv->fetch())) {
                $entradas[] = $csv;
            }

            // 2. Último B.O. originado da bancada de repack
            $stmtBo = $pdo->query("
                SELECT b.id, b.created_at, b.quantidade, p.nome AS produto_nome, u.nome AS usuario_nome,
                       'apontamento_bo' AS tipo,
                       CONCAT('Bancada Repack: ', p.nome) AS descricao,
                       b.quantidade,
                       'Bancada Operacional' AS canal
                FROM apontamentos_bo b
                LEFT JOIN produtos p ON p.id = b.produto_id
                LEFT JOIN usuarios u ON u.id = b.usuario_id
                WHERE b.destino = 'lojinha' AND b.deleted_at IS NULL AND b.created_at <= NOW()
                ORDER BY b.created_at DESC, b.id DESC
                LIMIT 1
            ");
            if ($stmtBo && ($bo = $stmtBo->fetch())) {
                $entradas[] = $bo;
            }

            // 3. Último inventário com incremento ou conciliação positiva
            $stmtInv = $pdo->query("
                SELECT inv.id, inv.created_at, inv.diferenca AS quantidade, p.nome AS produto_nome, u.nome AS usuario_nome,
                       'inventario' AS tipo,
                       CONCAT('Inventário: ', p.nome) AS descricao,
                       inv.diferenca AS quantidade,
                       'Ajuste de Inventário' AS canal
                FROM inventarios_estoque_historico inv
                LEFT JOIN produtos p ON p.id = inv.produto_id
                LEFT JOIN usuarios u ON u.id = inv.usuario_id
                WHERE inv.diferenca > 0 AND inv.created_at <= NOW()
                ORDER BY inv.created_at DESC, inv.id DESC
                LIMIT 1
            ");
            if ($stmtInv && ($inv = $stmtInv->fetch())) {
                $entradas[] = $inv;
            }

            if (empty($entradas)) {
                return null;
            }

            // Filtra entradas caso haja relógio do MySQL adiantado em relação ao PHP
            $limiteTimestamp = time() + 120;
            $entradasValidas = array_filter($entradas, function($item) use ($limiteTimestamp) {
                $ts = strtotime($item['created_at']);
                return ($ts !== false && $ts <= $limiteTimestamp);
            });

            if (empty($entradasValidas)) {
                $entradasValidas = $entradas;
            }

            // Ordena pela data/hora mais recente com desempate por id
            usort($entradasValidas, function($a, $b) {
                $diff = strtotime($b['created_at']) <=> strtotime($a['created_at']);
                if ($diff !== 0) {
                    return $diff;
                }
                return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
            });

            $recente = array_values($entradasValidas)[0];
            $recente['data_formatada'] = date('d/m/Y H:i', strtotime($recente['created_at']));
            $recente['tempo_relativo'] = self::calcularTempoRelativo($recente['created_at']);

            return $recente;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Extrai o fator numérico de unidades por pacote/caixa
     * @param string $pacotePadrao
     * @param string $descricao
     * @return int
     */
    public static function extrairFatorPacote(string $pacotePadrao, string $descricao = ''): int
    {
        if (preg_match('/(?:c\/\s*|c\s+)(\d+)/i', $pacotePadrao, $matches)) {
            return max(1, (int)$matches[1]);
        }
        if (preg_match('/^\s*(\d+)\s*$/', $pacotePadrao, $matches)) {
            return max(1, (int)$matches[1]);
        }
        if ($descricao !== '') {
            if (preg_match('/(?:SH|CX|FARDO)?\s*C\/?\s*(\d+)/i', $descricao, $matches)) {
                return max(1, (int)$matches[1]);
            }
        }
        return 1;
    }

    /**
     * Analisa o conteúdo de um CSV de contagem/balanço de estoque gerado pelo app externo
     * @param string $conteudoCsv
     * @param bool $tratarCaixaComoUnidade Se true, 1 caixa = 1 unidade direta (ajuste solicitado)
     * @return array
     */
    public static function analisarPreviaCsvContagem(string $conteudoCsv, bool $tratarCaixaComoUnidade = true): array
    {
        // Remove BOM UTF-8
        $conteudo = ltrim($conteudoCsv, "\xEF\xBB\xBF");
        $linhas = explode("\n", str_replace(["\r\n", "\r"], "\n", $conteudo));
        $linhas = array_values(array_filter($linhas, fn($l) => trim($l) !== ''));

        if (empty($linhas)) {
            throw new \InvalidArgumentException("O arquivo CSV enviado está vazio.");
        }

        // Detecta delimitador (; ou ,)
        $primeiraLinha = $linhas[0];
        $delimitador = (substr_count($primeiraLinha, ';') >= substr_count($primeiraLinha, ',')) ? ';' : ',';

        // Cabeçalho
        $cabecalhoRaw = str_getcsv($linhas[0], $delimitador, '"', "\\");
        $mapColunas = [];
        foreach ($cabecalhoRaw as $idx => $nomeCol) {
            $colNormalizada = strtolower(trim($nomeCol));
            if ($colNormalizada === 'sku' || $colNormalizada === 'codigo') {
                $mapColunas['sku'] = $idx;
            } elseif (in_array($colNormalizada, ['qtd_caixas', 'qtd caixas', 'caixas', 'qtdcaixas'], true)) {
                $mapColunas['qtd_caixas'] = $idx;
            } elseif (in_array($colNormalizada, ['qtd_avulsas', 'qtd avulsas', 'avulsas', 'qtdavulsas', 'unidades'], true)) {
                $mapColunas['qtd_avulsas'] = $idx;
            } elseif (in_array($colNormalizada, ['descricao', 'descrição', 'produto', 'nome'], true)) {
                $mapColunas['descricao'] = $idx;
            } elseif (in_array($colNormalizada, ['codigo_barras', 'ean', 'barras'], true)) {
                $mapColunas['codigo_barras'] = $idx;
            }
        }

        if (!isset($mapColunas['sku'])) {
            throw new \InvalidArgumentException("Coluna obrigatória 'SKU' não localizada no cabeçalho do arquivo CSV.");
        }

        $idxSku = $mapColunas['sku'];
        $idxCaixas = $mapColunas['qtd_caixas'] ?? null;
        $idxAvulsas = $mapColunas['qtd_avulsas'] ?? null;
        $idxDesc = $mapColunas['descricao'] ?? null;

        $pdo = Database::getConnection();
        $stmtBuscaProd = $pdo->prepare("
            SELECT id, codigo, nome, foto_url, pacote_padrao, produto_pai_id 
            FROM produtos 
            WHERE codigo = :codigo AND deleted_at IS NULL
            LIMIT 1
        ");

        $stmtEstoque = $pdo->prepare("
            SELECT quantidade_total, quantidade_reservada_gestao 
            FROM estoque_lojinha 
            WHERE produto_id = :produto_id
            LIMIT 1
        ");

        $agrupados = [];
        $desconhecidos = [];
        $totalLinhasValidas = 0;

        for ($i = 1; $i < count($linhas); $i++) {
            $linhaTxt = trim($linhas[$i]);
            if ($linhaTxt === '') {
                continue;
            }

            $colunas = str_getcsv($linhaTxt, $delimitador, '"', "\\");
            $sku = trim((string)($colunas[$idxSku] ?? ''));
            if ($sku === '') {
                continue;
            }

            $totalLinhasValidas++;
            $descricaoCsv = $idxDesc !== null ? trim((string)($colunas[$idxDesc] ?? '')) : '';
            $qtdCaixas = $idxCaixas !== null ? max(0, (int)trim((string)($colunas[$idxCaixas] ?? '0'))) : 0;
            $qtdAvulsas = $idxAvulsas !== null ? max(0, (int)trim((string)($colunas[$idxAvulsas] ?? '0'))) : 0;

            // Busca produto no banco
            $stmtBuscaProd->execute(['codigo' => $sku]);
            $produto = $stmtBuscaProd->fetch(\PDO::FETCH_ASSOC);

            if (!$produto) {
                if (!isset($desconhecidos[$sku])) {
                    $desconhecidos[$sku] = [
                        'sku' => $sku,
                        'descricao_csv' => $descricaoCsv,
                        'qtd_caixas' => 0,
                        'qtd_avulsas' => 0,
                        'linhas' => 0
                    ];
                }
                $desconhecidos[$sku]['qtd_caixas'] += $qtdCaixas;
                $desconhecidos[$sku]['qtd_avulsas'] += $qtdAvulsas;
                $desconhecidos[$sku]['linhas']++;
                continue;
            }

            // Resolução de SKU Acumulador / Pai
            $produtoAlvoId = Produto::obterIdAcumulador((int)$produto['id']);
            $produtoAlvo = $produto;
            $acumuladoEmPai = false;

            if ($produtoAlvoId !== (int)$produto['id']) {
                $produtoPai = Produto::buscarPorId($produtoAlvoId);
                if ($produtoPai) {
                    $produtoAlvo = $produtoPai;
                    $acumuladoEmPai = true;
                }
            }

            $pidAlvo = (int)$produtoAlvo['id'];

            // Cálculo do Fator e Unidades
            if ($tratarCaixaComoUnidade) {
                // Ajuste momentâneo solicitado pelo usuário: 1 caixa = 1 unidade direta
                $fator = 1;
                $unidadesLinha = $qtdCaixas + $qtdAvulsas;
            } else {
                // Modo padrão de fator do pacote
                $fator = self::extrairFatorPacote((string)($produto['pacote_padrao'] ?? ''), $descricaoCsv);
                $unidadesLinha = ($qtdCaixas * $fator) + $qtdAvulsas;
            }

            if (!isset($agrupados[$pidAlvo])) {
                $stmtEstoque->execute(['produto_id' => $pidAlvo]);
                $est = $stmtEstoque->fetch(\PDO::FETCH_ASSOC);
                $saldoAtual = (int)($est['quantidade_total'] ?? 0);
                $reservaAtual = (int)($est['quantidade_reservada_gestao'] ?? 0);

                $agrupados[$pidAlvo] = [
                    'produto_id' => $pidAlvo,
                    'sku' => (string)$produtoAlvo['codigo'],
                    'nome' => (string)$produtoAlvo['nome'],
                    'foto_url' => (string)($produtoAlvo['foto_url'] ?? ''),
                    'pacote_padrao' => (string)($produtoAlvo['pacote_padrao'] ?? 'Unidade'),
                    'fator_calculado' => $fator,
                    'qtd_caixas' => 0,
                    'qtd_avulsas' => 0,
                    'unidades_calculadas' => 0,
                    'saldo_atual' => $saldoAtual,
                    'reserva_atual' => $reservaAtual,
                    'acumulado_em_pai' => $acumuladoEmPai,
                    'skus_originais' => []
                ];
            }

            $agrupados[$pidAlvo]['qtd_caixas'] += $qtdCaixas;
            $agrupados[$pidAlvo]['qtd_avulsas'] += $qtdAvulsas;
            $agrupados[$pidAlvo]['unidades_calculadas'] += $unidadesLinha;
            if (!in_array($sku, $agrupados[$pidAlvo]['skus_originais'], true)) {
                $agrupados[$pidAlvo]['skus_originais'][] = $sku;
            }
        }

        // Calcula diferenças para a prévia
        $itensPrevia = [];
        $totalUnidades = 0;
        foreach ($agrupados as $pid => $item) {
            $novoSaldo = $item['unidades_calculadas'];
            $item['novo_saldo'] = $novoSaldo;
            $item['diferenca'] = $novoSaldo - $item['saldo_atual'];
            $totalUnidades += $novoSaldo;
            $itensPrevia[] = $item;
        }

        // Ordena os itens da prévia por nome do produto
        usort($itensPrevia, fn($a, $b) => strcmp($a['nome'], $b['nome']));

        return [
            'status' => 'success',
            'itens' => $itensPrevia,
            'desconhecidos' => array_values($desconhecidos),
            'resumo' => [
                'total_linhas_csv' => $totalLinhasValidas,
                'total_skus_reconhecidos' => count($itensPrevia),
                'total_skus_desconhecidos' => count($desconhecidos),
                'total_unidades' => $totalUnidades,
                'tratar_caixa_como_unidade' => $tratarCaixaComoUnidade
            ]
        ];
    }

    /**
     * Processa a importação definitiva do CSV de contagem externa
     * @param string $conteudoCsv
     * @param int $gestorId
     * @param bool $zerarAntes Se true, zera o estoque antes de carregar o novo balanço
     * @param bool $tratarCaixaComoUnidade Se true, 1 caixa = 1 unidade direta
     * @param string $nomeArquivo
     * @return array
     */
    public static function processarImportacaoContagemCsv(
        string $conteudoCsv,
        int $gestorId,
        bool $zerarAntes = true,
        bool $tratarCaixaComoUnidade = true,
        string $nomeArquivo = 'contagem_repack.csv'
    ): array {
        $previa = self::analisarPreviaCsvContagem($conteudoCsv, $tratarCaixaComoUnidade);
        $itens = $previa['itens'] ?? [];

        if (empty($itens)) {
            throw new \InvalidArgumentException("Nenhum produto reconhecido no CSV para importação.");
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $pidsImportados = array_column($itens, 'produto_id');

            // 1. Se for para zerar o estoque antes (Payload Limpo)
            if ($zerarAntes) {
                // Localiza produtos com saldo positivo que não estão no CSV para auditoria de zeramento
                $stmtZerados = $pdo->query("
                    SELECT el.produto_id, el.quantidade_total, el.quantidade_reservada_gestao, p.nome, p.codigo
                    FROM estoque_lojinha el
                    JOIN produtos p ON p.id = el.produto_id
                    WHERE el.quantidade_total > 0
                ");
                $produtosComSaldo = $stmtZerados->fetchAll(\PDO::FETCH_ASSOC);

                $stmtHistZeramento = $pdo->prepare("
                    INSERT INTO inventarios_estoque_historico (
                        produto_id, usuario_id, saldo_anterior, novo_saldo, diferenca,
                        tipo_operacao, detalhes_contagem, motivo, created_at
                    ) VALUES (
                        :produto_id, :usuario_id, :saldo_anterior, 0, :diferenca,
                        'substituicao', :detalhes, :motivo, NOW()
                    )
                ");

                foreach ($produtosComSaldo as $prodZero) {
                    $pidZero = (int)$prodZero['produto_id'];
                    // Se não estiver no CSV atual, zera e grava no histórico
                    if (!in_array($pidZero, $pidsImportados, true)) {
                        $saldoAnt = (int)$prodZero['quantidade_total'];
                        $stmtHistZeramento->execute([
                            'produto_id' => $pidZero,
                            'usuario_id' => $gestorId,
                            'saldo_anterior' => $saldoAnt,
                            'diferenca' => -$saldoAnt,
                            'detalhes' => "Zeramento geral prévio ({$nomeArquivo})",
                            'motivo' => "Zeramento de estoque por importação de contagem limpa: {$nomeArquivo}"
                        ]);
                    }
                }

                // Zera todos os saldos em estoque_lojinha
                $pdo->exec("
                    UPDATE estoque_lojinha 
                    SET quantidade_total = 0, 
                        quantidade_reservada_gestao = 0, 
                        updated_at = NOW()
                ");
            }

            // 2. Aplica as novas contagens para os itens reconhecidos
            $stmtUpsert = $pdo->prepare("
                INSERT INTO estoque_lojinha (produto_id, quantidade_total, quantidade_reservada_gestao, updated_at)
                VALUES (:produto_id, :novo_saldo, :nova_reserva, NOW())
                ON DUPLICATE KEY UPDATE
                    quantidade_total = :novo_saldo_up,
                    quantidade_reservada_gestao = :nova_reserva_up,
                    updated_at = NOW()
            ");

            $stmtHist = $pdo->prepare("
                INSERT INTO inventarios_estoque_historico (
                    produto_id, usuario_id, saldo_anterior, novo_saldo, diferenca,
                    tipo_operacao, detalhes_contagem, motivo, created_at
                ) VALUES (
                    :produto_id, :usuario_id, :saldo_anterior, :novo_saldo, :diferenca,
                    'substituicao', :detalhes_contagem, :motivo, NOW()
                )
            ");

            $totalUnidadesImportadas = 0;
            $totalProdutosAtualizados = 0;

            foreach ($itens as $item) {
                $pid = (int)$item['produto_id'];
                $novoSaldo = max(0, (int)$item['unidades_calculadas']);
                $saldoAnterior = (int)$item['saldo_atual'];
                $reservaAtual = (int)$item['reserva_atual'];
                $novaReserva = min($reservaAtual, $novoSaldo);
                $diferenca = $novoSaldo - $saldoAnterior;

                $stmtUpsert->execute([
                    'produto_id' => $pid,
                    'novo_saldo' => $novoSaldo,
                    'nova_reserva' => $novaReserva,
                    'novo_saldo_up' => $novoSaldo,
                    'nova_reserva_up' => $novaReserva
                ]);

                $detalhesTxt = "Importação CSV Contagem: {$nomeArquivo} (" . 
                    ($tratarCaixaComoUnidade 
                        ? "{$item['qtd_caixas']} cx como un + {$item['qtd_avulsas']} av" 
                        : "{$item['qtd_caixas']} cx x fator {$item['fator_calculado']} + {$item['qtd_avulsas']} av") . ")";

                $stmtHist->execute([
                    'produto_id' => $pid,
                    'usuario_id' => $gestorId,
                    'saldo_anterior' => $saldoAnterior,
                    'novo_saldo' => $novoSaldo,
                    'diferenca' => $diferenca,
                    'detalhes_contagem' => mb_substr($detalhesTxt, 0, 255),
                    'motivo' => mb_substr("Balanço de estoque via importação de contagem externa: {$nomeArquivo}", 0, 255)
                ]);

                $totalUnidadesImportadas += $novoSaldo;
                $totalProdutosAtualizados++;
            }

            $pdo->commit();

            return [
                'status' => 'success',
                'message' => "Importação concluída com sucesso! {$totalProdutosAtualizados} produto(s) atualizado(s), totalizando {$totalUnidadesImportadas} unidades em estoque." . 
                    ($zerarAntes ? " (O estoque prévio foi zerado)." : ""),
                'total_produtos' => $totalProdutosAtualizados,
                'total_unidades' => $totalUnidadesImportadas,
                'zerar_antes' => $zerarAntes,
                'tratar_caixa_como_unidade' => $tratarCaixaComoUnidade,
                'desconhecidos' => $previa['desconhecidos'] ?? []
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Gera o conteúdo CSV formatado para Microsoft Excel (UTF-8 com BOM, delimitador ';')
     * contendo a posição atual do estoque consolidado da Lojinha.
     *
     * @param array|null $estoqueGeral Lista opcional de itens (se null, consulta listarVisaoGeral)
     * @return string Conteúdo CSV pronto para download
     */
    public static function gerarConteudoCsvEstoque(?array $estoqueGeral = null): string
    {
        if (!class_exists('Produto')) {
            require_once __DIR__ . '/Produto.php';
        }

        if ($estoqueGeral === null) {
            $estoqueGeral = self::listarVisaoGeral();
        }

        $mapaCategorias = [
            'cervejas'      => 'Cervejas',
            'refrigerantes' => 'Refrigerantes',
            'aguas'         => 'Águas',
            'energeticos'   => 'Energéticos',
            'sucos'         => 'Sucos e Chás',
            'outros'        => 'Outros',
        ];

        $sanitizarCelula = static function (string $valor): string {
            $valor = str_replace(["\r\n", "\r", "\n"], ' ', trim($valor));
            if ($valor !== '' && in_array($valor[0], ['=', '+', '-', '@'], true)) {
                return "'" . $valor;
            }
            return $valor;
        };

        $stream = fopen('php://temp', 'r+');
        // BOM UTF-8 para abertura imediata com acentuação correta no Microsoft Excel
        fwrite($stream, "\xEF\xBB\xBF");

        fputcsv($stream, [
            'SKU',
            'Produto',
            'Categoria',
            'Embalagem Padrão',
            'Saldo Físico Total',
            'Reserva Gestão (Oculta)',
            'Disponível para Venda',
            'SKUs Agrupados (Sortidos)'
        ], ';', '"', '\\');

        foreach ($estoqueGeral as $item) {
            $nomeProduto = (string)($item['nome'] ?? '');
            $slugCat = Produto::categorizarBebida($nomeProduto);
            $categoriaLabel = $mapaCategorias[$slugCat] ?? 'Outros';

            $skusAcumulados = '';
            if (!empty($item['skus_acumulados'])) {
                $skusAcumulados = str_replace(';;;', ' | ', (string)$item['skus_acumulados']);
            }

            $total = (int)($item['quantidade_total'] ?? 0);
            $reserva = (int)($item['quantidade_reservada_gestao'] ?? 0);
            $disponivel = isset($item['saldo_disponivel'])
                ? (int)$item['saldo_disponivel']
                : max(0, $total - $reserva);

            fputcsv($stream, [
                $sanitizarCelula((string)($item['codigo'] ?? '')),
                $sanitizarCelula($nomeProduto),
                $categoriaLabel,
                $sanitizarCelula((string)($item['pacote_padrao'] ?? 'Unidade')),
                $total,
                $reserva,
                $disponivel,
                $sanitizarCelula($skusAcumulados)
            ], ';', '"', '\\');
        }

        rewind($stream);
        $csv = (string)stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
