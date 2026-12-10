<?php
declare(strict_types=1);

/*
 * Help Desk JR - Detalhe do chamado (somente leitura)
 * Mostra os dados do chamado, a descrição e o histórico.
 * Acesso (mesmas regras da listagem):
 * - admin: qualquer chamado.
 * - supervisor: chamados das unidades vinculadas a ele.
 * - technician: qualquer chamado, exceto os aguardando aprovação.
 * - collaborator: somente os próprios chamados.
 *
 * Conversa: quem vê o chamado pode trocar mensagens e anexos enquanto ele
 * não estiver fechado (gravação em tickets/comment.php).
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

require_once '/home1/spgvt567/private_helpdesk/database.php';

$currentUserId = (int) $_SESSION['user']['id'];

// Perfil e situação lidos do banco (vale mesmo se mudaram após o login)
$meStmt = $pdo->prepare('SELECT name, role, active FROM users WHERE id = :id LIMIT 1');
$meStmt->execute(['id' => $currentUserId]);
$me = $meStmt->fetch(PDO::FETCH_ASSOC);

if (!$me || (int) $me['active'] !== 1) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$currentUserRole = (string) $me['role'];
$currentUserName = (string) $me['name'];
$isAdmin = $currentUserRole === 'admin';
$isSupervisor = $currentUserRole === 'supervisor';
$isTechnician = $currentUserRole === 'technician';

function tvEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tvStatusLabel(string $status): string
{
    return [
        'open' => 'Aberto',
        'in_progress' => 'Em atendimento',
        'pending' => 'Pendente',
        'pending_approval' => 'Aguardando aprovação',
        'resolved' => 'Resolvido',
        'closed' => 'Fechado'
    ][$status] ?? $status;
}

function tvStatusClass(string $status): string
{
    return [
        'open' => 'open',
        'in_progress' => 'progress',
        'pending' => 'pending',
        'pending_approval' => 'approval',
        'resolved' => 'resolved',
        'closed' => 'closed'
    ][$status] ?? 'closed';
}

function tvPriorityLabel(string $priority): string
{
    return [
        'low' => 'Baixa',
        'normal' => 'Normal',
        'high' => 'Alta',
        'urgent' => 'Urgente'
    ][$priority] ?? $priority;
}

function tvRoleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Usuário';
}

function tvActionLabel(string $action): string
{
    return [
        'created' => 'Chamado aberto',
        'approved' => 'Aprovado pelo supervisor',
        'rejected' => 'Recusado pelo supervisor',
        'status_changed' => 'Status alterado',
        'assigned' => 'Chamado assumido',
        'unassigned' => 'Técnico removido',
        'commented' => 'Comentário',
        'resolved' => 'Chamado resolvido',
        'closed' => 'Chamado fechado',
        'reopened' => 'Chamado reaberto'
    ][$action] ?? ucfirst(str_replace('_', ' ', $action));
}

function tvDate(?string $value): string
{
    return $value ? date('d/m/Y \à\s H:i', strtotime($value)) : '—';
}

$ticketId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!$ticketId || $ticketId < 1) {
    header('Location: /app/views/tickets/index.php');
    exit;
}

// Busca o chamado aplicando o escopo do perfil
$where = ['t.id = :ticket_id'];
$params = ['ticket_id' => $ticketId];

if ($isSupervisor) {
    $where[] = 'EXISTS (
        SELECT 1 FROM user_units scope_uu
        WHERE scope_uu.user_id = :scope_supervisor_id
          AND scope_uu.unit_id = t.unit_id
    )';
    $params['scope_supervisor_id'] = $currentUserId;
} elseif ($isTechnician) {
    $where[] = "t.status <> 'pending_approval'";
} elseif (!$isAdmin) {
    $where[] = 't.requester_id = :current_user_requester';
    $params['current_user_requester'] = $currentUserId;
}

$ticket = null;
$history = [];
$attachments = [];
$pageError = '';

try {
    $stmt = $pdo->prepare('
        SELECT
            t.*,
            requester.name AS requester_name,
            requester.email AS requester_email,
            u.name AS unit_name,
            u.active AS unit_active,
            c.name AS category_name,
            tech.name AS technician_name
        FROM tickets t
        INNER JOIN users requester ON requester.id = t.requester_id
        LEFT JOIN units u ON u.id = t.unit_id
        LEFT JOIN categories c ON c.id = t.category_id
        LEFT JOIN users tech ON tech.id = t.assigned_to_id
        WHERE ' . implode(' AND ', $where) . '
        LIMIT 1
    ');
    $stmt->execute($params);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($ticket) {
        $historyStmt = $pdo->prepare('
            SELECT h.user_id, h.action, h.old_value, h.new_value, h.comment, h.created_at,
                   us.name AS user_name, us.role AS user_role
            FROM ticket_history h
            LEFT JOIN users us ON us.id = h.user_id
            WHERE h.ticket_id = :ticket_id
            ORDER BY h.created_at ASC, h.id ASC
        ');
        $historyStmt->execute(['ticket_id' => $ticketId]);
        $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

        $attachmentsStmt = $pdo->prepare('
            SELECT a.id, a.original_name, a.mime_type, a.file_size, a.created_at, us.name AS user_name
            FROM attachments a
            LEFT JOIN users us ON us.id = a.user_id
            WHERE a.ticket_id = :ticket_id
            ORDER BY a.id ASC
        ');
        $attachmentsStmt->execute(['ticket_id' => $ticketId]);
        $attachments = $attachmentsStmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('Erro ao carregar chamado: ' . $e->getMessage());
    $pageError = 'Não foi possível carregar o chamado. Tente novamente em instantes.';
}

// Separa a conversa (comentários) do restante do histórico
$conversation = [];
$timeline = [];
$attachmentsById = [];
$chatAttachmentIds = [];

foreach ($attachments as $att) {
    $attachmentsById[(int) $att['id']] = $att;
}

foreach ($history as $item) {
    if ($item['action'] !== 'commented') {
        $timeline[] = $item;
        continue;
    }

    // Anexos enviados junto com a mensagem ficam em new_value ("att:12,13")
    $item['attachment_list'] = [];
    $ref = (string) ($item['new_value'] ?? '');

    if (str_starts_with($ref, 'att:')) {
        foreach (explode(',', substr($ref, 4)) as $rawId) {
            $attId = (int) $rawId;
            if (isset($attachmentsById[$attId])) {
                $item['attachment_list'][] = $attachmentsById[$attId];
                $chatAttachmentIds[$attId] = true;
            }
        }
    }

    $conversation[] = $item;
}

// Na descrição aparecem só os anexos enviados na abertura
$openingAttachments = array_values(array_filter(
    $attachments,
    fn ($att) => !isset($chatAttachmentIds[(int) $att['id']])
));

// Quem vê o chamado pode conversar, enquanto ele não estiver fechado
$canComment = $ticket && $ticket['status'] !== 'closed';
$commentCsrf = '';

if ($canComment) {
    if (empty($_SESSION['csrf_ticket_comment'])) {
        $_SESSION['csrf_ticket_comment'] = bin2hex(random_bytes(32));
    }
    $commentCsrf = $_SESSION['csrf_ticket_comment'];
}

// Reabrir: o solicitante ou o admin, em chamado resolvido ou fechado que não foi recusado
$wasRejected = false;
foreach ($history as $item) {
    if ($item['action'] === 'rejected') {
        $wasRejected = true;
    }
}

$canReopen = $ticket
    && in_array($ticket['status'], ['resolved', 'closed'], true)
    && !$wasRejected
    && ($isAdmin || (int) $ticket['requester_id'] === $currentUserId);
$reopenCsrf = '';

if ($canReopen) {
    if (empty($_SESSION['csrf_ticket_reopen'])) {
        $_SESSION['csrf_ticket_reopen'] = bin2hex(random_bytes(32));
    }
    $reopenCsrf = $_SESSION['csrf_ticket_reopen'];
}

// Texto que não foi enviado por causa de algum erro
$commentDraft = (string) ($_SESSION['ticket_comment_draft'] ?? '');
unset($_SESSION['ticket_comment_draft']);

function tvAttSize(int $bytes): string
{
    return $bytes >= 1048576
        ? number_format($bytes / 1048576, 1, ',', '.') . ' MB'
        : max(1, (int) round($bytes / 1024)) . ' KB';
}

function tvInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];

    return mb_strtoupper(
        mb_substr($parts[0] ?? '', 0, 1) .
        (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '')
    ) ?: '?';
}

// Motivo da recusa (último registro "rejected")
$rejection = null;
foreach ($history as $item) {
    if ($item['action'] === 'rejected') {
        $rejection = $item;
    }
}

// Supervisor pode analisar se o chamado aguarda aprovação numa unidade ativa vinculada a ele
$canReview = false;
$approvalCsrf = '';

if ($ticket && $isSupervisor && $ticket['status'] === 'pending_approval' && (int) $ticket['unit_active'] === 1) {
    $canReview = true;

    if (empty($_SESSION['csrf_approvals'])) {
        $_SESSION['csrf_approvals'] = bin2hex(random_bytes(32));
    }
    $approvalCsrf = $_SESSION['csrf_approvals'];
}

// Atendimento: técnico e administrador, em chamados liberados (não aguardando aprovação e não fechados)
$canWork = $ticket
    && ($isTechnician || $isAdmin)
    && in_array($ticket['status'], ['open', 'in_progress', 'pending', 'resolved'], true);
$assignedToMe = $ticket && (int) $ticket['assigned_to_id'] === $currentUserId;
$canAssume = $canWork && !$assignedToMe && $ticket['status'] !== 'resolved';
// Mudança de status: somente administrador (técnico apenas assume o atendimento)
$canUpdate = $canWork && $isAdmin;
// Fechar o chamado: técnico responsável ou administrador
$canClose = $canWork && ($assignedToMe || $isAdmin);
// Transferir para outro técnico: técnico responsável ou administrador
$canTransfer = $canWork && $ticket['status'] !== 'resolved' && ($assignedToMe || $isAdmin);
$transferTargets = [];

if ($canTransfer) {
    try {
        $targetStmt = $pdo->prepare("
            SELECT id, name, role
            FROM users
            WHERE active = 1
              AND role IN ('technician', 'admin')
              AND id <> :me
            ORDER BY role = 'admin', name ASC
        ");
        $targetStmt->execute(['me' => $currentUserId]);

        foreach ($targetStmt->fetchAll(PDO::FETCH_ASSOC) as $target) {
            if ((int) $target['id'] !== (int) $ticket['assigned_to_id']) {
                $transferTargets[] = $target;
            }
        }
    } catch (Throwable $e) {
        error_log('Erro ao listar técnicos para transferência: ' . $e->getMessage());
    }

    $canTransfer = (bool) $transferTargets;
}

$actionsCsrf = '';

if ($canWork) {
    if (empty($_SESSION['csrf_ticket_actions'])) {
        $_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));
    }
    $actionsCsrf = $_SESSION['csrf_ticket_actions'];
}

// Mensagem de retorno das ações de atendimento
$viewFlash = $_SESSION['ticket_view_flash'] ?? null;
unset($_SESSION['ticket_view_flash']);

$requesterParts = $ticket ? (preg_split('/\s+/', trim((string) $ticket['requester_name'])) ?: []) : [];
$requesterInitials = mb_strtoupper(
    mb_substr($requesterParts[0] ?? '', 0, 1) .
    (count($requesterParts) > 1 ? mb_substr((string) end($requesterParts), 0, 1) : '')
);

if (!$ticket && $pageError === '') {
    http_response_code(404);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $ticket ? 'Chamado #' . (int) $ticket['id'] : 'Chamado' ?> | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .tv-layout [hidden] { display: none !important; }

        .tv-attachments { margin-top: 20px; padding-top: 18px; border-top: 1px solid var(--border-soft); }
        .tv-att-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; margin-top: 8px; }
        .tv-att {
            display: flex; flex-direction: column; overflow: hidden;
            border: 1px solid var(--border); border-radius: 10px;
            background: var(--surface, #fff); color: var(--text); text-decoration: none;
            transition: border-color .15s ease, box-shadow .15s ease;
        }
        .tv-att:hover { border-color: var(--border-strong, #cfccc4); box-shadow: 0 2px 8px rgba(0, 0, 0, .05); }
        .tv-att-thumb { position: relative; flex: 0 0 96px; height: 96px; overflow: hidden; display: grid; place-items: center; background: var(--surface-soft); color: #b03030; }
        .tv-att-thumb img { position: absolute; inset: 0; display: block; width: 100%; height: 100%; object-fit: cover; }
        .tv-att-thumb svg { width: 32px; height: 32px; }
        .tv-att-info { display: flex; flex-direction: column; gap: 2px; padding: 8px 10px; }
        .tv-att-name { overflow: hidden; font-size: 12px; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
        .tv-att-size { color: var(--muted); font-size: 11px; }

        .tv-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 320px;
            gap: 16px;
            align-items: start;
        }

        .tv-title-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin-top: 8px;
        }

        .tv-number {
            color: var(--muted);
            font-weight: 500;
        }

        .tv-description {
            margin: 0;
            color: var(--text);
            font-size: 14px;
            line-height: 1.65;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .tv-details {
            margin: 0;
        }

        .tv-details div {
            display: flex;
            justify-content: space-between;
            gap: 14px;
            padding: 11px 0;
            border-bottom: 1px solid var(--border-soft);
            font-size: 13px;
        }

        .tv-details div:last-child {
            border-bottom: 0;
        }

        .tv-details dt {
            color: var(--muted);
            white-space: nowrap;
        }

        .tv-details dd {
            margin: 0;
            color: var(--text);
            font-weight: 500;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .tv-requester {
            display: flex;
            align-items: center;
            gap: 11px;
            margin-bottom: 16px;
            padding-bottom: 16px;
            border-bottom: 1px solid var(--border-soft);
        }

        /* Linha do tempo */
        .tv-timeline {
            position: relative;
            margin: 0;
            padding: 0;
            list-style: none;
        }

        .tv-timeline li {
            position: relative;
            padding: 0 0 22px 30px;
        }

        .tv-timeline li:last-child {
            padding-bottom: 0;
        }

        .tv-timeline li::before {
            content: "";
            position: absolute;
            top: 18px;
            bottom: -2px;
            left: 7px;
            width: 1px;
            background: var(--border);
        }

        .tv-timeline li:last-child::before {
            display: none;
        }

        .tv-dot {
            position: absolute;
            top: 3px;
            left: 0;
            width: 15px;
            height: 15px;
            border: 2px solid var(--surface);
            border-radius: 50%;
            background: #c9c6bd;
            box-shadow: 0 0 0 1px var(--border);
        }

        .tv-dot.is-created { background: #8f8d87; }
        .tv-dot.is-approved,
        .tv-dot.is-resolved,
        .tv-dot.is-closed { background: #1c7a52; }
        .tv-dot.is-rejected { background: #b03030; }
        .tv-dot.is-assigned { background: #2f5fb3; }
        .tv-dot.is-status_changed { background: #6a4bd6; }
        .tv-dot.is-commented { background: #c9c6bd; }
        .tv-dot.is-reopened { background: #c27a1e; }
        .tv-event-comment.is-reopened { border-color: #f1dcc0; background: #fdf6ec; color: #7a4a14; }

        .tv-work-owner {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 14px;
            padding: 10px 12px;
            border: 1px solid var(--border-soft);
            border-radius: 10px;
            background: var(--surface-soft);
            font-size: 13px;
            color: var(--text-2);
        }

        .tv-work-owner strong {
            color: var(--text);
        }

        .tv-work-form .jr2-field + .jr2-field {
            margin-top: 12px;
        }

        .tv-work-form textarea {
            min-height: 96px;
        }

        .tv-event-title {
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
        }

        .tv-event-meta {
            margin-top: 2px;
            color: var(--muted);
            font-size: 12px;
        }

        .tv-event-comment {
            margin-top: 8px;
            padding: 10px 12px;
            border: 1px solid var(--border-soft);
            border-radius: 10px;
            background: var(--surface-soft);
            color: var(--text-2);
            font-size: 13px;
            line-height: 1.5;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .tv-event-comment.is-rejected {
            border-color: #f3d4d4;
            background: #fdf3f3;
            color: #8a2c2c;
        }

        .tv-review-actions {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .tv-review-actions .jr2-btn {
            width: 100%;
            justify-content: center;
        }

        @media (max-width: 980px) {
            .tv-layout { grid-template-columns: 1fr; }
        }

        /* Conversa */
        .tv-chat { scroll-margin-top: 90px; }
        .tv-chat-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
        .tv-chat-empty {
            display: flex; align-items: center; gap: 10px;
            padding: 14px; border: 1px dashed var(--border); border-radius: 10px;
            color: var(--muted); font-size: 13px;
        }
        .tv-chat-empty svg { width: 18px; height: 18px; flex: 0 0 auto; }
        .tv-chat-list {
            display: flex; flex-direction: column; gap: 16px; margin: 0 -8px; padding: 4px 8px;
            list-style: none; max-height: 460px; overflow-y: auto; overscroll-behavior: contain;
            scrollbar-width: thin;
        }
        .tv-msg { display: flex; align-items: flex-start; gap: 10px; max-width: 88%; }
        .tv-msg.is-mine { flex-direction: row-reverse; margin-left: auto; }
        .tv-msg-avatar {
            width: 30px; height: 30px; flex: 0 0 auto;
            display: grid; place-items: center; border-radius: 50%;
            background: #efeee9; color: var(--text-2); font-size: 11px; font-weight: 700;
        }
        .tv-msg.is-team .tv-msg-avatar { background: #e9f0fd; color: #2f5fb3; }
        .tv-msg-body { min-width: 0; display: flex; flex-direction: column; gap: 6px; }
        .tv-msg.is-mine .tv-msg-body { align-items: flex-end; }
        .tv-msg-meta { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px; font-size: 12px; color: var(--muted); }
        .tv-msg-meta strong { color: var(--text); font-size: 13px; font-weight: 600; }
        .tv-msg.is-mine .tv-msg-meta { flex-direction: row-reverse; }
        .tv-msg-bubble {
            padding: 10px 13px; border: 1px solid var(--border-soft); border-radius: 4px 14px 14px 14px;
            background: var(--surface-soft); color: var(--text); font-size: 13px; line-height: 1.55;
            white-space: pre-wrap; overflow-wrap: anywhere;
        }
        .tv-msg.is-mine .tv-msg-bubble { border-color: var(--primary); border-radius: 14px 4px 14px 14px; background: var(--primary); color: #fff; }
        .tv-msg-files { display: flex; flex-wrap: wrap; gap: 8px; }
        .tv-msg.is-mine .tv-msg-files { justify-content: flex-end; }
        .tv-msg-file {
            display: flex; align-items: center; gap: 9px; max-width: 240px; padding: 6px 10px 6px 6px;
            border: 1px solid var(--border); border-radius: 10px; background: var(--surface, #fff);
            color: var(--text); text-decoration: none; transition: border-color .15s ease, box-shadow .15s ease;
        }
        .tv-msg-file:hover { border-color: var(--border-strong, #cfccc4); box-shadow: 0 4px 12px rgba(0, 0, 0, .06); }
        .tv-msg-file-thumb {
            position: relative; width: 40px; height: 40px; flex: 0 0 auto; overflow: hidden;
            display: grid; place-items: center; border-radius: 7px; background: var(--surface-soft); color: #b03030;
        }
        .tv-msg-file-thumb img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .tv-msg-file-thumb svg { width: 20px; height: 20px; }
        .tv-msg-file-info { min-width: 0; display: flex; flex-direction: column; }
        .tv-msg-file-name { overflow: hidden; font-size: 12px; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
        .tv-msg-file-size { color: var(--muted); font-size: 11px; }

        .tv-chat-form {
            margin-top: 18px; padding: 10px; border: 1px solid var(--border); border-radius: 12px;
            background: var(--surface, #fff); transition: border-color .15s ease, box-shadow .15s ease;
        }
        .tv-chat-form:focus-within { border-color: var(--border-strong, #cfccc4); box-shadow: 0 0 0 4px rgba(41, 41, 41, .05); }
        .tv-chat-text {
            width: 100%; min-height: 72px; resize: vertical; padding: 4px 4px 8px; border: 0 !important;
            box-shadow: none !important; background: transparent; font: inherit; font-size: 14px; outline: none;
        }
        .tv-chat-actions { display: flex; align-items: center; gap: 10px; padding-top: 8px; border-top: 1px solid var(--border-soft); }
        .tv-chat-actions .jr2-btn { margin-left: auto; height: 36px; }
        .tv-chat-attach {
            position: relative; display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 10px;
            border-radius: 8px; color: var(--text-2); font-size: 13px; font-weight: 500; cursor: pointer;
            transition: background .15s ease, color .15s ease;
        }
        .tv-chat-attach:hover { background: #f1f0ec; color: var(--text); }
        .tv-chat-attach input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
        .tv-chat-attach:focus-within { outline: 2px solid var(--primary); outline-offset: 1px; }
        .tv-chat-attach svg { width: 16px; height: 16px; }
        .tv-chat-hint { color: var(--muted); font-size: 12px; }
        .tv-msg.is-new { animation: tvMsgIn .32s cubic-bezier(.16, 1, .3, 1); }
        @keyframes tvMsgIn { from { opacity: 0; transform: translateY(8px) scale(.98); } to { opacity: 1; transform: none; } }
        @media (prefers-reduced-motion: reduce) { .tv-msg.is-new { animation: none; } }
        .tv-chat-picked { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 8px; padding: 0; list-style: none; }
        .tv-chat-picked li {
            display: inline-flex; align-items: center; gap: 6px; max-width: 100%; padding: 4px 4px 4px 10px;
            border: 1px solid var(--border); border-radius: 99px; background: var(--surface-soft); font-size: 12px;
        }
        .tv-chat-picked li.is-error { border-color: #f3d4d4; background: #fdf3f3; color: #8a2c2c; }
        .tv-chat-picked span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 200px; }
        .tv-chat-picked button {
            width: 22px; height: 22px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 50%;
            background: transparent; color: var(--muted); cursor: pointer;
        }
        .tv-chat-picked button:hover { background: #e7e5e0; color: var(--text); }
        .tv-chat-picked svg { width: 12px; height: 12px; }

        @media (max-width: 640px) {
            .tv-msg { max-width: 100%; }
            .tv-chat-hint { display: none; }
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= tvEscape($currentUserName) ?>
            <small><?= tvEscape(tvRoleLabel($currentUserRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <a href="/app/views/tickets/index.php" class="jr2-back">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            Voltar para chamados
        </a>

        <?php if ($viewFlash): ?>
            <?php $flashType = in_array($viewFlash['type'] ?? '', ['success', 'error', 'info'], true) ? $viewFlash['type'] : 'info'; ?>
            <div class="jr2-alert jr2-alert-<?= tvEscape($flashType) ?>" role="status">
                <?php if ($flashType === 'success'): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?php endif; ?>
                <?= tvEscape($viewFlash['message'] ?? '') ?>
            </div>
        <?php endif; ?>

        <?php if ($pageError !== ''): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= tvEscape($pageError) ?>
            </div>

        <?php elseif (!$ticket): ?>
            <section class="jr2-card">
                <div class="jr2-empty">
                    <div class="jr2-empty-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                    </div>
                    <strong>Chamado não encontrado</strong>
                    <span class="jr2-muted">Ele não existe ou você não tem permissão para visualizá-lo.</span>
                </div>
            </section>

        <?php else: ?>
            <div class="jr2-heading">
                <div>
                    <h1><span class="tv-number">#<?= (int) $ticket['id'] ?></span> <?= tvEscape($ticket['subject']) ?></h1>
                    <div class="tv-title-row">
                        <span class="jr2-status jr2-status-<?= tvEscape(tvStatusClass((string) $ticket['status'])) ?>">
                            <?= tvEscape(tvStatusLabel((string) $ticket['status'])) ?>
                        </span>
                        <span class="jr2-priority jr2-priority-<?= tvEscape($ticket['priority']) ?>">
                            <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                            <?= tvEscape(tvPriorityLabel((string) $ticket['priority'])) ?>
                        </span>
                        <span class="jr2-muted" style="font-size:13px;">Aberto em <?= tvEscape(tvDate($ticket['created_at'])) ?></span>
                    </div>
                </div>
            </div>

            <?php if ($ticket['status'] === 'pending_approval'): ?>
                <div class="jr2-alert jr2-alert-warning" role="status">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 7v5l3 2"/></svg>
                    <?= $canReview
                        ? 'Este chamado aguarda a sua aprovação para entrar na fila da TI.'
                        : 'Este chamado aguarda a aprovação do supervisor da unidade para entrar na fila da TI.' ?>
                </div>
            <?php endif; ?>

            <?php if ($rejection && $ticket['status'] === 'closed'): ?>
                <div class="jr2-alert jr2-alert-error" role="status">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M15 9l-6 6M9 9l6 6"/></svg>
                    <div>
                        <strong>Chamado recusado<?= $rejection['user_name'] ? ' por ' . tvEscape($rejection['user_name']) : '' ?>.</strong>
                        Motivo: <?= tvEscape($rejection['comment'] ?: 'não informado') ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="tv-layout">
                <div>
                    <section class="jr2-card jr2-card-pad" style="margin-bottom:16px;">
                        <h2 class="jr2-section-title">Descrição</h2>
                        <p class="jr2-section-desc">Relato enviado pelo solicitante.</p>
                        <p class="tv-description"><?= tvEscape($ticket['description']) ?></p>

                        <?php if ($openingAttachments): ?>
                            <div class="tv-attachments">
                                <span class="jr2-label">Anexos (<?= count($openingAttachments) ?>)</span>
                                <div class="tv-att-grid">
                                    <?php foreach ($openingAttachments as $att): ?>
                                        <?php
                                            $attUrl = '/app/views/tickets/download.php?id=' . (int) $att['id'];
                                            $isImage = str_starts_with((string) $att['mime_type'], 'image/');
                                            $attSize = (int) $att['file_size'] >= 1048576
                                                ? number_format((int) $att['file_size'] / 1048576, 1, ',', '.') . ' MB'
                                                : max(1, (int) round((int) $att['file_size'] / 1024)) . ' KB';
                                        ?>
                                        <a class="tv-att" href="<?= tvEscape($attUrl) ?>" target="_blank" rel="noopener" title="Abrir <?= tvEscape($att['original_name']) ?>">
                                            <span class="tv-att-thumb">
                                                <?php if ($isImage): ?>
                                                    <img src="<?= tvEscape($attUrl) ?>" alt="" loading="lazy">
                                                <?php else: ?>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 14h6M9 17h4"/></svg>
                                                <?php endif; ?>
                                            </span>
                                            <span class="tv-att-info">
                                                <span class="tv-att-name"><?= tvEscape($att['original_name']) ?></span>
                                                <span class="tv-att-size"><?= tvEscape($attSize) ?></span>
                                            </span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="jr2-card jr2-card-pad">
                        <h2 class="jr2-section-title">Histórico</h2>
                        <p class="jr2-section-desc">Tudo o que aconteceu com este chamado.</p>

                        <?php if (!$timeline): ?>
                            <p class="jr2-help">Nenhum registro no histórico.</p>
                        <?php else: ?>
                            <ol class="tv-timeline">
                                <?php foreach ($timeline as $item): ?>
                                    <?php $action = (string) $item['action']; ?>
                                    <li>
                                        <span class="tv-dot is-<?= tvEscape($action) ?>" aria-hidden="true"></span>
                                        <div class="tv-event-title">
                                            <?php if ($action === 'status_changed'): ?>
                                                Status: <?= tvEscape(tvStatusLabel((string) $item['old_value'])) ?> → <?= tvEscape(tvStatusLabel((string) $item['new_value'])) ?>
                                            <?php elseif ($action === 'assigned' && preg_match('/^Chamado (transferido|encaminhado)/u', (string) $item['comment'])): ?>
                                                Chamado transferido
                                            <?php else: ?>
                                                <?= tvEscape(tvActionLabel($action)) ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="tv-event-meta">
                                            <?= tvEscape($item['user_name'] ?: 'Sistema') ?>
                                            <?php if ($item['user_role']): ?>
                                                · <?= tvEscape(tvRoleLabel((string) $item['user_role'])) ?>
                                            <?php endif; ?>
                                            · <?= tvEscape(tvDate($item['created_at'])) ?>
                                        </div>
                                        <?php if (trim((string) $item['comment']) !== ''): ?>
                                            <div class="tv-event-comment <?= in_array($action, ['rejected', 'reopened'], true) ? 'is-' . $action : '' ?>"><?= in_array($action, ['rejected', 'reopened'], true) ? '<strong>Motivo:</strong> ' : '' ?><?= tvEscape($item['comment']) ?></div>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>
                    </section>

                    <section class="jr2-card jr2-card-pad tv-chat" id="conversa" style="margin-top:16px;">
                        <div class="tv-chat-head">
                            <div>
                                <h2 class="jr2-section-title">Conversa</h2>
                                <p class="jr2-section-desc">Mensagens entre o solicitante e a equipe de TI.</p>
                            </div>
                            <span class="jr2-muted" style="font-size:12px;" id="tvChatCount" data-count="<?= count($conversation) ?>"><?= $conversation ? count($conversation) . ' ' . (count($conversation) === 1 ? 'mensagem' : 'mensagens') : '' ?></span>
                        </div>

                        <?php if (!$conversation): ?>
                            <div class="tv-chat-empty" id="tvChatEmpty">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>
                                <span><?= $canComment ? 'Nenhuma mensagem ainda. Use o campo abaixo para falar sobre este chamado.' : 'Nenhuma mensagem neste chamado.' ?></span>
                            </div>
                        <?php else: ?>
                            <ol class="tv-chat-list" id="tvChatList">
                                <?php foreach ($conversation as $msg): ?>
                                    <?php
                                        $isMine = (int) $msg['user_id'] === $currentUserId;
                                        $isRequester = (int) $msg['user_id'] === (int) $ticket['requester_id'];
                                        $authorName = (string) ($msg['user_name'] ?: 'Usuário removido');
                                    ?>
                                    <li class="tv-msg <?= $isMine ? 'is-mine' : '' ?> <?= $isRequester ? 'is-requester' : 'is-team' ?>">
                                        <span class="tv-msg-avatar" aria-hidden="true"><?= tvEscape(tvInitials($authorName)) ?></span>
                                        <div class="tv-msg-body">
                                            <div class="tv-msg-meta">
                                                <strong><?= $isMine ? 'Você' : tvEscape($authorName) ?></strong>
                                                <span><?= $isRequester ? 'Solicitante' : tvEscape(tvRoleLabel((string) $msg['user_role'])) ?> · <?= tvEscape(tvDate($msg['created_at'])) ?></span>
                                            </div>
                                            <?php if (trim((string) $msg['comment']) !== ''): ?>
                                                <div class="tv-msg-bubble"><?= tvEscape($msg['comment']) ?></div>
                                            <?php endif; ?>
                                            <?php if ($msg['attachment_list']): ?>
                                                <div class="tv-msg-files">
                                                    <?php foreach ($msg['attachment_list'] as $att): ?>
                                                        <?php
                                                            $attUrl = '/app/views/tickets/download.php?id=' . (int) $att['id'];
                                                            $isImage = str_starts_with((string) $att['mime_type'], 'image/');
                                                        ?>
                                                        <a class="tv-msg-file" href="<?= tvEscape($attUrl) ?>" target="_blank" rel="noopener" title="Abrir <?= tvEscape($att['original_name']) ?>">
                                                            <span class="tv-msg-file-thumb">
                                                                <?php if ($isImage): ?>
                                                                    <img src="<?= tvEscape($attUrl) ?>" alt="" loading="lazy">
                                                                <?php else: ?>
                                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>
                                                                <?php endif; ?>
                                                            </span>
                                                            <span class="tv-msg-file-info">
                                                                <span class="tv-msg-file-name"><?= tvEscape($att['original_name']) ?></span>
                                                                <span class="tv-msg-file-size"><?= tvEscape(tvAttSize((int) $att['file_size'])) ?></span>
                                                            </span>
                                                        </a>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>

                        <?php if ($canComment): ?>
                            <form method="POST" action="/app/views/tickets/comment.php?id=<?= (int) $ticket['id'] ?>" enctype="multipart/form-data" class="tv-chat-form" id="tvChatForm">
                                <input type="hidden" name="csrf_token" value="<?= tvEscape($commentCsrf) ?>">
                                <label for="tvChatText" class="jr2-sr-only" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);">Mensagem</label>
                                <textarea id="tvChatText" name="comment" class="jr2-textarea tv-chat-text" maxlength="5000" rows="3" placeholder="Escreva uma mensagem... (Enter envia, Shift+Enter pula linha)"><?= tvEscape($commentDraft) ?></textarea>
                                <ul class="tv-chat-picked" id="tvChatPicked" hidden></ul>
                                <div class="tv-chat-actions">
                                    <label class="tv-chat-attach" title="Anexar imagens ou PDF">
                                        <input type="file" name="attachments[]" id="tvChatFiles" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,image/jpeg,image/png,image/gif,image/webp,application/pdf">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.4 11.1l-8.5 8.5a5.5 5.5 0 0 1-7.8-7.8l8.5-8.5a3.7 3.7 0 0 1 5.2 5.2l-8.5 8.5a1.8 1.8 0 0 1-2.6-2.6l7.8-7.8"/></svg>
                                        Anexar
                                    </label>
                                    <span class="tv-chat-hint">Até 5 arquivos de 5 MB (imagens ou PDF)</span>
                                    <button type="submit" class="jr2-btn jr2-btn-primary" id="tvChatSend">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4z"/></svg>
                                        Enviar
                                    </button>
                                </div>
                            </form>
                        <?php else: ?>
                            <p class="jr2-help" style="margin-top:14px;">Este chamado está fechado e não recebe mais mensagens.</p>
                        <?php endif; ?>
                    </section>
                </div>

                <aside>
                    <?php if ($canReopen): ?>
                        <section class="jr2-card jr2-card-pad tv-reopen" style="margin-bottom:16px;">
                            <h2 class="jr2-section-title">O problema voltou?</h2>
                            <p class="jr2-section-desc">
                                Reabra o chamado para a equipe de TI continuar o atendimento<?= $ticket['technician_name'] ? ' com ' . tvEscape($ticket['technician_name']) : '' ?>.
                            </p>

                            <button type="button" class="jr2-btn jr2-btn-ghost" id="tvReopenOpen" style="width:100%;">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>
                                Reabrir chamado
                            </button>

                            <form method="POST" action="/app/views/tickets/reopen.php?id=<?= (int) $ticket['id'] ?>" class="tv-work-form tv-once" id="tvReopenForm" hidden>
                                <input type="hidden" name="csrf_token" value="<?= tvEscape($reopenCsrf) ?>">
                                <div class="jr2-field">
                                    <label for="tvReopenReason">O que voltou a acontecer? *</label>
                                    <textarea id="tvReopenReason" name="reason" class="jr2-textarea" minlength="5" maxlength="2000" required placeholder="Ex.: a impressora parou de novo hoje de manhã."></textarea>
                                    <span class="jr2-help">O motivo fica registrado no histórico do chamado.</span>
                                </div>
                                <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px;">
                                    <button type="button" class="jr2-btn jr2-btn-ghost" id="tvReopenCancel">Cancelar</button>
                                    <button type="submit" class="jr2-btn jr2-btn-primary">Reabrir</button>
                                </div>
                            </form>
                        </section>
                    <?php endif; ?>

                    <?php if ($canWork): ?>
                        <section class="jr2-card jr2-card-pad" style="margin-bottom:16px;">
                            <h2 class="jr2-section-title">Atendimento</h2>
                            <p class="jr2-section-desc">Atualize o andamento para o solicitante acompanhar.</p>

                            <div class="tv-work-owner">
                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg>
                                <span>
                                    <?php if ($assignedToMe): ?>
                                        <strong>Você</strong> é o responsável
                                    <?php elseif ($ticket['technician_name']): ?>
                                        Responsável: <strong><?= tvEscape($ticket['technician_name']) ?></strong>
                                    <?php else: ?>
                                        Ninguém assumiu ainda
                                    <?php endif; ?>
                                </span>
                            </div>

                            <?php if ($canAssume): ?>
                                <form method="POST" action="/app/views/tickets/actions.php" class="tv-once" style="margin-bottom:<?= $canUpdate ? '16px' : '0' ?>;">
                                    <input type="hidden" name="csrf_token" value="<?= tvEscape($actionsCsrf) ?>">
                                    <input type="hidden" name="action" value="assume">
                                    <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">
                                    <button type="submit" class="jr2-btn jr2-btn-primary" style="width:100%;justify-content:center;">
                                        <?= $ticket['technician_name'] ? 'Assumir no lugar' : 'Assumir chamado' ?>
                                    </button>
                                </form>
                            <?php endif; ?>

                            <?php if ($canUpdate): ?>
                                <form method="POST" action="/app/views/tickets/actions.php" class="tv-work-form tv-once" id="tvWorkForm">
                                    <input type="hidden" name="csrf_token" value="<?= tvEscape($actionsCsrf) ?>">
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">

                                    <div class="jr2-field">
                                        <label for="tvStatus">Status</label>
                                        <select id="tvStatus" name="status" class="jr2-select">
                                            <?php foreach (['in_progress', 'pending', 'resolved'] as $option): ?>
                                                <option value="<?= $option ?>" <?= $ticket['status'] === $option ? 'selected' : '' ?>>
                                                    <?= tvEscape(tvStatusLabel($option)) ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <?php if ($ticket['status'] === 'open'): ?>
                                                <option value="open" selected>Aberto</option>
                                            <?php endif; ?>
                                        </select>
                                    </div>

                                    <div class="jr2-field">
                                        <label for="tvComment" id="tvCommentLabel">Comentário</label>
                                        <textarea id="tvComment" name="comment" class="jr2-textarea" maxlength="5000" placeholder="O que foi feito ou o que falta."></textarea>
                                        <span class="jr2-help" id="tvCommentHelp">O solicitante vê este comentário no histórico.</span>
                                    </div>

                                    <button type="submit" class="jr2-btn jr2-btn-primary" style="width:100%;justify-content:center;margin-top:14px;">Salvar atualização</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($canClose): ?>
                                <div style="<?= $canUpdate ? 'margin-top:16px;padding-top:16px;border-top:1px solid var(--border-soft);' : '' ?>">
                                    <button type="button" class="jr2-btn jr2-btn-primary" id="tvCloseOpen" style="width:100%;justify-content:center;">Fechar chamado</button>

                                    <form method="POST" action="/app/views/tickets/actions.php" class="tv-work-form tv-once" id="tvCloseForm" hidden style="margin-top:14px;">
                                        <input type="hidden" name="csrf_token" value="<?= tvEscape($actionsCsrf) ?>">
                                        <input type="hidden" name="action" value="close">
                                        <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">

                                        <div class="jr2-field">
                                            <label for="tvSolution">Solução aplicada *</label>
                                            <textarea id="tvSolution" name="solution" class="jr2-textarea" minlength="5" maxlength="5000" required placeholder="Descreva o que foi feito para resolver."></textarea>
                                            <span class="jr2-help">O solicitante vê a solução no histórico do chamado.</span>
                                        </div>

                                        <div class="jr2-form-actions" style="margin-top:14px;padding-top:0;border-top:0;">
                                            <button type="button" class="jr2-btn jr2-btn-ghost" id="tvCloseCancel">Cancelar</button>
                                            <button type="submit" class="jr2-btn jr2-btn-primary">Confirmar</button>
                                        </div>
                                    </form>
                                </div>
                            <?php endif; ?>

                            <?php if ($canTransfer): ?>
                                <div style="margin-top:<?= $canAssume || $canUpdate || $canClose ? '12px' : '0' ?>;">
                                    <button type="button" class="jr2-btn jr2-btn-ghost" id="tvTransferOpen" style="width:100%;justify-content:center;">
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h13l-4-4M20 16H7l4 4"/></svg>
                                        <?= $ticket['technician_name'] ? 'Transferir chamado' : 'Encaminhar para um técnico' ?>
                                    </button>

                                    <form method="POST" action="/app/views/tickets/actions.php" class="tv-work-form tv-once" id="tvTransferForm" hidden style="margin-top:14px;">
                                        <input type="hidden" name="csrf_token" value="<?= tvEscape($actionsCsrf) ?>">
                                        <input type="hidden" name="action" value="transfer">
                                        <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">

                                        <div class="jr2-field">
                                            <label for="tvTransferTo">Passar para *</label>
                                            <select id="tvTransferTo" name="technician_id" class="jr2-select" required>
                                                <option value="">Escolha o técnico</option>
                                                <?php foreach ($transferTargets as $target): ?>
                                                    <option value="<?= (int) $target['id'] ?>">
                                                        <?= tvEscape($target['name']) ?><?= $target['role'] === 'admin' ? ' (administrador)' : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>

                                        <div class="jr2-field" style="margin-top:12px;">
                                            <label for="tvTransferReason">Motivo <span class="jr2-muted">(opcional)</span></label>
                                            <textarea id="tvTransferReason" name="reason" class="jr2-textarea" rows="2" maxlength="1000" placeholder="Ex.: precisa de acesso ao servidor, fica com o João."></textarea>
                                            <span class="jr2-help">Fica registrado no histórico do chamado.</span>
                                        </div>

                                        <div class="jr2-form-actions" style="margin-top:14px;padding-top:0;border-top:0;">
                                            <button type="button" class="jr2-btn jr2-btn-ghost" id="tvTransferCancel">Cancelar</button>
                                            <button type="submit" class="jr2-btn jr2-btn-primary">Transferir</button>
                                        </div>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <?php if ($canReview): ?>
                        <section class="jr2-card jr2-card-pad" style="margin-bottom:16px;">
                            <h2 class="jr2-section-title">Análise do supervisor</h2>
                            <p class="jr2-section-desc">Aprove para enviar à TI ou recuse com uma justificativa.</p>

                            <div class="tv-review-actions">
                                <form method="POST" action="/app/views/tickets/approvals.php">
                                    <input type="hidden" name="csrf_token" value="<?= tvEscape($approvalCsrf) ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">
                                    <button type="submit" class="jr2-btn jr2-btn-primary" style="width:100%;">Aceitar chamado</button>
                                </form>
                                <button type="button" class="jr2-btn jr2-btn-ghost" id="tvRejectOpen">Recusar</button>
                            </div>

                            <form method="POST" action="/app/views/tickets/approvals.php" id="tvRejectForm" class="jr2-reject" hidden style="margin-top:14px;">
                                <input type="hidden" name="csrf_token" value="<?= tvEscape($approvalCsrf) ?>">
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>">
                                <label for="tvReason">Justificativa da recusa *</label>
                                <textarea id="tvReason" name="reason" minlength="10" maxlength="2000" required placeholder="Explique ao solicitante por que o chamado foi recusado."></textarea>
                                <button type="submit" class="jr2-btn jr2-btn-danger" style="width:100%;margin-top:10px;">Confirmar recusa</button>
                            </form>
                        </section>
                    <?php endif; ?>

                    <section class="jr2-card jr2-card-pad">
                        <div class="tv-requester">
                            <span class="jr2-avatar" aria-hidden="true"><?= tvEscape($requesterInitials) ?></span>
                            <div style="min-width:0;">
                                <span class="jr2-person-name"><?= tvEscape($ticket['requester_name']) ?></span>
                                <span class="jr2-person-sub">Solicitante</span>
                            </div>
                        </div>

                        <dl class="tv-details">
                            <div>
                                <dt>Unidade</dt>
                                <dd><?= tvEscape($ticket['unit_name'] ?? '—') ?></dd>
                            </div>
                            <div>
                                <dt>Categoria</dt>
                                <dd><?= tvEscape($ticket['category_name'] ?? '—') ?></dd>
                            </div>
                            <div>
                                <dt>Técnico responsável</dt>
                                <dd><?= $ticket['technician_name'] ? tvEscape($ticket['technician_name']) : '<span class="jr2-muted">Não atribuído</span>' ?></dd>
                            </div>
                            <div>
                                <dt>Abertura</dt>
                                <dd><?= tvEscape(tvDate($ticket['created_at'])) ?></dd>
                            </div>
                            <div>
                                <dt>Última atualização</dt>
                                <dd><?= tvEscape(tvDate($ticket['updated_at'])) ?></dd>
                            </div>
                            <?php if (!empty($ticket['resolved_at'])): ?>
                                <div>
                                    <dt>Resolvido em</dt>
                                    <dd><?= tvEscape(tvDate($ticket['resolved_at'])) ?></dd>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($ticket['closed_at'])): ?>
                                <div>
                                    <dt>Fechado em</dt>
                                    <dd><?= tvEscape(tvDate($ticket['closed_at'])) ?></dd>
                                </div>
                            <?php endif; ?>
                        </dl>
                    </section>
                </aside>
            </div>
        <?php endif; ?>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Resolvido exige a descrição da solução
    var statusSelect = document.getElementById('tvStatus');
    var comment = document.getElementById('tvComment');
    var commentLabel = document.getElementById('tvCommentLabel');
    var commentHelp = document.getElementById('tvCommentHelp');
    if (statusSelect && comment) {
        var syncResolved = function () {
            var resolved = statusSelect.value === 'resolved' && statusSelect.querySelector('option[selected]') !== statusSelect.selectedOptions[0];
            comment.required = resolved;
            commentLabel.textContent = resolved ? 'Solução aplicada *' : 'Comentário';
            commentHelp.textContent = resolved
                ? 'Descreva o que foi feito para resolver. O solicitante vê no histórico.'
                : 'O solicitante vê este comentário no histórico.';
        };
        statusSelect.addEventListener('change', syncResolved);
        syncResolved();
    }

    // Evita clique duplo
    document.querySelectorAll('form.tv-once').forEach(function (form) {
        form.addEventListener('submit', function () {
            var btn = form.querySelector('button[type="submit"]');
            if (btn) { btn.disabled = true; btn.textContent = 'Salvando...'; }
        });
    });

    // Fechar chamado: mostra o campo da solução
    var closeOpen = document.getElementById('tvCloseOpen');
    var closeForm = document.getElementById('tvCloseForm');
    var closeCancel = document.getElementById('tvCloseCancel');
    if (closeOpen && closeForm) {
        closeOpen.addEventListener('click', function () {
            closeForm.hidden = false;
            closeOpen.hidden = true;
            document.getElementById('tvSolution').focus();
        });
        closeCancel.addEventListener('click', function () {
            closeForm.hidden = true;
            closeOpen.hidden = false;
        });
    }

    // Transferir: mostra a escolha do técnico
    var transferOpen = document.getElementById('tvTransferOpen');
    var transferForm = document.getElementById('tvTransferForm');
    var transferCancel = document.getElementById('tvTransferCancel');
    if (transferOpen && transferForm) {
        transferOpen.addEventListener('click', function () {
            transferForm.hidden = false;
            transferOpen.hidden = true;
            document.getElementById('tvTransferTo').focus();
        });
        transferCancel.addEventListener('click', function () {
            transferForm.hidden = true;
            transferOpen.hidden = false;
        });
    }

    // Conversa: anexos escolhidos vão se somando, com opção de remover
    var chatForm = document.getElementById('tvChatForm');
    var chatFiles = document.getElementById('tvChatFiles');
    var chatPicked = document.getElementById('tvChatPicked');
    var chatText = document.getElementById('tvChatText');
    if (chatForm && chatFiles && chatPicked) {
        var picked = [];
        var canMerge = typeof DataTransfer !== 'undefined';
        var allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
        var maxBytes = 5 * 1024 * 1024;

        var syncInput = function () {
            if (!canMerge) return;
            var dt = new DataTransfer();
            picked.forEach(function (file) { dt.items.add(file); });
            chatFiles.files = dt.files;
        };

        var problemOf = function (file, index) {
            if (index >= 5) return 'máximo de 5 arquivos';
            if (allowed.indexOf(file.type) === -1) return 'tipo não permitido';
            if (file.size > maxBytes) return 'maior que 5 MB';
            return '';
        };

        var render = function () {
            var files = canMerge ? picked : Array.prototype.slice.call(chatFiles.files || []);
            chatPicked.innerHTML = '';
            chatPicked.hidden = files.length === 0;

            files.forEach(function (file, index) {
                var li = document.createElement('li');
                var problem = problemOf(file, index);
                if (problem) li.className = 'is-error';
                var name = document.createElement('span');
                name.textContent = file.name + (problem ? ' (' + problem + ')' : '');
                li.appendChild(name);

                if (canMerge) {
                    var remove = document.createElement('button');
                    remove.type = 'button';
                    remove.setAttribute('aria-label', 'Remover ' + file.name);
                    remove.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>';
                    remove.addEventListener('click', function () {
                        picked.splice(index, 1);
                        syncInput();
                        render();
                    });
                    li.appendChild(remove);
                }

                chatPicked.appendChild(li);
            });
        };

        chatFiles.addEventListener('change', function () {
            if (canMerge) {
                Array.prototype.forEach.call(chatFiles.files || [], function (file) {
                    var duplicate = picked.some(function (p) {
                        return p.name === file.name && p.size === file.size && p.lastModified === file.lastModified;
                    });
                    if (!duplicate) picked.push(file);
                });
                syncInput();
            }
            render();
        });

        var chatSend = document.getElementById('tvChatSend');

        // Ao abrir, a conversa já mostra as mensagens mais recentes
        var initialList = document.getElementById('tvChatList');
        if (initialList) initialList.scrollTop = initialList.scrollHeight;
        var chatList = document.getElementById('tvChatList');
        var chatCount = document.getElementById('tvChatCount');
        var sending = false;

        var el = function (tag, className, text) {
            var node = document.createElement(tag);
            if (className) node.className = className;
            if (text !== undefined) node.textContent = text;
            return node;
        };

        // Monta a mensagem enviada, igual às que já estão na conversa
        var addMessage = function (msg) {
            // A caixa de escrever fica parada na tela: quem sobe é a conversa
            var formTop = chatForm.getBoundingClientRect().top;

            if (!chatList) {
                var empty = document.getElementById('tvChatEmpty');
                chatList = el('ol', 'tv-chat-list');
                chatList.id = 'tvChatList';
                if (empty) empty.replaceWith(chatList); else chatForm.before(chatList);
            }

            var li = el('li', 'tv-msg is-mine is-new ' + (msg.requester ? 'is-requester' : 'is-team'));
            li.appendChild(el('span', 'tv-msg-avatar', msg.initials)).setAttribute('aria-hidden', 'true');

            var body = el('div', 'tv-msg-body');
            var meta = el('div', 'tv-msg-meta');
            meta.appendChild(el('strong', '', 'Você'));
            meta.appendChild(el('span', '', msg.role + ' · ' + msg.date));
            body.appendChild(meta);

            if (msg.text) body.appendChild(el('div', 'tv-msg-bubble', msg.text));

            if (msg.files && msg.files.length) {
                var files = el('div', 'tv-msg-files');
                msg.files.forEach(function (f) {
                    var a = el('a', 'tv-msg-file');
                    a.href = f.url;
                    a.target = '_blank';
                    a.rel = 'noopener';
                    a.title = 'Abrir ' + f.name;
                    var thumb = el('span', 'tv-msg-file-thumb');
                    if (f.image) {
                        var img = el('img');
                        img.src = f.url;
                        img.alt = '';
                        thumb.appendChild(img);
                    } else {
                        thumb.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>';
                    }
                    var info = el('span', 'tv-msg-file-info');
                    info.appendChild(el('span', 'tv-msg-file-name', f.name));
                    info.appendChild(el('span', 'tv-msg-file-size', f.size));
                    a.appendChild(thumb);
                    a.appendChild(info);
                    files.appendChild(a);
                });
                body.appendChild(files);
            }

            li.appendChild(body);

            chatList.appendChild(li);
            var shift = chatForm.getBoundingClientRect().top - formTop;
            if (shift > 0) window.scrollBy({ top: shift, left: 0, behavior: 'instant' });
            chatList.scrollTop = chatList.scrollHeight;

            if (chatCount) {
                var total = (parseInt(chatCount.getAttribute('data-count'), 10) || 0) + 1;
                chatCount.setAttribute('data-count', total);
                chatCount.textContent = total + (total === 1 ? ' mensagem' : ' mensagens');
            }
        };

        var showError = function (message) {
            if (window.jrToast) window.jrToast('error', message);
            else alert(message);
        };

        // Envia sem recarregar a página
        chatForm.addEventListener('submit', function (event) {
            var files = canMerge ? picked : Array.prototype.slice.call(chatFiles.files || []);
            var hasProblem = files.some(function (file, index) { return problemOf(file, index) !== ''; });

            if (hasProblem || (chatText.value.trim() === '' && files.length === 0) || sending) {
                event.preventDefault();
                event.stopImmediatePropagation();
                chatText.focus();
                return;
            }

            // Navegador antigo: envia do jeito normal
            if (!window.fetch || !window.FormData) return;

            event.preventDefault();
            event.stopImmediatePropagation();

            sending = true;
            chatSend.disabled = true;
            chatSend.classList.add('is-loading');

            fetch(chatForm.action, {
                method: 'POST',
                body: new FormData(chatForm),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'jr-chat' }
            })
                .then(function (response) {
                    return response.json().catch(function () { return { ok: false }; });
                })
                .then(function (data) {
                    if (data.redirect) {
                        window.location.href = data.redirect;
                        return;
                    }

                    if (!data.ok) {
                        showError(data.message || 'Não foi possível enviar a mensagem. Tente novamente.');
                        return;
                    }

                    addMessage(data.message);
                    chatForm.querySelector('input[name="csrf_token"]').value = data.csrf;
                    chatText.value = '';
                    picked = [];
                    if (canMerge) syncInput(); else chatFiles.value = '';
                    render();
                    chatText.focus();
                })
                .catch(function () {
                    showError('Sem conexão com o servidor. Sua mensagem não foi enviada.');
                })
                .then(function () {
                    sending = false;
                    chatSend.disabled = false;
                    chatSend.classList.remove('is-loading');
                });
        }, true);

        // Enter envia; Shift+Enter pula linha (no celular, Enter pula linha)
        var touchOnly = window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches;
        chatText.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' || event.isComposing) return;
            if (event.shiftKey || event.altKey) return;
            if (touchOnly && !event.ctrlKey && !event.metaKey) return;
            event.preventDefault();
            if (typeof chatForm.requestSubmit === 'function') chatForm.requestSubmit(); else chatForm.submit();
        });
    }

    // Reabrir chamado: mostra o campo do motivo
    var reopenOpen = document.getElementById('tvReopenOpen');
    var reopenForm = document.getElementById('tvReopenForm');
    var reopenCancel = document.getElementById('tvReopenCancel');
    if (reopenOpen && reopenForm) {
        reopenOpen.addEventListener('click', function () {
            reopenForm.hidden = false;
            reopenOpen.hidden = true;
            document.getElementById('tvReopenReason').focus();
        });
        reopenCancel.addEventListener('click', function () {
            reopenForm.hidden = true;
            reopenOpen.hidden = false;
        });
    }

    var openBtn = document.getElementById('tvRejectOpen');
    var form = document.getElementById('tvRejectForm');
    if (openBtn && form) {
        openBtn.addEventListener('click', function () {
            form.hidden = !form.hidden;
            if (!form.hidden) document.getElementById('tvReason').focus();
        });
    }
});
</script>
</body>
</html>
