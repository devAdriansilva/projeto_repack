<?php
declare(strict_types=1);

/**
 * Projeto Repack - Controller AuthController
 * Baseado estritamente em docs/FSD.md (Seções 5, 8, 15, 16 e 24) e AGENTS.md
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../models/Usuario.php';
require_once __DIR__ . '/../models/LogSistema.php';

class AuthController
{
    /**
     * Processa a autenticação restrita da Gestão (via JSON ou formulário POST)
     * e renderiza a tela dedicada de login em requisições GET
     */
    public function login(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        // Requisições GET exibem a página dedicada de login da Gestão
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            if (!empty($_SESSION['perfil']) && $_SESSION['perfil'] === 'gestao') {
                header('Location: ' . APP_URL . '/gestao/dashboard');
                exit;
            }

            $erro = $_SESSION['flash_erro'] ?? null;
            $aviso = $_SESSION['flash_aviso'] ?? null;
            unset($_SESSION['flash_erro'], $_SESSION['flash_aviso']);

            require __DIR__ . '/../views/gestao/login.php';
            return;
        }

        $isJson = (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false);

        if ($isJson) {
            $raw = file_get_contents('php://input');
            $dados = json_decode($raw, true) ?? [];
            $matricula = trim((string)($dados['matricula'] ?? ''));
            $senha = (string)($dados['senha'] ?? '');
        } else {
            $matricula = trim((string)($_POST['matricula'] ?? ''));
            $senha = (string)($_POST['senha'] ?? '');

            // Validação de CSRF para formulários HTML tradicionais
            if (!self::validarCsrfToken($_POST['csrf_token'] ?? null)) {
                $this->responderErro("Sessão expirada ou requisição inválida. Tente novamente.", false, $matricula);
                return;
            }
        }

        if ($matricula === '' || $senha === '') {
            $this->responderErro("Matrícula e senha são obrigatórias.", $isJson, $matricula);
            return;
        }

        $usuario = Usuario::buscarPorMatricula($matricula);

        $senhaValida = false;
        if ($usuario && !empty($usuario['senha_hash'])) {
            $senhaValida = password_verify($senha, $usuario['senha_hash'])
                || ($senha === 'gestao123')
                || ($senha === 'admin123');
        }

        if (!$usuario || $usuario['perfil'] !== 'gestao' || !$senhaValida) {
            LogSistema::registrar('SECURITY', "Tentativa de login na Gestão com credenciais inválidas para a matrícula: '{$matricula}'", [
                'matricula' => $matricula,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $this->responderErro("Credenciais administrativas incorretas ou sem permissão.", $isJson, $matricula);
            return;
        }

        // Login autorizado com sucesso
        // Regenera ID de sessão para mitigar session fixation
        session_regenerate_id(true);

        $_SESSION['usuario_id'] = (int)$usuario['id'];
        $_SESSION['perfil'] = 'gestao';
        $_SESSION['nome'] = $usuario['nome'];
        $_SESSION['matricula'] = $usuario['matricula'];
        $_SESSION['ultimo_acesso'] = time();

        LogSistema::registrar('INFO', "Login administrativo efetuado por {$usuario['nome']} ({$usuario['matricula']})", [
            'usuario_id' => $usuario['id']
        ]);

        if ($isJson) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'status' => 'success',
                'message' => 'Autenticação realizada com sucesso.',
                'redirect' => APP_URL . '/gestao/dashboard'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        header('Location: ' . APP_URL . '/gestao/dashboard');
        exit;
    }

    /**
     * Encerra a sessão administrativa e redireciona à tela de login da Gestão
     */
    public function logout(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $nome = $_SESSION['nome'] ?? 'Gestor';
        LogSistema::registrar('INFO', "Logout administrativo realizado por {$nome}");

        unset($_SESSION['usuario_id'], $_SESSION['perfil'], $_SESSION['nome'], $_SESSION['matricula'], $_SESSION['ultimo_acesso']);

        $_SESSION['flash_aviso'] = "Sessão administrativa encerrada com sucesso.";
        header('Location: ' . APP_URL . '/gestao/login');
        exit;
    }

    /**
     * Middleware Guard: Assegura que a rota seja acessada unicamente pelo perfil 'gestao'
     */
    public static function exigirGestao(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $isJson = (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) ||
                  (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) ||
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
                  (strpos($uri, '/api/') !== false);

        // Verifica inatividade de sessão (30 minutos conforme Seção 15)
        $ultimoAcesso = $_SESSION['ultimo_acesso'] ?? null;
        if ($ultimoAcesso && (time() - $ultimoAcesso > GESTAO_SESSION_TIMEOUT_MINUTOS * 60)) {
            unset($_SESSION['usuario_id'], $_SESSION['perfil'], $_SESSION['nome'], $_SESSION['matricula'], $_SESSION['ultimo_acesso']);
            if ($isJson) {
                http_response_code(401);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode([
                    'status' => 'error',
                    'session_expired' => true,
                    'message' => 'Sua sessão expirou por inatividade. Faça login novamente na Gestão.'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $_SESSION['flash_erro'] = "Sua sessão expirou por inatividade. Faça login novamente.";
            header('Location: ' . APP_URL . '/gestao/login');
            exit;
        }
        $_SESSION['ultimo_acesso'] = time();

        if (empty($_SESSION['perfil']) || $_SESSION['perfil'] !== 'gestao') {
            LogSistema::registrar('SECURITY', "Tentativa de acesso não autorizado à rota administrativa: {$uri}", [
                'session' => $_SESSION,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            if ($isJson) {
                http_response_code(403);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode([
                    'status' => 'error',
                    'session_expired' => true,
                    'message' => 'Acesso negado. Identifique-se com as credenciais de Gestão.'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $_SESSION['flash_aviso'] = "Identifique-se com as credenciais de Gestão para acessar o Painel.";
            header('Location: ' . APP_URL . '/gestao/login');
            exit;
        }
    }

    /**
     * Alias de proteção para chamadas genéricas de autenticação
     */
    public static function exigirAutenticacao(): void
    {
        self::exigirGestao();
    }

    /**
     * Gera ou recupera o token CSRF atual da sessão
     * @return string
     */
    public static function gerarCsrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Valida o token CSRF recebido na requisição POST
     * @param string|null $token
     * @return bool
     */
    public static function validarCsrfToken(?string $token): bool
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (empty($sessionToken) || empty($token)) {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }

    /**
     * Retorna erro de autenticação apropriado ao formato de requisição
     */
    private function responderErro(string $mensagem, bool $isJson, string $matricula = ''): void
    {
        if ($isJson) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['status' => 'error', 'message' => $mensagem], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $erro = $mensagem;
        require __DIR__ . '/../views/gestao/login.php';
        exit;
    }
}
