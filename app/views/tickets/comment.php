<?php
declare(strict_types=1);

/*
 * Help Desk JR - Conversa no chamado (enviar comentário e anexos)
 *
 * Esta página não tem tela própria. Recebe o formulário "Conversa" da
 * tela do chamado (tickets/view.php), grava e volta para o chamado.
 *
 * Regras conferidas no servidor:
 * - Quem pode ver o chamado pode comentar (mesmas regras da tela do chamado):
 *   admin: qualquer chamado; supervisor: unidades vinculadas;
 *   técnico: todos, menos os aguardando aprovação; colaborador: só os próprios.
 * - Chamado fechado não recebe comentários.
 * - Comentário de 1 a 5.000 caracteres (ou só anexos).
 * - Anexos: mesmas regras da abertura (até 5 arquivos de 5 MB; imagens ou PDF).
 * - Não muda status, técnico responsável nem prioridade.
 *
 * Quando enviado pela própria tela (sem recarregar), responde em JSON com a
 * mensagem pronta para aparecer na conversa. Sem JavaScript, volta para o chamado.
 *
 * Grava em ticket_history com action = 'commented'. Quando há anexos, os
 * números deles ficam em new_value (ex.: "att:12,13") para a conversa mostrar.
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

// Envio feito pela tela do chamado, sem recarregar a página
$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'jr-chat';

function commentJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function commentRedirect(string $url): never
{
    global $isAjax;

    if ($isAjax) {
        commentJson(['ok' => false, 'redirect' => $url], 403);
    }

    header('Location: ' . $url);
    exit;
}

if (empty($_SESSION['user']['id'])) {
    commentRedirect('/app/views/auth/login.php');
}

$ticketId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!$ticketId || $ticketId < 1 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    commentRedirect('/app/views/tickets/index.php');
}

$backUrl = '/app/views/tickets/view.php?id=' . $ticketId . '#conversa';

require_once '/home1/spgvt567/private_helpdesk/database.php';
require_once __DIR__ . '/attachments_lib.php';

function commentFinish(string $type, string $message, string $url, string $draft = ''): never
{
    global $isAjax;

    // Sem recarregar: o texto continua no campo, então só devolve o aviso
    if ($isAjax) {
        commentJson(['ok' => false, 'message' => $message], 422);
    }

    $_SESSION['ticket_view_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    // Em caso de erro, devolve o texto digitado para não se perder
    if ($draft !== '') {
        $_SESSION['ticket_comment_draft'] = mb_substr($draft, 0, 5000);
    }

    header('Location: ' . $url);
    exit;
}

// Arquivos grandes demais fazem o PHP descartar todo o formulário
if (attPostTooLarge()) {
    commentFinish('error', 'Os anexos passaram do limite do servidor. Envie arquivos menores ou em menos quantidade.', $backUrl);
}

$currentUserId = (int) $_SESSION['user']['id'];
$comment = trim((string) ($_POST['comment'] ?? ''));

// Perfil e situação atuais, direto do banco
try {
    $userStmt = $pdo->prepare('SELECT id, name, role, active FROM users WHERE id = :id LIMIT 1');
    $userStmt->execute(['id' => $currentUserId]);
    $dbUser = $userStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Erro ao carregar usuário no comentário: ' . $e->getMessage());
    commentFinish('error', 'Não foi possível enviar o comentário. Tente novamente.', $backUrl, $comment);
}

if (!$dbUser || (int) $dbUser['active'] !== 1) {
    commentRedirect('/app/views/auth/logout.php');
}

$role = (string) $dbUser['role'];

// CSRF (o token é gerado na tela do chamado)
$sessionToken = $_SESSION['csrf_ticket_comment'] ?? '';
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($sessionToken) || $sessionToken === '' ||
    !is_string($submittedToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    commentFinish('error', 'Sessão do formulário inválida. Atualize a página e tente novamente.', $backUrl, $comment);
}

// Validação do texto e dos anexos (antes de abrir a transação)
$errors = [];
$validAttachments = attValidate(attCollect($_FILES['attachments'] ?? null), $errors);

if ($errors) {
    commentFinish('error', implode(' ', $errors), $backUrl, $comment);
}

if ($comment === '' && !$validAttachments) {
    commentFinish('error', 'Escreva uma mensagem ou anexe um arquivo.', $backUrl);
}

if (mb_strlen($comment) > 5000) {
    commentFinish('error', 'A mensagem deve ter no máximo 5.000 caracteres.', $backUrl, $comment);
}

// Mesmo escopo da tela do chamado
$where = ['t.id = :ticket_id'];
$params = ['ticket_id' => $ticketId];

if ($role === 'supervisor') {
    $where[] = 'EXISTS (
        SELECT 1 FROM user_units scope_uu
        WHERE scope_uu.user_id = :scope_supervisor_id
          AND scope_uu.unit_id = t.unit_id
    )';
    $params['scope_supervisor_id'] = $currentUserId;
} elseif ($role === 'technician') {
    $where[] = "t.status <> 'pending_approval'";
} elseif ($role !== 'admin') {
    $where[] = 't.requester_id = :current_user_requester';
    $params['current_user_requester'] = $currentUserId;
}

$movedAttachments = [];

try {
    $pdo->beginTransaction();

    // Trava o chamado durante a gravação
    $ticketStmt = $pdo->prepare('
        SELECT t.id, t.status
        FROM tickets t
        WHERE ' . implode(' AND ', $where) . '
        LIMIT 1
        FOR UPDATE
    ');
    $ticketStmt->execute($params);
    $ticket = $ticketStmt->fetch(PDO::FETCH_ASSOC);

    if (!$ticket) {
        $pdo->rollBack();
        commentRedirect('/app/views/tickets/index.php');
    }

    if ($ticket['status'] === 'closed') {
        $pdo->rollBack();
        commentFinish('error', 'Este chamado está fechado e não recebe mais comentários.', $backUrl);
    }

    // Anexos (mesma pasta privada da abertura do chamado)
    $attachmentRef = null;
    $ids = [];

    if ($validAttachments) {
        attStore($pdo, $ticketId, $currentUserId, $validAttachments, $movedAttachments);

        // Os anexos que acabaram de ser gravados (o chamado está travado)
        $idsStmt = $pdo->prepare('
            SELECT id FROM attachments
            WHERE ticket_id = :ticket_id AND user_id = :user_id
            ORDER BY id DESC
            LIMIT ' . count($validAttachments)
        );
        $idsStmt->execute(['ticket_id' => $ticketId, 'user_id' => $currentUserId]);
        $ids = array_reverse(array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN)));
        $attachmentRef = 'att:' . implode(',', $ids);
    }

    $pdo->prepare('
        INSERT INTO ticket_history (ticket_id, user_id, action, old_value, new_value, comment, created_at)
        VALUES (:ticket_id, :user_id, \'commented\', NULL, :new_value, :comment, NOW())
    ')->execute([
        'ticket_id' => $ticketId,
        'user_id' => $currentUserId,
        'new_value' => $attachmentRef,
        'comment' => $comment !== '' ? $comment : null
    ]);

    $historyId = (int) $pdo->lastInsertId();

    $pdo->prepare('UPDATE tickets SET updated_at = NOW() WHERE id = :id')->execute(['id' => $ticketId]);

    $pdo->commit();

    // Dados para mostrar a mensagem na hora
    $sentFiles = [];

    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $filesStmt = $pdo->prepare('SELECT id, original_name, mime_type, file_size FROM attachments WHERE id IN (' . $placeholders . ') ORDER BY id ASC');
        $filesStmt->execute($ids);

        foreach ($filesStmt->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $sentFiles[] = [
                'url' => '/app/views/tickets/download.php?id=' . (int) $file['id'],
                'name' => (string) $file['original_name'],
                'size' => attHumanSize((int) $file['file_size']),
                'image' => str_starts_with((string) $file['mime_type'], 'image/')
            ];
        }
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    attCleanup($movedAttachments);
    error_log('Erro ao gravar comentário do chamado: ' . $e->getMessage());
    commentFinish('error', 'Não foi possível enviar o comentário. Verifique o log do sistema.', $backUrl, $comment);
}

$_SESSION['csrf_ticket_comment'] = bin2hex(random_bytes(32));
unset($_SESSION['ticket_comment_draft']);

if ($isAjax) {
    $nameParts = preg_split('/\s+/', trim((string) $dbUser['name'])) ?: [];
    $initials = mb_strtoupper(
        mb_substr($nameParts[0] ?? '', 0, 1) .
        (count($nameParts) > 1 ? mb_substr((string) end($nameParts), 0, 1) : '')
    );

    $roleLabels = [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ];

    $requesterStmt = $pdo->prepare('SELECT requester_id FROM tickets WHERE id = :id');
    $requesterStmt->execute(['id' => $ticketId]);
    $isRequester = (int) $requesterStmt->fetchColumn() === $currentUserId;

    // Mesma data/hora que a tela mostra (vinda do banco)
    $dateStmt = $pdo->prepare('SELECT created_at FROM ticket_history WHERE id = :id');
    $dateStmt->execute(['id' => $historyId]);
    $sentAt = (string) $dateStmt->fetchColumn();

    commentJson([
        'ok' => true,
        'csrf' => $_SESSION['csrf_ticket_comment'],
        'message' => [
            'initials' => $initials ?: '?',
            'role' => $isRequester ? 'Solicitante' : ($roleLabels[$role] ?? 'Usuário'),
            'requester' => $isRequester,
            'date' => date('d/m/Y \à\s H:i', $sentAt !== '' ? strtotime($sentAt) : time()),
            'text' => $comment,
            'files' => $sentFiles
        ]
    ]);
}

commentFinish('success', 'Mensagem enviada no chamado #' . $ticketId . '.', $backUrl);
