<?php
declare(strict_types=1);

/*
 * Help Desk JR - Dashboard (visual v2)
 *
 * Os números respeitam o perfil, com as mesmas regras da listagem de chamados:
 * - admin: todos os chamados.
 * - supervisor: chamados das unidades vinculadas a ele.
 * - technician: todas as unidades, sem os que aguardam aprovação.
 * - collaborator: somente os próprios chamados, nas unidades vinculadas.
 */

// ==========================================
// SESSÃO E AUTENTICAÇÃO
// ==========================================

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

$user = $_SESSION['user'];
$userId = (int) $user['id'];
$userRole = (string) ($user['role'] ?? 'collaborator');
$userName = (string) ($user['name'] ?? 'Usuário');

$isAdmin = $userRole === 'admin';
$isSupervisor = $userRole === 'supervisor';
$isTechnician = $userRole === 'technician';
$isCollaborator = !$isAdmin && !$isSupervisor && !$isTechnician;

// ==========================================
// BANCO DE DADOS
// ==========================================

require_once '/home1/spgvt567/private_helpdesk/database.php';

// ==========================================
// FUNÇÕES
// ==========================================

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function roleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Colaborador';
}

function statusLabel(string $status): string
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

function statusClass(string $status): string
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

function priorityLabel(string $priority): string
{
    return [
        'low' => 'Baixa',
        'normal' => 'Normal',
        'high' => 'Alta',
        'urgent' => 'Urgente'
    ][$priority] ?? $priority;
}

function dateLong(): string
{
    $days = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    $months = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    return ucfirst($days[(int) date('w')]) . ', ' . (int) date('j') . ' de ' . $months[(int) date('n') - 1];
}

function greeting(): string
{
    $hour = (int) date('G');

    if ($hour < 12) {
        return 'Bom dia';
    }

    return $hour < 18 ? 'Boa tarde' : 'Boa noite';
}

// ==========================================
// ESCOPO DO PERFIL
// ==========================================

$scope = [];
$scopeParams = [];

if ($isSupervisor) {
    $scope[] = 'EXISTS (SELECT 1 FROM user_units s_uu WHERE s_uu.user_id = :scope_user AND s_uu.unit_id = t.unit_id)';
    $scopeParams['scope_user'] = $userId;
} elseif ($isTechnician) {
    $scope[] = "t.status <> 'pending_approval'";
} elseif ($isCollaborator) {
    $scope[] = 't.requester_id = :scope_requester';
    $scope[] = 'EXISTS (SELECT 1 FROM user_units s_uu WHERE s_uu.user_id = :scope_user AND s_uu.unit_id = t.unit_id)';
    $scopeParams['scope_requester'] = $userId;
    $scopeParams['scope_user'] = $userId;
}

$scopeSql = $scope ? 'WHERE ' . implode(' AND ', $scope) : '';

// ==========================================
// DADOS
// ==========================================

$metrics = [
    'open' => 0,
    'progress' => 0,
    'approval' => 0,
    'resolved_today' => 0,
    'urgent' => 0,
    'total' => 0
];

$units = [];
$recentTickets = [];
$pageError = '';

try {
    $stmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN t.status = 'open' THEN 1 ELSE 0 END) AS open_tickets,
            SUM(CASE WHEN t.status = 'in_progress' THEN 1 ELSE 0 END) AS progress_tickets,
            SUM(CASE WHEN t.status = 'pending_approval' THEN 1 ELSE 0 END) AS approval_tickets,
            SUM(
                CASE
                    WHEN t.status IN ('resolved', 'closed')
                     AND DATE(COALESCE(t.resolved_at, t.closed_at)) = CURDATE()
                    THEN 1 ELSE 0
                END
            ) AS resolved_today,
            SUM(
                CASE
                    WHEN t.priority = 'urgent'
                     AND t.status NOT IN ('resolved', 'closed')
                    THEN 1 ELSE 0
                END
            ) AS urgent_tickets,
            COUNT(*) AS total_tickets
        FROM tickets t
        $scopeSql
    ");
    $stmt->execute($scopeParams);
    $data = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $metrics['open'] = (int) ($data['open_tickets'] ?? 0);
    $metrics['progress'] = (int) ($data['progress_tickets'] ?? 0);
    $metrics['approval'] = (int) ($data['approval_tickets'] ?? 0);
    $metrics['resolved_today'] = (int) ($data['resolved_today'] ?? 0);
    $metrics['urgent'] = (int) ($data['urgent_tickets'] ?? 0);
    $metrics['total'] = (int) ($data['total_tickets'] ?? 0);

    // Chamados por unidade (somente unidades que o perfil enxerga)
    $unitScope = '';
    $unitParams = [];

    if ($isSupervisor || $isCollaborator) {
        $unitScope = 'AND EXISTS (SELECT 1 FROM user_units v_uu WHERE v_uu.user_id = :unit_user AND v_uu.unit_id = u.id)';
        $unitParams['unit_user'] = $userId;
    }

    $ticketJoinScope = '';

    if ($isTechnician) {
        $ticketJoinScope = "AND t.status <> 'pending_approval'";
    } elseif ($isCollaborator) {
        $ticketJoinScope = 'AND t.requester_id = :join_requester';
        $unitParams['join_requester'] = $userId;
    }

    $stmt = $pdo->prepare("
        SELECT u.name, COUNT(t.id) AS total
        FROM units u
        LEFT JOIN tickets t ON t.unit_id = u.id $ticketJoinScope
        WHERE u.active = 1 $unitScope
        GROUP BY u.id, u.name
        ORDER BY total DESC, u.name ASC
        LIMIT 6
    ");
    $stmt->execute($unitParams);
    $units = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Chamados recentes
    $stmt = $pdo->prepare("
        SELECT
            t.id,
            t.subject,
            t.status,
            t.priority,
            t.created_at,
            requester.name AS requester_name,
            u.name AS unit_name
        FROM tickets t
        INNER JOIN users requester ON requester.id = t.requester_id
        LEFT JOIN units u ON u.id = t.unit_id
        $scopeSql
        ORDER BY t.created_at DESC
        LIMIT 8
    ");
    $stmt->execute($scopeParams);
    $recentTickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Erro ao carregar dashboard: ' . $e->getMessage());
    $pageError = 'Não foi possível carregar os indicadores. Consulte o log de erros.';
}

$maxUnit = 1;
foreach ($units as $unit) {
    $maxUnit = max($maxUnit, (int) $unit['total']);
}

$firstName = trim(explode(' ', trim($userName))[0] ?? '') ?: 'Usuário';
$listUrl = '/app/views/tickets/index.php';

// Cartões de indicadores
$cards = [
    [
        'label' => 'Abertos',
        'value' => $metrics['open'],
        'desc' => 'Aguardando atendimento',
        'url' => $listUrl . '?status=open',
        'tone' => 'is-warning',
        'icon' => '<path d="M4 7h16M4 12h16M4 17h10"/>'
    ],
    [
        'label' => 'Em atendimento',
        'value' => $metrics['progress'],
        'desc' => 'Em execução pela equipe',
        'url' => $listUrl . '?status=in_progress',
        'tone' => 'is-info',
        'icon' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'
    ],
];

if (!$isTechnician) {
    $cards[] = [
        'label' => 'Aguardando aprovação',
        'value' => $metrics['approval'],
        'desc' => $isSupervisor ? 'Precisam da sua análise' : 'Com o supervisor da unidade',
        'url' => $listUrl . '?status=pending_approval',
        'tone' => 'is-warning',
        'icon' => '<path d="M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7l8-4z"/>'
    ];
} else {
    $cards[] = [
        'label' => 'Urgentes',
        'value' => $metrics['urgent'],
        'desc' => 'Ainda não resolvidos',
        'url' => $listUrl . '?priority=urgent',
        'tone' => 'is-danger',
        'icon' => '<path d="M12 8v5M12 17h.01"/><circle cx="12" cy="12" r="9"/>'
    ];
}

$cards[] = [
    'label' => 'Finalizados hoje',
    'value' => $metrics['resolved_today'],
    'desc' => 'Resolvidos ou fechados hoje',
    'url' => $listUrl . '?status=resolved',
    'tone' => 'is-success',
    'icon' => '<path d="M5 12l5 5 9-10"/>'
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
</head>
<body class="jr2">
<?php require_once __DIR__ . '/app/views/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= e($userName) ?>
            <small><?= e(roleLabel($userRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1><?= e(greeting()) ?>, <?= e($firstName) ?></h1>
                <p><?= e(dateLong()) ?> · Visão geral do atendimento de TI</p>
            </div>
            <a href="/app/views/tickets/create.php" class="jr2-btn jr2-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Novo chamado
            </a>
        </div>

        <?php if ($pageError !== ''): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= e($pageError) ?>
            </div>
        <?php endif; ?>

        <?php if ($isSupervisor && $metrics['approval'] > 0): ?>
            <div class="jr2-alert jr2-alert-warning">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7l8-4z"/></svg>
                <div>
                    Você tem <strong><?= (int) $metrics['approval'] ?></strong> chamado(s) aguardando sua aprovação.
                    <a href="<?= e($listUrl) ?>?status=pending_approval" style="color:inherit;font-weight:600;">Analisar agora</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Indicadores -->
        <section class="jr2-stats">
            <?php foreach ($cards as $card): ?>
                <a href="<?= e($card['url']) ?>" class="jr2-stat">
                    <div class="jr2-stat-top">
                        <?= e($card['label']) ?>
                        <span class="jr2-stat-icon <?= e($card['tone']) ?>">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $card['icon'] ?></svg>
                        </span>
                    </div>
                    <div class="jr2-stat-value"><?= (int) $card['value'] ?></div>
                    <div class="jr2-stat-desc"><?= e($card['desc']) ?></div>
                </a>
            <?php endforeach; ?>
        </section>

        <!-- Painéis -->
        <section class="jr2-grid-2">
            <div class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Chamados por unidade</h2>
                </div>
                <div class="jr2-card-body">
                    <?php if (!$units): ?>
                        <p class="jr2-muted" style="margin:0;font-size:13px;">Nenhuma unidade para exibir.</p>
                    <?php else: ?>
                        <?php foreach ($units as $unit): ?>
                            <?php
                            $total = (int) $unit['total'];
                            $width = round(($total / $maxUnit) * 100, 1);
                            ?>
                            <div class="jr2-bar-row">
                                <div class="jr2-bar-label">
                                    <span><?= e($unit['name']) ?></span>
                                    <strong><?= $total ?></strong>
                                </div>
                                <div class="jr2-bar-track">
                                    <div class="jr2-bar-fill" style="width: <?= $width ?>%"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Resumo</h2>
                </div>
                <div class="jr2-card-body" style="padding-top:6px;padding-bottom:8px;">
                    <div class="jr2-list-row">
                        <span>Total de chamados</span>
                        <strong><?= (int) $metrics['total'] ?></strong>
                    </div>
                    <div class="jr2-list-row">
                        <span>Aguardando atendimento</span>
                        <strong><?= (int) $metrics['open'] ?></strong>
                    </div>
                    <div class="jr2-list-row">
                        <span>Em atendimento</span>
                        <strong><?= (int) $metrics['progress'] ?></strong>
                    </div>
                    <div class="jr2-list-row">
                        <span>Urgentes em aberto</span>
                        <strong><?= (int) $metrics['urgent'] ?></strong>
                    </div>
                </div>
            </div>
        </section>

        <!-- Chamados recentes -->
        <section class="jr2-card">
            <div class="jr2-card-head">
                <h2>Chamados recentes</h2>
                <a href="<?= e($listUrl) ?>">Ver todos →</a>
            </div>
            <div class="jr2-table-wrap">
                <table class="jr2-table" style="min-width:720px;">
                    <thead>
                        <tr>
                            <th>Chamado</th>
                            <th>Solicitante</th>
                            <th>Unidade</th>
                            <th>Prioridade</th>
                            <th>Status</th>
                            <th>Abertura</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$recentTickets): ?>
                        <tr>
                            <td colspan="6">
                                <div class="jr2-empty">
                                    <div class="jr2-empty-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
                                    </div>
                                    <strong>Nenhum chamado ainda</strong>
                                    <span>Os chamados mais recentes aparecem aqui.</span>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($recentTickets as $ticket): ?>
                            <tr>
                                <td>
                                    <span class="jr2-id">#<?= (int) $ticket['id'] ?></span>
                                    <span class="jr2-subject" title="<?= e($ticket['subject']) ?>"><?= e($ticket['subject']) ?></span>
                                </td>
                                <td><?= e($ticket['requester_name']) ?></td>
                                <td><?= e($ticket['unit_name'] ?? '—') ?></td>
                                <td>
                                    <span class="jr2-priority jr2-priority-<?= e($ticket['priority']) ?>">
                                        <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                                        <?= e(priorityLabel((string) $ticket['priority'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="jr2-status jr2-status-<?= e(statusClass((string) $ticket['status'])) ?>">
                                        <?= e(statusLabel((string) $ticket['status'])) ?>
                                    </span>
                                </td>
                                <td class="jr2-date">
                                    <?php $createdTs = strtotime((string) $ticket['created_at']); ?>
                                    <span class="jr2-date-day"><?= date('d/m/Y', $createdTs) ?></span>
                                    <span class="jr2-date-time"><?= date('H:i', $createdTs) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
</body>
</html>
