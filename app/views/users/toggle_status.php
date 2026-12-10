<?php
declare(strict_types=1);

/*
 * Help Desk JR - Inativar / reativar usuário
 *
 * Sem tela própria: recebe o pedido do menu ⋮ da lista de usuários,
 * grava e volta para a lista.
 *
 * Regras aplicadas no servidor:
 * - Somente admin e técnico.
 * - Ninguém altera o próprio status.
 * - Somente o admin altera o status de um administrador.
 * - Usuário inativo não consegue entrar no sistema (o login já confere o campo active).
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

$listUrl = '/app/views/users/index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $listUrl);
    exit;
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

function toggleFinish(string $query, string $url): never
{
    header('Location: ' . $url . '?' . $query);
    exit;
}

$loggedId = (int) $_SESSION['user']['id'];

// Confere perfil e situação atuais no banco
try {
    $meStmt = $pdo->prepare('SELECT role, active FROM users WHERE id = :id LIMIT 1');
    $meStmt->execute(['id' => $loggedId]);
    $me = $meStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Erro ao carregar usuário logado (status): ' . $e->getMessage());
    toggleFinish('status_error=1', $listUrl);
}

if (!$me || !(bool) $me['active']) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$loggedRole = (string) $me['role'];

if (!in_array($loggedRole, ['admin', 'technician'], true)) {
    http_response_code(403);
    exit('Acesso negado.');
}

// Validação CSRF (token gerado na lista de usuários)
$sessionToken = $_SESSION['csrf_users'] ?? '';
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) || $sessionToken === '' ||
    !is_string($submittedToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    toggleFinish('status_error=csrf', $listUrl);
}

$targetId = (int) ($_POST['user_id'] ?? 0);
$newActive = (string) ($_POST['active'] ?? '');

if ($targetId <= 0 || !in_array($newActive, ['0', '1'], true)) {
    toggleFinish('status_error=1', $listUrl);
}

if ($targetId === $loggedId) {
    toggleFinish('status_error=self', $listUrl);
}

try {
    $targetStmt = $pdo->prepare('SELECT id, role FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute(['id' => $targetId]);
    $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

    if (!$target) {
        toggleFinish('status_error=1', $listUrl);
    }

    if ($target['role'] === 'admin' && $loggedRole !== 'admin') {
        toggleFinish('status_error=admin', $listUrl);
    }

    $updateStmt = $pdo->prepare('
        UPDATE users
        SET active = :active,
            updated_at = NOW()
        WHERE id = :id
    ');

    $updateStmt->execute([
        'active' => (int) $newActive,
        'id' => $targetId
    ]);

} catch (Throwable $e) {
    error_log('Erro ao alterar status do usuário: ' . $e->getMessage());
    toggleFinish('status_error=1', $listUrl);
}

toggleFinish('status_updated=' . ($newActive === '1' ? 'activated' : 'inactivated'), $listUrl);
