<?php
declare(strict_types=1);

/**
 * Projeto Repack - Model Usuario
 * Baseado estritamente em docs/FSD.md
 */

require_once __DIR__ . '/../config/database.php';

class Usuario
{
    /**
     * Retorna todos os operadores ativos para seleção no quiosque da Urna Eletrônica
     * @return array
     */
    public static function listarOperadoresAtivos(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, matricula, nome, setor 
            FROM usuarios 
            WHERE perfil = 'operador' 
              AND ativo = 1 
              AND deleted_at IS NULL 
            ORDER BY nome ASC
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Retorna todos os colaboradores ativos
     * @return array
     */
    public static function listarTodos(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, matricula, nome, perfil, setor, tipo_acesso_lojinha, ativo, created_at
            FROM usuarios 
            WHERE deleted_at IS NULL 
            ORDER BY nome ASC
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Busca um usuário pelo ID
     * @param int $id
     * @return array|null
     */
    public static function buscarPorId(int $id): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, matricula, nome, senha_hash, pin_hash, perfil, setor, tipo_acesso_lojinha, ativo 
            FROM usuarios 
            WHERE id = :id 
              AND deleted_at IS NULL 
            LIMIT 1
        ");
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * Busca um usuário pela matrícula
     * @param string $matricula
     * @return array|null
     */
    public static function buscarPorMatricula(string $matricula): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, matricula, nome, senha_hash, pin_hash, perfil, setor, tipo_acesso_lojinha, ativo 
            FROM usuarios 
            WHERE matricula = :matricula 
              AND deleted_at IS NULL 
            LIMIT 1
        ");
        $stmt->execute(['matricula' => $matricula]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * Define ou atualiza o PIN de 4 dígitos do colaborador comprador
     * @param int $id
     * @param string $pin
     * @return bool
     */
    public static function definirPin(int $id, string $pin): bool
    {
        if (!preg_match('/^\d{4}$/', $pin)) {
            return false;
        }

        $hash = password_hash($pin, PASSWORD_DEFAULT);
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            UPDATE usuarios 
            SET pin_hash = :hash, updated_at = NOW() 
            WHERE id = :id AND deleted_at IS NULL
        ");
        return $stmt->execute(['hash' => $hash, 'id' => $id]);
    }

    /**
     * Verifica se o PIN informado confere com o PIN gravado do colaborador
     * @param int $id
     * @param string $pin
     * @return bool
     */
    public static function verificarPin(int $id, string $pin): bool
    {
        if (!preg_match('/^\d{4}$/', $pin)) {
            return false;
        }

        $usuario = self::buscarPorId($id);
        if (!$usuario || empty($usuario['pin_hash'])) {
            return false;
        }

        return password_verify($pin, $usuario['pin_hash']);
    }

    /**
     * Reseta o PIN de um colaborador (torna nulo para exigir autocadastro no próximo acesso)
     * @param int $id
     * @return bool
     */
    public static function resetarPin(int $id): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            UPDATE usuarios 
            SET pin_hash = NULL, updated_at = NOW() 
            WHERE id = :id AND deleted_at IS NULL
        ");
        return $stmt->execute(['id' => $id]);
    }

    /**
     * Lista todos os colaboradores para gestão de acesso e controle de PIN
     * @return array
     */
    public static function listarColaboradoresParaGestao(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT id, matricula, nome, perfil, setor, tipo_acesso_lojinha, ativo,
                   CASE WHEN pin_hash IS NOT NULL AND pin_hash != '' THEN 1 ELSE 0 END AS tem_pin,
                   updated_at
            FROM usuarios 
            WHERE deleted_at IS NULL 
            ORDER BY nome ASC
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Setores autorizados enxutos para parametrização de lotes de venda da lojinha
     */
    public const SETORES_LOTES_DISPONIVEIS = [
        'Administrativo',
        'Armazém',
        'Distribuição',
        'Puxada',
        'Vendas'
    ];

    /**
     * Retorna lista oficial e enxuta de setores autorizados para parametrização de lotes de venda
     * @return array
     */
    public static function listarSetores(): array
    {
        return self::SETORES_LOTES_DISPONIVEIS;
    }

    /**
     * Retorna a lista completa e unificada de todos os setores corporativos existentes no sistema
     * @return array
     */
    public static function listarTodosSetores(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query("
            SELECT DISTINCT setor 
            FROM usuarios 
            WHERE deleted_at IS NULL 
              AND setor IS NOT NULL 
              AND TRIM(setor) != ''
            ORDER BY setor ASC
        ");
        $doBanco = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

        $padroes = [
            'Administrativo',
            'Armazém',
            'Diretoria',
            'Distribuição',
            'Financeiro',
            'Gente (RH)',
            'Logística',
            'Logística / Repack',
            'Produção',
            'Puxada',
            'Qualidade',
            'Repack',
            'Sala de Vendas',
            'Segurança',
            'Transporte',
            'Vendas'
        ];

        $todos = array_unique(array_filter(array_merge($doBanco, $padroes)));
        natcasesort($todos);
        return array_values($todos);
    }

    /**
     * Cria ou atualiza um colaborador no sistema
     * @param array $dados
     * @return int ID do colaborador criado ou atualizado
     * @throws \InvalidArgumentException Em caso de dados inválidos ou matrícula duplicada
     */
    public static function salvar(array $dados): int
    {
        $id = (int)($dados['id'] ?? 0);
        $matricula = strtoupper(trim((string)($dados['matricula'] ?? '')));
        $nome = trim((string)($dados['nome'] ?? ''));
        $setor = trim((string)($dados['setor'] ?? ''));
        $perfil = strtolower(trim((string)($dados['perfil'] ?? 'colaborador')));
        $tipoAcesso = strtolower(trim((string)($dados['tipo_acesso_lojinha'] ?? 'comum')));
        $ativo = isset($dados['ativo']) ? ((int)$dados['ativo'] === 1 ? 1 : 0) : 1;
        $pin = trim((string)($dados['pin'] ?? ''));
        $senha = trim((string)($dados['senha'] ?? ''));

        if ($matricula === '') {
            throw new \InvalidArgumentException('A matrícula do colaborador é obrigatória.');
        }
        if ($nome === '') {
            throw new \InvalidArgumentException('O nome completo do colaborador é obrigatório.');
        }
        if ($setor === '') {
            throw new \InvalidArgumentException('O setor do colaborador é obrigatório.');
        }

        $perfisValidos = ['colaborador', 'operador', 'gestao'];
        if (!in_array($perfil, $perfisValidos, true)) {
            $perfil = 'colaborador';
        }

        $tiposAcessoValidos = ['comum', 'setorial', 'master'];
        if (!in_array($tipoAcesso, $tiposAcessoValidos, true)) {
            $tipoAcesso = 'comum';
        }

        $pdo = Database::getConnection();

        // Checar unicidade de matrícula
        if ($id > 0) {
            $stmtCheca = $pdo->prepare("SELECT id FROM usuarios WHERE matricula = :matricula AND id != :id AND deleted_at IS NULL LIMIT 1");
            $stmtCheca->execute(['matricula' => $matricula, 'id' => $id]);
        } else {
            $stmtCheca = $pdo->prepare("SELECT id FROM usuarios WHERE matricula = :matricula AND deleted_at IS NULL LIMIT 1");
            $stmtCheca->execute(['matricula' => $matricula]);
        }
        if ($stmtCheca->fetch()) {
            throw new \InvalidArgumentException("A matrícula '{$matricula}' já pertence a outro colaborador cadastrado.");
        }

        if ($id > 0) {
            // Atualização de Colaborador Existente
            $campos = [
                'matricula = :matricula',
                'nome = :nome',
                'setor = :setor',
                'perfil = :perfil',
                'tipo_acesso_lojinha = :tipo_acesso',
                'ativo = :ativo'
            ];
            $params = [
                'matricula' => $matricula,
                'nome' => $nome,
                'setor' => $setor,
                'perfil' => $perfil,
                'tipo_acesso' => $tipoAcesso,
                'ativo' => $ativo,
                'id' => $id
            ];

            if ($pin !== '') {
                if (!preg_match('/^\d{4}$/', $pin)) {
                    throw new \InvalidArgumentException('O PIN deve conter exatamente 4 dígitos numéricos.');
                }
                $campos[] = 'pin_hash = :pin_hash';
                $params['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
            }

            if ($senha !== '') {
                if (strlen($senha) < 4) {
                    throw new \InvalidArgumentException('A senha deve conter ao menos 4 caracteres.');
                }
                $campos[] = 'senha_hash = :senha_hash';
                $params['senha_hash'] = password_hash($senha, PASSWORD_DEFAULT);
            }

            $sql = "UPDATE usuarios SET " . implode(', ', $campos) . ", updated_at = NOW() WHERE id = :id AND deleted_at IS NULL";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $id;
        } else {
            // Criação de Novo Colaborador
            $pinHash = null;
            if ($pin !== '') {
                if (!preg_match('/^\d{4}$/', $pin)) {
                    throw new \InvalidArgumentException('O PIN deve conter exatamente 4 dígitos numéricos.');
                }
                $pinHash = password_hash($pin, PASSWORD_DEFAULT);
            }

            $senhaHash = null;
            if ($senha !== '') {
                if (strlen($senha) < 4) {
                    throw new \InvalidArgumentException('A senha deve conter ao menos 4 caracteres.');
                }
                $senhaHash = password_hash($senha, PASSWORD_DEFAULT);
            }

            $stmt = $pdo->prepare("
                INSERT INTO usuarios (matricula, nome, setor, perfil, tipo_acesso_lojinha, ativo, pin_hash, senha_hash, created_at, updated_at)
                VALUES (:matricula, :nome, :setor, :perfil, :tipo_acesso, :ativo, :pin_hash, :senha_hash, NOW(), NOW())
            ");
            $stmt->execute([
                'matricula' => $matricula,
                'nome' => $nome,
                'setor' => $setor,
                'perfil' => $perfil,
                'tipo_acesso' => $tipoAcesso,
                'ativo' => $ativo,
                'pin_hash' => $pinHash,
                'senha_hash' => $senhaHash
            ]);
            return (int)$pdo->lastInsertId();
        }
    }

    /**
     * Move um ou múltiplos colaboradores para um novo setor de forma atômica
     * @param array $ids Array de IDs de usuários
     * @param string $novoSetor Nome do novo setor de destino
     * @return int Quantidade de colaboradores afetados
     */
    public static function moverSetorEmLote(array $ids, string $novoSetor): int
    {
        $novoSetor = trim($novoSetor);
        if ($novoSetor === '') {
            throw new \InvalidArgumentException('Informe o setor de destino.');
        }

        $idsValidos = array_values(array_filter(array_map('intval', $ids), fn($id) => $id > 0));
        if (empty($idsValidos)) {
            return 0;
        }

        $pdo = Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($idsValidos), '?'));

        $stmt = $pdo->prepare("
            UPDATE usuarios 
            SET setor = ?, updated_at = NOW() 
            WHERE id IN ({$placeholders}) AND deleted_at IS NULL
        ");

        $params = array_merge([$novoSetor], $idsValidos);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}
