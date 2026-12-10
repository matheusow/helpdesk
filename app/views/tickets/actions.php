<?php
declare(strict_types=1);

/*
 * Help Desk JR - Atendimento do chamado (técnico e administrador)
 *
 * Esta página não tem tela própria. Recebe as ações enviadas pela tela
 * de detalhe (tickets/view.php), grava e volta para o chamado.
 *
 * Ações:
 * - close: o técnico responsável (ou admin) fecha o chamado, informando a
 *   solução aplicada (obrigatória). Status passa para "Fechado".
 *
 * - transfer: o técnico responsável (ou o admin) passa o chamado para outro
 *   técnico ou administrador ativo. Motivo opcional. Fica no histórico.
 *
 * - assume: o técnico (ou admin) assume o chamado. Se estiver "Aberto",
 *   passa para "Em atendimento". Registra em ticket_assignments e no histórico.
 * - update: muda o status (Em atendimento, Pendente, Resolvido) e/ou
 *   registra um comentário. Para marcar como Resolvido, a descrição da
 *   solução é obrigatória.
 *
 * Regras conferidas no servidor:
 * - Somente técnico ou administrador ativo (lido do banco).
 * - Não atua em chamados aguardando aprovação ou fechados.
 * - Técnico apenas assume o chamado. Mudança de status somente pelo administrador.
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

$ticketId = (int) ($_POST['ticket_id'] ?? 0);
$backUrl = $ticketId > 0
    ? '/app/views/tickets/view.php?id=' . $ticketId
    : '/app/views/tickets/index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /app/views/tickets/index.php');
    exit;
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

function actionsFinish(string $type, string $message, string $url): never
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
    error_log('Erro ao carregar usuário no atendimento: ' . $e->getMessage());
    actionsFinish('error', 'Não foi possível registrar a ação. Tente novamente.', $backUrl);
}

if (!$dbUser || (int) $dbUser['active'] !== 1) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$role = (string) $dbUser['role'];

if (!in_array($role, ['technician', 'admin'], true)) {
    http_response_code(403);
    exit('Acesso negado. Somente técnicos e administradores atendem chamados.');
}

$isAdmin = $role === 'admin';

// CSRF (o token é gerado na tela do chamado)
$sessionToken = $_SESSION['csrf_ticket_actions'] ?? '';
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) || $sessionToken === '' ||
    !is_string($submittedToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    actionsFinish('error', 'Sessão do formulário inválida. Atualize a página e tente novamente.', $backUrl);
}

$action = (string) ($_POST['action'] ?? '');

if (!in_array($action, ['assume', 'update', 'close', 'transfer'], true) || $ticketId <= 0) {
    actionsFinish('error', 'Solicitação inválida.', $backUrl);
}

$workableStatuses = ['open', 'in_progress', 'pending', 'resolved'];

try {
    $pdo->beginTransaction();

    // Trava o chamado durante a alteração
    $ticketStmt = $pdo->prepare('
        SELECT t.id, t.status, t.assigned_to_id, tech.name AS technician_name
        FROM tickets t
        LEFT JOIN users tech ON tech.id = t.assigned_to_id
        WHERE t.id = :id
        LIMIT 1
        FOR UPDATE
    ');
    $ticketStmt->execute(['id' => $ticketId]);
    $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

    if (!$ticket || !in_array($ticket['status'], $workableStatuses, true)) {
        $pdo->rollBack();
        actionsFinish('error', 'Este chamado não pode ser atendido no momento (aguardando aprovação ou fechado).', $backUrl);
    }

    $historyStmt = $pdo->prepare('
        INSERT INTO ticket_history (ticket_id, user_id, action, old_value, new_value, comment, created_at)
        VALUES (:ticket_id, :user_id, :action, :old_value, :new_value, :comment, NOW())
    ');

    $assignedToMe = (int) $ticket['assigned_to_id'] === $currentUserId;

    if ($action === 'assume') {

        if ($assignedToMe) {
            $pdo->rollBack();
            actionsFinish('info', 'Você já é o responsável por este chamado.', $backUrl);
        }

        if ($ticket['status'] === 'resolved') {
            $pdo->rollBack();
            actionsFinish('error', 'Este chamado já foi resolvido. Para reabrir, o responsável deve mudar o status.', $backUrl);
        }

        $newStatus = $ticket['status'] === 'open' ? 'in_progress' : $ticket['status'];

        // Encerra a atribuição anterior, se houver
        $pdo->prepare('
            UPDATE ticket_assignments
            SET unassigned_at = NOW()
            WHERE ticket_id = :ticket_id
              AND unassigned_at IS NULL
        ')->execute(['ticket_id' => $ticketId]);

        $pdo->prepare('
            INSERT INTO ticket_assignments (ticket_id, technician_id, assigned_by, assigned_at)
            VALUES (:ticket_id, :technician_id, :assigned_by, NOW())
        ')->execute([
            'ticket_id' => $ticketId,
            'technician_id' => $currentUserId,
            'assigned_by' => $currentUserId
        ]);

        $pdo->prepare('
            UPDATE tickets
            SET assigned_to_id = :technician_id,
                status = :status,
                updated_at = NOW()
            WHERE id = :id
        ')->execute([
            'technician_id' => $currentUserId,
            'status' => $newStatus,
            'id' => $ticketId
        ]);

        $historyStmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $currentUserId,
            'action' => 'assigned',
            'old_value' => $ticket['technician_name'],
            'new_value' => $dbUser['name'],
            'comment' => $ticket['technician_name']
                ? 'Chamado transferido de ' . $ticket['technician_name'] . ' para ' . $dbUser['name'] . '.'
                : 'Chamado assumido por ' . $dbUser['name'] . '.'
        ]);

        if ($newStatus !== $ticket['status']) {
            $historyStmt->execute([
                'ticket_id' => $ticketId,
                'user_id' => $currentUserId,
                'action' => 'status_changed',
                'old_value' => $ticket['status'],
                'new_value' => $newStatus,
                'comment' => null
            ]);
        }

        $pdo->commit();
        $_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));
        actionsFinish('success', 'Você assumiu o chamado #' . $ticketId . '.', $backUrl);
    }

    if ($action === 'transfer') {

        if (!$isAdmin && !$assignedToMe) {
            $pdo->rollBack();
            actionsFinish('error', 'Somente o técnico responsável ou o administrador pode transferir este chamado.', $backUrl);
        }

        if ($ticket['status'] === 'resolved') {
            $pdo->rollBack();
            actionsFinish('error', 'Este chamado já foi resolvido e não pode ser transferido.', $backUrl);
        }

        $targetId = (int) ($_POST['technician_id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if (mb_strlen($reason) > 1000) {
            $pdo->rollBack();
            actionsFinish('error', 'O motivo deve ter no máximo 1.000 caracteres.', $backUrl);
        }

        // Destino: técnico ou administrador ativo, diferente do responsável atual
        $targetStmt = $pdo->prepare("
            SELECT id, name
            FROM users
            WHERE id = :id
              AND active = 1
              AND role IN ('technician', 'admin')
            LIMIT 1
        ");
        $targetStmt->execute(['id' => $targetId]);
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

        if (!$target) {
            $pdo->rollBack();
            actionsFinish('error', 'Escolha um técnico ativo para receber o chamado.', $backUrl);
        }

        if ((int) $target['id'] === (int) $ticket['assigned_to_id']) {
            $pdo->rollBack();
            actionsFinish('info', $target['name'] . ' já é o responsável por este chamado.', $backUrl);
        }

        $newStatus = $ticket['status'] === 'open' ? 'in_progress' : $ticket['status'];

        $pdo->prepare('
            UPDATE ticket_assignments
            SET unassigned_at = NOW()
            WHERE ticket_id = :ticket_id
              AND unassigned_at IS NULL
        ')->execute(['ticket_id' => $ticketId]);

        $pdo->prepare('
            INSERT INTO ticket_assignments (ticket_id, technician_id, assigned_by, assigned_at)
            VALUES (:ticket_id, :technician_id, :assigned_by, NOW())
        ')->execute([
            'ticket_id' => $ticketId,
            'technician_id' => (int) $target['id'],
            'assigned_by' => $currentUserId
        ]);

        $pdo->prepare('
            UPDATE tickets
            SET assigned_to_id = :technician_id,
                status = :status,
                updated_at = NOW()
            WHERE id = :id
        ')->execute([
            'technician_id' => (int) $target['id'],
            'status' => $newStatus,
            'id' => $ticketId
        ]);

        $text = $ticket['technician_name']
            ? 'Chamado transferido de ' . $ticket['technician_name'] . ' para ' . $target['name']
            : 'Chamado encaminhado para ' . $target['name'];

        if ((int) $ticket['assigned_to_id'] !== $currentUserId) {
            $text .= ' por ' . $dbUser['name'];
        }

        $text .= '.';

        if ($reason !== '') {
            $text .= "\nMotivo: " . $reason;
        }

        $historyStmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $currentUserId,
            'action' => 'assigned',
            'old_value' => $ticket['technician_name'],
            'new_value' => $target['name'],
            'comment' => $text
        ]);

        if ($newStatus !== $ticket['status']) {
            $historyStmt->execute([
                'ticket_id' => $ticketId,
                'user_id' => $currentUserId,
                'action' => 'status_changed',
                'old_value' => $ticket['status'],
                'new_value' => $newStatus,
                'comment' => null
            ]);
        }

        $pdo->commit();
        $_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));
        actionsFinish('success', 'Chamado #' . $ticketId . ' transferido para ' . $target['name'] . '.', $backUrl);
    }

    if ($action === 'close') {

        if (!$isAdmin && !$assignedToMe) {
            $pdo->rollBack();
            actionsFinish('error', 'Somente o técnico responsável pode fechar este chamado. Clique em "Atender" primeiro.', $backUrl);
        }

        $solution = trim((string) ($_POST['solution'] ?? ''));

        if (mb_strlen($solution) < 5) {
            $pdo->rollBack();
            actionsFinish('error', 'Para fechar o chamado, descreva a solução aplicada.', $backUrl);
        }

        if (mb_strlen($solution) > 5000) {
            $pdo->rollBack();
            actionsFinish('error', 'A solução deve ter no máximo 5.000 caracteres.', $backUrl);
        }

        $pdo->prepare('
            UPDATE tickets
            SET status = \'closed\',
                resolved_at = COALESCE(resolved_at, NOW()),
                closed_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
        ')->execute(['id' => $ticketId]);

        $historyStmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $currentUserId,
            'action' => 'closed',
            'old_value' => $ticket['status'],
            'new_value' => 'closed',
            'comment' => $solution
        ]);

        $pdo->commit();
        $_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));
        actionsFinish('success', 'Chamado #' . $ticketId . ' fechado. A solução foi registrada no histórico.', $backUrl);
    }

    // action === 'update': mudança de status somente pelo administrador
    if (!$isAdmin) {
        $pdo->rollBack();
        actionsFinish('error', 'Somente o administrador pode alterar o status do chamado.', $backUrl);
    }

    $newStatus = (string) ($_POST['status'] ?? '');
    $comment = trim((string) ($_POST['comment'] ?? ''));

    if ($newStatus === '') {
        $newStatus = $ticket['status'];
    }

    if (!in_array($newStatus, ['in_progress', 'pending', 'resolved'], true) && $newStatus !== $ticket['status']) {
        $pdo->rollBack();
        actionsFinish('error', 'Status inválido.', $backUrl);
    }

    $statusChanged = $newStatus !== $ticket['status'];

    if (mb_strlen($comment) > 5000) {
        $pdo->rollBack();
        actionsFinish('error', 'O comentário deve ter no máximo 5.000 caracteres.', $backUrl);
    }

    if ($statusChanged && $newStatus === 'resolved' && mb_strlen($comment) < 5) {
        $pdo->rollBack();
        actionsFinish('error', 'Para marcar como resolvido, descreva a solução no comentário.', $backUrl);
    }

    if (!$statusChanged && $comment === '') {
        $pdo->rollBack();
        actionsFinish('error', 'Escolha um novo status ou escreva um comentário.', $backUrl);
    }

    if ($statusChanged) {
        if ($newStatus === 'resolved') {
            $sql = 'UPDATE tickets SET status = :status, resolved_at = NOW(), updated_at = NOW() WHERE id = :id';
        } else {
            // Reabrir um chamado resolvido limpa a data de resolução
            $sql = 'UPDATE tickets SET status = :status, resolved_at = NULL, updated_at = NOW() WHERE id = :id';
        }

        $pdo->prepare($sql)->execute(['status' => $newStatus, 'id' => $ticketId]);

        $historyStmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $currentUserId,
            'action' => 'status_changed',
            'old_value' => $ticket['status'],
            'new_value' => $newStatus,
            'comment' => $comment !== '' ? $comment : null
        ]);
    } else {
        $pdo->prepare('UPDATE tickets SET updated_at = NOW() WHERE id = :id')->execute(['id' => $ticketId]);

        $historyStmt->execute([
            'ticket_id' => $ticketId,
            'user_id' => $currentUserId,
            'action' => 'commented',
            'old_value' => null,
            'new_value' => null,
            'comment' => $comment
        ]);
    }

    $pdo->commit();

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Erro no atendimento do chamado: ' . $e->getMessage());
    actionsFinish('error', 'Não foi possível registrar a ação. Verifique o log do sistema.', $backUrl);
}

$_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));

actionsFinish(
    'success',
    $statusChanged
        ? 'Chamado #' . $ticketId . ' atualizado.'
        : 'Comentário registrado no chamado #' . $ticketId . '.',
    $backUrl
);
