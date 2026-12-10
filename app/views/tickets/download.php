<?php
declare(strict_types=1);

/*
 * Help Desk JR - Abre/baixa um anexo de chamado
 *
 * O arquivo fica fora da pasta pública. Esta página confere se o usuário
 * pode ver o chamado (mesmas regras da tela do chamado) e só então entrega.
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
require_once __DIR__ . '/attachments_lib.php';

function downloadNotFound(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Anexo não encontrado ou sem permissão.');
}

$currentUserId = (int) $_SESSION['user']['id'];

$meStmt = $pdo->prepare('SELECT role, active FROM users WHERE id = :id LIMIT 1');
$meStmt->execute(['id' => $currentUserId]);
$me = $meStmt->fetch(PDO::FETCH_ASSOC);

if (!$me || (int) $me['active'] !== 1) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$role = (string) $me['role'];
$attachmentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!$attachmentId || $attachmentId < 1) {
    downloadNotFound();
}

// Mesmas regras de visualização do chamado
$where = ['a.id = :attachment_id'];
$params = ['attachment_id' => $attachmentId];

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

$stmt = $pdo->prepare('
    SELECT a.original_name, a.file_path, a.mime_type, a.file_size
    FROM attachments a
    INNER JOIN tickets t ON t.id = a.ticket_id
    WHERE ' . implode(' AND ', $where) . '
    LIMIT 1
');
$stmt->execute($params);
$attachment = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$attachment) {
    downloadNotFound();
}

// Confere que o caminho está dentro da pasta de anexos
$root = realpath(ATT_STORAGE_ROOT);
$path = realpath(ATT_STORAGE_ROOT . '/' . $attachment['file_path']);

if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
    error_log('Anexo ausente no disco: ' . $attachment['file_path']);
    downloadNotFound();
}

$mime = (string) $attachment['mime_type'];

if (!isset(ATT_ALLOWED[$mime])) {
    $mime = 'application/octet-stream';
}

// Imagens e PDF abrem no navegador; ?download=1 força baixar
$disposition = isset($_GET['download']) || $mime === 'application/octet-stream' ? 'attachment' : 'inline';
$name = (string) $attachment['original_name'];
$asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'anexo';

if (ob_get_level()) {
    ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disposition . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, no-store');

readfile($path);
exit;
