<?php
declare(strict_types=1);

/*
 * Help Desk JR - Processa aprovação ou recusa de chamado
 *
 * Esta página não tem tela própria. Ela recebe a decisão enviada pelo
 * pop-up "Analisar" da listagem (tickets/index.php), grava e volta para a listagem.
 *
 * Regras aplicadas no servidor:
 * - Somente supervisor pode decidir.
 * - Somente chamados "pending_approval" de unidades ativas vinculadas a ele.
 * - Aceitar: pending_approval -> open; histórico "approved".
 * - Recusar: justificativa obrigatória; pending_approval -> closed com closed_at;
 *   histórico "rejected" com a justificativa em comment.
 * - Tudo em transação, com unidade e status conferidos no próprio UPDATE.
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

// Verifica autenticação
if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

$listUrl = '/app/views/tickets/index.php';

// Acesso direto pelo navegador: volta para a listagem
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $listUrl);
    exit;
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

function approvalsFinish(string $type, string $message, string $url): never
{
    $_SESSION['tickets_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: ' . $url);
    exit;
}

$currentUserId = (int) $_SESSION['user']['id'];

// Confere o usuário direto no banco (perfil e situação atuais)
try {
    $userStmt = $pdo->prepare('
        SELECT id, role, active
        FROM users
        WHERE id = :id
        LIMIT 1
    ');
    $userStmt->execute(['id' => $currentUserId]);
    $dbUser = $userStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Erro ao carregar usuário na aprovação: ' . $e->getMessage());
    approvalsFinish('error', 'Não foi possível registrar a decisão. Tente novamente.', $listUrl);
}

if (!$dbUser || !(bool) $dbUser['active']) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

// Somente supervisor aprova ou recusa
if ((string) $dbUser['role'] !== 'supervisor') {
    http_response_code(403);
    exit('Acesso negado. Somente supervisores podem aprovar chamados.');
}

$action = (string) ($_POST['action'] ?? '');
$ticketId = (int) ($_POST['ticket_id'] ?? 0);
$reason = trim((string) ($_POST['reason'] ?? ''));

// Validação CSRF (o token é gerado na listagem)
$sessionToken = $_SESSION['csrf_approvals'] ?? '';
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) || $sessionToken === '' ||
    !is_string($submittedToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    approvalsFinish('error', 'Sessão do formulário inválida. Atualize a página e tente novamente.', $listUrl);
}

if (!in_array($action, ['approve', 'reject'], true) || $ticketId <= 0) {
    approvalsFinish('error', 'Solicitação inválida.', $listUrl);
}

if ($action === 'reject') {
    $reasonLength = mb_strlen($reason);

    if ($reasonLength < 10) {
        approvalsFinish('error', 'Chamado #' . $ticketId . ' não foi recusado: informe a justificativa com pelo menos 10 caracteres.', $listUrl);
    }

    if ($reasonLength > 2000) {
        approvalsFinish('error', 'Chamado #' . $ticketId . ' não foi recusado: a justificativa deve ter no máximo 2.000 caracteres.', $listUrl);
    }
}

try {
    $pdo->beginTransaction();

    $setSql = $action === 'approve'
        ? "t.status = 'open', t.updated_at = NOW()"
        : "t.status = 'closed', t.closed_at = NOW(), t.updated_at = NOW()";

    $updateStmt = $pdo->prepare("
        UPDATE tickets t
        SET $setSql
        WHERE t.id = :ticket_id
          AND t.status = 'pending_approval'
          AND EXISTS (
              SELECT 1
              FROM user_units uu
              INNER JOIN units u ON u.id = uu.unit_id
              WHERE uu.user_id = :supervisor_id
                AND uu.unit_id = t.unit_id
                AND u.active = 1
          )
    ");

    $updateStmt->execute([
        'ticket_id' => $ticketId,
        'supervisor_id' => $currentUserId
    ]);

    if ($updateStmt->rowCount() !== 1) {
        // Já decidido, inexistente ou de unidade não vinculada
        $pdo->rollBack();
        approvalsFinish('error', 'O chamado #' . $ticketId . ' não está mais aguardando aprovação ou não pertence às suas unidades.', $listUrl);
    }

    $historyStmt = $pdo->prepare('
        INSERT INTO ticket_history (
            ticket_id,
            user_id,
            action,
            old_value,
            new_value,
            comment,
            created_at
        ) VALUES (
            :ticket_id,
            :user_id,
            :action,
            :old_value,
            :new_value,
            :comment,
            NOW()
        )
    ');

    $historyStmt->execute([
        'ticket_id' => $ticketId,
        'user_id' => $currentUserId,
        'action' => $action === 'approve' ? 'approved' : 'rejected',
        'old_value' => 'pending_approval',
        'new_value' => $action === 'approve' ? 'open' : 'closed',
        'comment' => $action === 'approve'
            ? 'Chamado aprovado pelo supervisor e liberado para atendimento.'
            : $reason
    ]);

    $pdo->commit();

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Erro ao decidir aprovação do chamado: ' . $e->getMessage());
    approvalsFinish('error', 'Não foi possível registrar a decisão. Verifique o log do sistema.', $listUrl);
}

// Novo token após decisão gravada
$_SESSION['csrf_approvals'] = bin2hex(random_bytes(32));

approvalsFinish(
    'success',
    $action === 'approve'
        ? 'Chamado #' . $ticketId . ' aceito. Ele já está na fila de atendimento da TI.'
        : 'Chamado #' . $ticketId . ' recusado. A justificativa foi registrada no histórico.',
    $listUrl
);
