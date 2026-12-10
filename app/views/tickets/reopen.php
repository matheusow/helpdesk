<?php
declare(strict_types=1);

/*
 * Help Desk JR - Reabrir chamado
 *
 * Esta página não tem tela própria. Recebe o formulário "Reabrir chamado"
 * da tela do chamado (tickets/view.php), grava e volta para o chamado.
 *
 * Regras conferidas no servidor:
 * - Só o solicitante do chamado ou o administrador (perfil lido do banco).
 * - Só chamados "Resolvido" ou "Fechado".
 * - Chamado recusado pelo supervisor não pode ser reaberto (abra um novo).
 * - O motivo é obrigatório (5 a 2.000 caracteres).
 * - Volta para "Em atendimento" se tinha técnico responsável; senão, "Aberto".
 *   As datas de resolução e fechamento são limpas.
 * - Registra no histórico (action = 'reopened') com o motivo.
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

$ticketId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!$ticketId || $ticketId < 1 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /app/views/tickets/index.php');
    exit;
}

$backUrl = '/app/views/tickets/view.php?id=' . $ticketId;

require_once '/home1/spgvt567/private_helpdesk/database.php';

function reopenFinish(string $type, string $message, string $url): never
{
    $_SESSION['ticket_view_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: ' . $url);
    exit;
}

$currentUserId = (int) $_SESSION['user']['id'];

// Perfil e situação atuais, direto do banco
try {
    $userStmt = $pdo->prepare('SELECT id, name, role, active FROM users WHERE id = :id LIMIT 1');
    $userStmt->execute(['id' => $currentUserId]);
    $dbUser = $userStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Erro ao carregar usuário ao reabrir: ' . $e->getMessage());
    reopenFinish('error', 'Não foi possível reabrir o chamado. Tente novamente.', $backUrl);
}

if (!$dbUser || (int) $dbUser['active'] !== 1) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$isAdmin = (string) $dbUser['role'] === 'admin';

// CSRF (o token é gerado na tela do chamado)
$sessionToken = $_SESSION['csrf_ticket_reopen'] ?? '';
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) || $sessionToken === '' ||
    !is_string($submittedToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    reopenFinish('error', 'Sessão do formulário inválida. Atualize a página e tente novamente.', $backUrl);
}

$reason = trim((string) ($_POST['reason'] ?? ''));

if (mb_strlen($reason) < 5) {
    reopenFinish('error', 'Para reabrir, conte o que voltou a acontecer.', $backUrl);
}

if (mb_strlen($reason) > 2000) {
    reopenFinish('error', 'O motivo deve ter no máximo 2.000 caracteres.', $backUrl);
}

try {
    $pdo->beginTransaction();

    // Trava o chamado durante a alteração
    $ticketStmt = $pdo->prepare('
        SELECT t.id, t.status, t.requester_id, t.assigned_to_id
        FROM tickets t
        WHERE t.id = :id
        LIMIT 1
        FOR UPDATE
    ');
    $ticketStmt->execute(['id' => $ticketId]);
    $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

    // Quem não é o solicitante nem admin nem fica sabendo que o chamado existe
    if (!$ticket || (!$isAdmin && (int) $ticket['requester_id'] !== $currentUserId)) {
        $pdo->rollBack();
        header('Location: /app/views/tickets/index.php');
        exit;
    }

    if (!in_array($ticket['status'], ['resolved', 'closed'], true)) {
        $pdo->rollBack();
        reopenFinish('info', 'Este chamado já está em andamento.', $backUrl);
    }

    $rejectedStmt = $pdo->prepare("
        SELECT COUNT(*) FROM ticket_history
        WHERE ticket_id = :ticket_id AND action = 'rejected'
    ");
    $rejectedStmt->execute(['ticket_id' => $ticketId]);

    if ((int) $rejectedStmt->fetchColumn() > 0) {
        $pdo->rollBack();
        reopenFinish('error', 'Chamados recusados pelo supervisor não podem ser reabertos. Abra um novo chamado.', $backUrl);
    }

    $newStatus = $ticket['assigned_to_id'] ? 'in_progress' : 'open';

    $pdo->prepare('
        UPDATE tickets
        SET status = :status,
            resolved_at = NULL,
            closed_at = NULL,
            updated_at = NOW()
        WHERE id = :id
    ')->execute(['status' => $newStatus, 'id' => $ticketId]);

    $pdo->prepare('
        INSERT INTO ticket_history (ticket_id, user_id, action, old_value, new_value, comment, created_at)
        VALUES (:ticket_id, :user_id, \'reopened\', :old_value, :new_value, :comment, NOW())
    ')->execute([
        'ticket_id' => $ticketId,
        'user_id' => $currentUserId,
        'old_value' => $ticket['status'],
        'new_value' => $newStatus,
        'comment' => $reason
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Erro ao reabrir chamado: ' . $e->getMessage());
    reopenFinish('error', 'Não foi possível reabrir o chamado. Verifique o log do sistema.', $backUrl);
}

$_SESSION['csrf_ticket_reopen'] = bin2hex(random_bytes(32));

reopenFinish('success', 'Chamado #' . $ticketId . ' reaberto. A equipe de TI vai receber de volta.', $backUrl);
