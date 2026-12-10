<?php
declare(strict_types=1);

/*
 * Help Desk JR - Listagem de chamados (visual v2)
 * Acesso:
 * - admin: visualiza todos os chamados.
 * - supervisor: visualiza chamados das unidades vinculadas ao seu cadastro
 *   e aprova/recusa os que aguardam aprovação (pop-up "Analisar").
 * - technician: visualiza chamados de todas as unidades, exceto os aguardando aprovação.
 * - collaborator: visualiza somente os próprios chamados da unidade vinculada.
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

$currentUserId = (int) $_SESSION['user']['id'];
$currentUserRole = (string) ($_SESSION['user']['role'] ?? 'collaborator');
$currentUserName = (string) ($_SESSION['user']['name'] ?? 'Usuário');
$isAdmin = $currentUserRole === 'admin';
$isSupervisor = $currentUserRole === 'supervisor';
$isTechnician = $currentUserRole === 'technician';
$canFilterUnits = in_array($currentUserRole, ['admin', 'supervisor', 'technician'], true);

require_once '/home1/spgvt567/private_helpdesk/database.php';

function ticketEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function ticketStatusLabel(string $status): string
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

function ticketPriorityLabel(string $priority): string
{
    return [
        'low' => 'Baixa',
        'normal' => 'Normal',
        'high' => 'Alta',
        'urgent' => 'Urgente'
    ][$priority] ?? $priority;
}

function ticketRoleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Usuário';
}

// Monta a URL da listagem mantendo os filtros atuais
function ticketListUrl(array $changes): string
{
    $query = array_merge($_GET, $changes);

    $query = array_filter($query, function ($value) {
        return $value !== '' && $value !== null;
    });

    return '/app/views/tickets/index.php' . ($query ? '?' . http_build_query($query) : '');
}

$search = trim((string) ($_GET['q'] ?? ''));
$status = (string) ($_GET['status'] ?? '');
$priority = (string) ($_GET['priority'] ?? '');
$unitId = filter_input(INPUT_GET, 'unit_id', FILTER_VALIDATE_INT);
$unitId = $unitId !== false && $unitId !== null && $unitId > 0 ? $unitId : null;

// "Meus chamados": técnico e administrador veem só os chamados que assumiram
$canFilterMine = $isTechnician || $isAdmin;
$onlyMine = $canFilterMine && (string) ($_GET['mine'] ?? '') === '1';

$allowedStatuses = ['open', 'in_progress', 'pending', 'pending_approval', 'resolved', 'closed'];
if ($isTechnician) {
    // Chamados ainda não aprovados não entram na fila da equipe técnica.
    $allowedStatuses = ['open', 'in_progress', 'pending', 'resolved', 'closed'];
}
$allowedPriorities = ['low', 'normal', 'high', 'urgent'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = '';
}
if (!in_array($priority, $allowedPriorities, true)) {
    $priority = '';
}

/*
 * Filtros base: escopo do perfil + busca + prioridade + unidade.
 * O status entra separado para que as abas mostrem a contagem de cada status.
 */
$where = [];
$params = [];

if ($isSupervisor) {
    // Supervisor enxerga somente chamados das unidades associadas ao seu usuário.
    $where[] = 'EXISTS (
        SELECT 1
        FROM user_units scope_uu
        WHERE scope_uu.user_id = :scope_supervisor_id
          AND scope_uu.unit_id = t.unit_id
    )';
    $params['scope_supervisor_id'] = $currentUserId;
} elseif ($isTechnician) {
    // Técnico atende chamados de qualquer unidade, mas não vê os que aguardam aprovação.
    $where[] = "t.status <> 'pending_approval'";
} elseif (!$isAdmin) {
    // Colaborador acompanha somente chamados próprios em unidade vinculada ao cadastro.
    $where[] = 't.requester_id = :current_user_requester';
    $params['current_user_requester'] = $currentUserId;
    $where[] = 'EXISTS (
        SELECT 1
        FROM user_units scope_uu
        WHERE scope_uu.user_id = :scope_collaborator_id
          AND scope_uu.unit_id = t.unit_id
    )';
    $params['scope_collaborator_id'] = $currentUserId;
}

if ($search !== '') {
    $where[] = '(t.subject LIKE :search_subject OR t.description LIKE :search_description OR requester.name LIKE :search_requester OR CAST(t.id AS CHAR) = :search_id)';
    $like = '%' . $search . '%';
    $params['search_subject'] = $like;
    $params['search_description'] = $like;
    $params['search_requester'] = $like;
    $params['search_id'] = ltrim($search, '#');
}

if ($priority !== '') {
    $where[] = 't.priority = :priority';
    $params['priority'] = $priority;
}

if ($unitId !== null && $canFilterUnits) {
    $where[] = 't.unit_id = :unit_id';
    $params['unit_id'] = $unitId;
}

if ($onlyMine) {
    $where[] = 't.assigned_to_id = :mine_user_id';
    $params['mine_user_id'] = $currentUserId;
}

$baseWhereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$baseParams = $params;

if ($status !== '') {
    $where[] = 't.status = :status';
    $params['status'] = $status;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$statusCounts = array_fill_keys($allowedStatuses, 0);
$allCount = 0;

try {
    $units = [];
    if ($isAdmin || $isTechnician) {
        $unitStmt = $pdo->query('SELECT id, name FROM units WHERE active = 1 ORDER BY name ASC');
        $units = $unitStmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($isSupervisor) {
        $unitStmt = $pdo->prepare('SELECT u.id, u.name
            FROM units u
            INNER JOIN user_units uu ON uu.unit_id = u.id
            WHERE u.active = 1 AND uu.user_id = :user_id
            ORDER BY u.name ASC');
        $unitStmt->execute(['user_id' => $currentUserId]);
        $units = $unitStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Contagem por status (para as abas)
    $countSql = "
        SELECT t.status, COUNT(*) AS total
        FROM tickets t
        INNER JOIN users requester ON requester.id = t.requester_id
        $baseWhereSql
        GROUP BY t.status
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($baseParams);

    foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rowStatus = (string) $row['status'];
        if (array_key_exists($rowStatus, $statusCounts)) {
            $statusCounts[$rowStatus] = (int) $row['total'];
            $allCount += (int) $row['total'];
        }
    }

    $totalTickets = $status !== '' ? ($statusCounts[$status] ?? 0) : $allCount;

    // Quantos chamados em andamento estão com o usuário (selo do botão "Meus chamados")
    $mineActiveCount = 0;
    if ($canFilterMine) {
        $mineStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM tickets t
            WHERE t.assigned_to_id = :user_id
              AND t.status NOT IN ('resolved', 'closed', 'pending_approval')
        ");
        $mineStmt->execute(['user_id' => $currentUserId]);
        $mineActiveCount = (int) $mineStmt->fetchColumn();
    }

    $listSql = "
        SELECT
            t.id,
            t.subject,
            t.status,
            t.priority,
            t.created_at,
            t.unit_id,
            t.assigned_to_id,
            t.description,
            requester.name AS requester_name,
            technician.name AS technician_name,
            u.name AS unit_name,
            c.name AS category_name
        FROM tickets t
        INNER JOIN users requester ON requester.id = t.requester_id
        LEFT JOIN users technician ON technician.id = t.assigned_to_id
        LEFT JOIN units u ON u.id = t.unit_id
        LEFT JOIN categories c ON c.id = t.category_id
        $whereSql
        ORDER BY
            CASE t.priority
                WHEN 'urgent' THEN 1
                WHEN 'high' THEN 2
                WHEN 'normal' THEN 3
                WHEN 'low' THEN 4
                ELSE 5
            END,
            t.created_at DESC
        LIMIT 100
    ";

    $listStmt = $pdo->prepare($listSql);
    $listStmt->execute($params);
    $tickets = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Anexos de cada chamado listado (abertura e conversa), para o pop-up "Analisar".
     * Os IDs vêm da própria lista, que já respeita a permissão de cada perfil.
     */
    $ticketAttachments = [];
    $listedIds = array_map(fn ($t) => (int) $t['id'], $tickets);

    if ($listedIds) {
        $in = implode(',', $listedIds); // somente inteiros

        $attStmt = $pdo->query("
            SELECT id, ticket_id, original_name, mime_type, file_size
            FROM attachments
            WHERE ticket_id IN ($in)
            ORDER BY id ASC
        ");
        foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
            $size = (int) $att['file_size'];
            $ticketAttachments[(int) $att['ticket_id']][] = [
                'url' => '/app/views/tickets/download.php?id=' . (int) $att['id'],
                'name' => (string) $att['original_name'],
                'size' => $size >= 1048576
                    ? number_format($size / 1048576, 1, ',', '.') . ' MB'
                    : max(1, (int) round($size / 1024)) . ' KB',
                'image' => str_starts_with((string) $att['mime_type'], 'image/')
            ];
        }
    }

} catch (Throwable $e) {
    error_log('Erro ao listar chamados: ' . $e->getMessage());
    http_response_code(500);
    $tickets = [];
    $units = [];
    $totalTickets = 0;
    $mineActiveCount = 0;
    $pageError = 'Não foi possível carregar os chamados. Consulte o log de erros.';
}

$pageError = $pageError ?? '';
$hasExtraFilters = $search !== '' || $priority !== '' || $unitId !== null;

// Aprovação: somente supervisor, nas unidades ativas vinculadas a ele.
// Administrador apenas visualiza o chamado no pop-up (sem aceitar ou recusar).
// A validação definitiva é feita novamente no approvals.php.
$canApprove = $isSupervisor;
$canViewPending = $isSupervisor || $isAdmin || $isTechnician;

// Técnico: pop-up "Visualizar" com as opções Fechar ou Atender (assumir o chamado)
$actionsCsrf = '';
if ($isTechnician) {
    if (empty($_SESSION['csrf_ticket_actions'])) {
        $_SESSION['csrf_ticket_actions'] = bin2hex(random_bytes(32));
    }
    $actionsCsrf = $_SESSION['csrf_ticket_actions'];
}
$approvalUnitIds = $canViewPending ? array_map('intval', array_column($units, 'id')) : [];

$approvalCsrf = '';
if ($canApprove) {
    if (empty($_SESSION['csrf_approvals'])) {
        $_SESSION['csrf_approvals'] = bin2hex(random_bytes(32));
    }
    $approvalCsrf = $_SESSION['csrf_approvals'];
}

// Mensagem de retorno da aprovação/recusa
$ticketsFlash = null;
if (!empty($_SESSION['tickets_flash']) && is_array($_SESSION['tickets_flash'])) {
    $ticketsFlash = $_SESSION['tickets_flash'];
    unset($_SESSION['tickets_flash']);
}

// Classe visual de cada status
$statusClass = [
    'open' => 'open',
    'in_progress' => 'progress',
    'pending' => 'pending',
    'pending_approval' => 'approval',
    'resolved' => 'resolved',
    'closed' => 'closed'
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chamados | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .tl-head-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
        }

        .tl-scope {
            display: inline-flex;
            align-items: center;
            gap: 2px;
            height: 40px;
            padding: 3px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            background: #f1f0ec;
            box-sizing: border-box;
        }

        .tl-scope-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            height: 100%;
            padding: 0 12px;
            border-radius: 7px;
            color: var(--text-2);
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            white-space: nowrap;
            transition: background .15s ease, color .15s ease, box-shadow .15s ease;
        }

        .tl-scope-btn:hover {
            color: var(--text);
        }

        .tl-scope-btn.active {
            background: #fff;
            color: var(--text);
            font-weight: 600;
            box-shadow: 0 1px 3px rgba(20, 20, 20, .1);
        }

        .tl-scope-count {
            min-width: 18px;
            height: 18px;
            padding: 0 5px;
            display: inline-grid;
            place-items: center;
            border-radius: 9px;
            background: var(--primary);
            color: #fff;
            font-size: 11px;
            font-weight: 600;
            box-sizing: border-box;
        }

        @media (max-width: 640px) {
            .tl-head-actions { justify-content: flex-start; }
        }

        #jrReviewDialog [hidden] { display: none !important; }
        .jr2-close {
            width: 32px; height: 32px; flex: 0 0 auto;
            display: grid; place-items: center;
            padding: 0; border: 0; border-radius: 8px;
            background: transparent; color: var(--muted, #8f8d87);
            cursor: pointer; transition: background .15s ease, color .15s ease;
        }
        .jr2-close:hover { background: #f1f0ec; color: var(--text, #292929); }
        .jr2-close svg { width: 18px; height: 18px; }
        .jr2-subject-link { text-decoration: none; }
        .jr2-subject-link:hover { text-decoration: underline; text-underline-offset: 3px; }

        /* Anexos no pop-up "Analisar" */
        .rv-atts { margin-top: 14px; }
        .rv-atts[hidden] { display: none; }

        .rv-att-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 8px;
            margin-top: 6px;
        }

        .rv-att {
            display: flex;
            align-items: center;
            gap: 9px;
            min-width: 0;
            padding: 7px;
            border: 1px solid var(--border-soft, #ecebe6);
            border-radius: 10px;
            color: var(--text);
            text-decoration: none;
            transition: border-color .15s ease, background .15s ease;
        }

        .rv-att:hover { border-color: var(--border-strong, #cfcdc6); background: #faf9f6; }

        .rv-att-thumb {
            width: 40px;
            height: 40px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            overflow: hidden;
            border-radius: 7px;
            background: #f1f0ec;
            color: var(--text-2);
        }

        .rv-att-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .rv-att-thumb svg { width: 20px; height: 20px; }

        .rv-att-info { display: flex; flex-direction: column; min-width: 0; }

        .rv-att-name {
            overflow: hidden;
            font-size: 12px;
            font-weight: 500;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .rv-att-size { color: var(--muted); font-size: 11px; }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= ticketEscape($currentUserName) ?>
            <small><?= ticketEscape(ticketRoleLabel($currentUserRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1>Chamados</h1>
                <p>
                    <?php if ($onlyMine): ?>
                        Chamados que você assumiu.
                    <?php elseif ($isAdmin): ?>
                        Todos os chamados do Help Desk JR.
                    <?php elseif ($isSupervisor): ?>
                        Chamados das unidades vinculadas a você.
                    <?php elseif ($isTechnician): ?>
                        Fila de atendimento de todas as unidades.
                    <?php else: ?>
                        Acompanhe os chamados que você abriu.
                    <?php endif; ?>
                </p>
            </div>
            <div class="tl-head-actions">
                <?php if ($canFilterMine): ?>
                    <nav class="tl-scope" aria-label="Quais chamados mostrar">
                        <a href="<?= ticketEscape(ticketListUrl(['mine' => ''])) ?>" class="tl-scope-btn <?= !$onlyMine ? 'active' : '' ?>" <?= !$onlyMine ? 'aria-current="true"' : '' ?>>Todos</a>
                        <a href="<?= ticketEscape(ticketListUrl(['mine' => '1'])) ?>" class="tl-scope-btn <?= $onlyMine ? 'active' : '' ?>" <?= $onlyMine ? 'aria-current="true"' : '' ?>>
                            Meus chamados
                            <?php if ($mineActiveCount > 0): ?>
                                <span class="tl-scope-count" title="Em andamento com você"><?= (int) $mineActiveCount ?></span>
                            <?php endif; ?>
                        </a>
                    </nav>
                <?php endif; ?>

                <!-- Todos os perfis podem abrir chamados; as regras ficam no create.php -->
                <a href="/app/views/tickets/create.php" class="jr2-btn jr2-btn-primary">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    Novo chamado
                </a>
            </div>
        </div>

        <?php if ($pageError !== ''): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= ticketEscape($pageError) ?>
            </div>
        <?php endif; ?>

        <?php if ($ticketsFlash): ?>
            <?php $flashOk = ($ticketsFlash['type'] ?? '') === 'success'; ?>
            <div class="jr2-alert <?= $flashOk ? 'jr2-alert-success' : 'jr2-alert-error' ?>" role="status">
                <?php if ($flashOk): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?php endif; ?>
                <?= ticketEscape($ticketsFlash['message'] ?? '') ?>
            </div>
        <?php endif; ?>

        <!-- Abas por status -->
        <nav class="jr2-tabs" aria-label="Filtrar por status">
            <a href="<?= ticketEscape(ticketListUrl(['status' => ''])) ?>" class="jr2-tab <?= $status === '' ? 'active' : '' ?>">
                Todos
                <span class="jr2-tab-count"><?= (int) $allCount ?></span>
            </a>
            <?php foreach ($allowedStatuses as $item): ?>
                <a href="<?= ticketEscape(ticketListUrl(['status' => $item])) ?>" class="jr2-tab <?= $status === $item ? 'active' : '' ?>">
                    <?= ticketEscape(ticketStatusLabel($item)) ?>
                    <span class="jr2-tab-count <?= $item === 'pending_approval' && $statusCounts[$item] > 0 && $status !== $item ? 'is-attention' : '' ?>">
                        <?= (int) $statusCounts[$item] ?>
                    </span>
                </a>
            <?php endforeach; ?>
        </nav>

        <!-- Filtros -->
        <form method="GET" class="jr2-filters" role="search">
            <?php if ($status !== ''): ?>
                <input type="hidden" name="status" value="<?= ticketEscape($status) ?>">
            <?php endif; ?>
            <?php if ($onlyMine): ?>
                <input type="hidden" name="mine" value="1">
            <?php endif; ?>

            <div class="jr2-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input
                    type="search"
                    name="q"
                    class="jr2-input"
                    value="<?= ticketEscape($search) ?>"
                    placeholder="Buscar por número, assunto ou solicitante"
                    aria-label="Buscar chamados"
                >
            </div>

            <select name="priority" class="jr2-select" aria-label="Filtrar por prioridade" onchange="this.form.submit()">
                <option value="">Todas as prioridades</option>
                <?php foreach ($allowedPriorities as $item): ?>
                    <option value="<?= ticketEscape($item) ?>" <?= $priority === $item ? 'selected' : '' ?>>
                        <?= ticketEscape(ticketPriorityLabel($item)) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <?php if ($canFilterUnits): ?>
                <select name="unit_id" class="jr2-select" aria-label="Filtrar por unidade" onchange="this.form.submit()">
                    <option value="">Todas as unidades</option>
                    <?php foreach ($units as $unit): ?>
                        <option value="<?= (int) $unit['id'] ?>" <?= $unitId === (int) $unit['id'] ? 'selected' : '' ?>>
                            <?= ticketEscape($unit['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>

            <button type="submit" class="jr2-btn jr2-btn-ghost">Buscar</button>

            <?php if ($hasExtraFilters): ?>
                <a href="<?= ticketEscape(ticketListUrl(['q' => '', 'priority' => '', 'unit_id' => ''])) ?>" class="jr2-clear">Limpar filtros</a>
            <?php endif; ?>
        </form>

        <section class="jr2-card">
            <div class="jr2-table-wrap">
                <table class="jr2-table">
                    <thead>
                        <tr>
                            <th>Chamado</th>
                            <th>Solicitante</th>
                            <th>Unidade</th>
                            <th>Técnico</th>
                            <th>Prioridade</th>
                            <th>Status</th>
                            <th>Abertura</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$tickets): ?>
                        <tr>
                            <td colspan="7">
                                <div class="jr2-empty">
                                    <div class="jr2-empty-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
                                    </div>
                                    <strong><?= $onlyMine ? 'Nenhum chamado com você' : 'Nenhum chamado por aqui' ?></strong>
                                    <span>
                                        <?= $onlyMine && $status === '' && !$hasExtraFilters
                                            ? 'Quando você assumir um chamado (botão "Atender"), ele aparece aqui.'
                                            : (($status !== '' || $hasExtraFilters)
                                            ? 'Tente outra aba ou limpe os filtros.'
                                            : 'Quando um chamado for aberto, ele aparece nesta lista.') ?>
                                    </span>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tickets as $ticket): ?>
                            <tr>
                                <td>
                                    <span class="jr2-id">#<?= (int) $ticket['id'] ?></span>
                                    <a class="jr2-subject jr2-subject-link" href="/app/views/tickets/view.php?id=<?= (int) $ticket['id'] ?>" title="Abrir chamado: <?= ticketEscape($ticket['subject']) ?>"><?= ticketEscape($ticket['subject']) ?></a>
                                </td>
                                <td><?= ticketEscape($ticket['requester_name']) ?></td>
                                <td><?= ticketEscape($ticket['unit_name'] ?? '—') ?></td>
                                <td>
                                    <?php if (!empty($ticket['technician_name'])): ?>
                                        <?= ticketEscape($ticket['technician_name']) ?>
                                    <?php else: ?>
                                        <span class="jr2-muted" title="Não atribuído">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="jr2-priority jr2-priority-<?= ticketEscape($ticket['priority']) ?>">
                                        <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                                        <?= ticketEscape(ticketPriorityLabel($ticket['priority'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="jr2-status-cell">
                                        <span class="jr2-status jr2-status-<?= ticketEscape($statusClass[$ticket['status']] ?? 'closed') ?>">
                                            <?= ticketEscape(ticketStatusLabel($ticket['status'])) ?>
                                        </span>
                                        <?php if (
                                            $isAdmin ||
                                            $isTechnician ||
                                            (
                                                $isSupervisor &&
                                                $ticket['status'] === 'pending_approval' &&
                                                in_array((int) $ticket['unit_id'], $approvalUnitIds, true)
                                            )
                                        ): ?>
                                            <button
                                                type="button"
                                                class="jr2-review"
                                                data-review
                                                data-id="<?= (int) $ticket['id'] ?>"
                                                data-subject="<?= ticketEscape($ticket['subject']) ?>"
                                                data-description="<?= ticketEscape($ticket['description']) ?>"
                                                data-requester="<?= ticketEscape($ticket['requester_name']) ?>"
                                                data-unit="<?= ticketEscape($ticket['unit_name'] ?? '—') ?>"
                                                data-category="<?= ticketEscape($ticket['category_name'] ?? '—') ?>"
                                                data-priority="<?= ticketEscape(ticketPriorityLabel($ticket['priority'])) ?>"
                                                data-created="<?= $ticket['created_at'] ? date('d/m/Y H:i', strtotime($ticket['created_at'])) : '—' ?>"
                                                data-pending="<?= $ticket['status'] === 'pending_approval' ? '1' : '0' ?>"
                                                data-attachments="<?= ticketEscape(json_encode($ticketAttachments[(int) $ticket['id']] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
                                                data-assignee="<?= ticketEscape($ticket['technician_name'] ?? '') ?>"
                                                data-mine="<?= (int) $ticket['assigned_to_id'] === $currentUserId ? '1' : '0' ?>"
                                                data-can-assume="<?= empty($ticket['assigned_to_id']) && in_array($ticket['status'], ['open', 'in_progress', 'pending'], true) ? '1' : '0' ?>"
                                            >
                                                <?= $canApprove ? 'Analisar' : 'Visualizar' ?>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="jr2-date">
                                    <?php if ($ticket['created_at']): ?>
                                        <?php $createdTs = strtotime((string) $ticket['created_at']); ?>
                                        <span class="jr2-date-day"><?= date('d/m/Y', $createdTs) ?></span>
                                        <span class="jr2-date-time"><?= date('H:i', $createdTs) ?></span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($totalTickets > 100): ?>
            <p class="jr2-footnote">Mostrando os 100 chamados mais prioritários de <?= (int) $totalTickets ?>. Use a busca ou os filtros para encontrar outros.</p>
        <?php endif; ?>
    </section>
</main>

<?php if ($canViewPending): ?>
<dialog class="jr2-dialog" id="jrReviewDialog" aria-labelledby="jrReviewTitle">
    <div class="jr2-dialog-body">
        <div class="jr2-dialog-head">
            <div>
                <span class="jr2-id" id="jrReviewId"></span>
                <h2 id="jrReviewTitle"></h2>
            </div>
            <button type="button" class="jr2-close" data-review-close aria-label="Fechar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>

        <div class="jr2-meta">
            <div><span>Solicitante</span><strong id="jrReviewRequester"></strong></div>
            <div><span>Unidade</span><strong id="jrReviewUnit"></strong></div>
            <div><span>Categoria</span><strong id="jrReviewCategory"></strong></div>
            <div><span>Prioridade</span><strong id="jrReviewPriority"></strong></div>
            <div><span>Aberto em</span><strong id="jrReviewCreated"></strong></div>
        </div>

        <span class="jr2-label">Descrição</span>
        <p class="jr2-desc" id="jrReviewDescription"></p>

        <div class="rv-atts" id="jrReviewAtts" hidden>
            <span class="jr2-label" id="jrReviewAttsLabel">Anexos</span>
            <div class="rv-att-grid" id="jrReviewAttsGrid"></div>
        </div>

        <?php if ($canApprove): ?>
        <!-- Passo 1: decidir -->
        <div class="jr2-dialog-actions" id="jrReviewChoice">
            <button type="button" class="jr2-btn jr2-btn-danger-ghost" id="jrReviewRejectStart">Recusar</button>
            <form method="POST" action="/app/views/tickets/approvals.php" class="jr-review-once">
                <input type="hidden" name="csrf_token" value="<?= ticketEscape($approvalCsrf) ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="ticket_id" class="jr-review-ticket-id" value="">
                <button type="submit" class="jr2-btn jr2-btn-primary">Aceitar chamado</button>
            </form>
        </div>

        <!-- Passo 2 (recusa): justificativa obrigatória -->
        <form method="POST" action="/app/views/tickets/approvals.php" class="jr2-reject jr-review-once" id="jrReviewRejectForm" hidden>
            <input type="hidden" name="csrf_token" value="<?= ticketEscape($approvalCsrf) ?>">
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="ticket_id" class="jr-review-ticket-id" value="">
            <label for="jrReviewReason">Justificativa da recusa *</label>
            <textarea
                id="jrReviewReason"
                name="reason"
                minlength="10"
                maxlength="2000"
                required
                placeholder="Explique ao colaborador por que o chamado foi recusado."
            ></textarea>
            <div class="jr2-dialog-actions">
                <button type="button" class="jr2-btn jr2-btn-ghost" id="jrReviewRejectBack">Voltar</button>
                <button type="submit" class="jr2-btn jr2-btn-danger">Confirmar recusa</button>
            </div>
        </form>
        <?php elseif ($isTechnician): ?>
        <!-- Técnico: Fechar ou Atender -->
        <p class="jr2-help" id="jrTechNote" style="margin-top:14px;" hidden></p>
        <div class="jr2-dialog-actions">
            <button type="button" class="jr2-btn jr2-btn-ghost" data-review-close>Fechar</button>
            <form method="POST" action="/app/views/tickets/actions.php" class="jr-review-once" id="jrTechAssumeForm">
                <input type="hidden" name="csrf_token" value="<?= ticketEscape($actionsCsrf) ?>">
                <input type="hidden" name="action" value="assume">
                <input type="hidden" name="ticket_id" class="jr-review-ticket-id" value="">
                <button type="submit" class="jr2-btn jr2-btn-primary">Atender</button>
            </form>
            <a href="#" class="jr2-btn jr2-btn-primary" id="jrTechOpen" style="text-decoration:none;" hidden>Abrir chamado</a>
        </div>
        <?php else: ?>
        <!-- Administrador: somente visualização -->
        <p class="jr2-help" id="jrReviewPendingNote" style="margin-top:14px;">Este chamado aguarda a aprovação do supervisor da unidade.</p>
        <div class="jr2-dialog-actions">
            <a href="#" class="jr2-btn jr2-btn-ghost" id="jrReviewOpenPage">Abrir chamado completo</a>
            <button type="button" class="jr2-btn jr2-btn-primary" data-review-close>Fechar</button>
        </div>
        <?php endif; ?>
    </div>
</dialog>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var dialog = document.getElementById('jrReviewDialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    var choice = document.getElementById('jrReviewChoice');
    var rejectForm = document.getElementById('jrReviewRejectForm');
    var reason = document.getElementById('jrReviewReason');

    function setText(id, value) {
        document.getElementById(id).textContent = value || '—';
    }

    var openPage = document.getElementById('jrReviewOpenPage');

    // Anexos do chamado (imagens com miniatura; clicar abre em outra aba)
    var attsBox = document.getElementById('jrReviewAtts');
    var attsGrid = document.getElementById('jrReviewAttsGrid');
    var attsLabel = document.getElementById('jrReviewAttsLabel');
    var fileIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 14h6M9 17h4"/></svg>';

    function showAttachments(raw) {
        if (!attsBox) return;
        var list = [];
        try { list = JSON.parse(raw || '[]') || []; } catch (e) { list = []; }

        attsGrid.textContent = '';
        attsBox.hidden = list.length === 0;
        attsLabel.textContent = 'Anexos (' + list.length + ')';

        list.forEach(function (att) {
            if (typeof att.url !== 'string' || att.url.indexOf('/app/views/tickets/download.php?id=') !== 0) return;

            var link = document.createElement('a');
            link.className = 'rv-att';
            link.href = att.url;
            link.target = '_blank';
            link.rel = 'noopener';
            link.title = 'Abrir ' + att.name;

            var thumb = document.createElement('span');
            thumb.className = 'rv-att-thumb';
            if (att.image) {
                var img = document.createElement('img');
                img.src = att.url;
                img.alt = '';
                img.loading = 'lazy';
                thumb.appendChild(img);
            } else {
                thumb.innerHTML = fileIcon;
            }

            var info = document.createElement('span');
            info.className = 'rv-att-info';
            var name = document.createElement('span');
            name.className = 'rv-att-name';
            name.textContent = att.name;
            var size = document.createElement('span');
            size.className = 'rv-att-size';
            size.textContent = att.size;
            info.appendChild(name);
            info.appendChild(size);

            link.appendChild(thumb);
            link.appendChild(info);
            attsGrid.appendChild(link);
        });
    }

    function showChoice() {
        if (!choice || !rejectForm) return;
        choice.hidden = false;
        rejectForm.hidden = true;
        reason.value = '';
    }

    document.querySelectorAll('[data-review]').forEach(function (button) {
        button.addEventListener('click', function () {
            var id = button.getAttribute('data-id');
            setText('jrReviewId', '#' + id);
            setText('jrReviewTitle', button.getAttribute('data-subject'));
            setText('jrReviewRequester', button.getAttribute('data-requester'));
            setText('jrReviewUnit', button.getAttribute('data-unit'));
            setText('jrReviewCategory', button.getAttribute('data-category'));
            setText('jrReviewPriority', button.getAttribute('data-priority'));
            setText('jrReviewCreated', button.getAttribute('data-created'));
            setText('jrReviewDescription', button.getAttribute('data-description'));
            showAttachments(button.getAttribute('data-attachments'));

            dialog.querySelectorAll('.jr-review-ticket-id').forEach(function (input) {
                input.value = id;
            });

            // Técnico: mostra "Atender" só se o chamado estiver livre
            var techForm = document.getElementById('jrTechAssumeForm');
            var techOpen = document.getElementById('jrTechOpen');
            var techNote = document.getElementById('jrTechNote');
            if (techForm && techOpen && techNote) {
                var canAssume = button.getAttribute('data-can-assume') === '1';
                var mine = button.getAttribute('data-mine') === '1';
                var assignee = button.getAttribute('data-assignee');
                techForm.hidden = !canAssume;
                techOpen.hidden = canAssume;
                techOpen.href = '/app/views/tickets/view.php?id=' + encodeURIComponent(id);
                techNote.hidden = canAssume;
                techNote.textContent = mine
                    ? 'Você já está atendendo este chamado.'
                    : (assignee ? 'Este chamado está com ' + assignee + '.' : 'Este chamado não está disponível para atendimento.');
                var techBtn = techForm.querySelector('button[type="submit"]');
                if (techBtn) { techBtn.disabled = false; techBtn.textContent = 'Atender'; }
            }

            var pendingNote = document.getElementById('jrReviewPendingNote');
            if (pendingNote) pendingNote.hidden = button.getAttribute('data-pending') !== '1';

            if (openPage) openPage.href = '/app/views/tickets/view.php?id=' + encodeURIComponent(id);

            showChoice();
            dialog.showModal();
        });
    });

    var rejectStart = document.getElementById('jrReviewRejectStart');
    var rejectBack = document.getElementById('jrReviewRejectBack');

    if (rejectStart) {
        rejectStart.addEventListener('click', function () {
            choice.hidden = true;
            rejectForm.hidden = false;
            reason.focus();
        });
    }

    if (rejectBack) rejectBack.addEventListener('click', showChoice);

    dialog.querySelectorAll('[data-review-close]').forEach(function (button) {
        button.addEventListener('click', function () { dialog.close(); });
    });

    // Fecha ao clicar fora do pop-up
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) dialog.close();
    });

    // Evita clique duplo
    dialog.querySelectorAll('form.jr-review-once').forEach(function (form) {
        form.addEventListener('submit', function () {
            var submit = form.querySelector('button[type="submit"]');
            if (submit) {
                submit.disabled = true;
                submit.textContent = 'Enviando...';
            }
        });
    });
});
</script>
<?php endif; ?>

<script src="/assets/js/sidebar.js" defer></script>
</body>
</html>
