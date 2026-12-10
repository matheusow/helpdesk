<?php
declare(strict_types=1);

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

$role = $_SESSION['user']['role'] ?? '';

if (!in_array($role, ['admin', 'technician'], true)) {
    http_response_code(403);
    exit('Acesso negado.');
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

// Token CSRF dos formulários de usuários (inativar/reativar)
if (empty($_SESSION['csrf_users'])) {
    $_SESSION['csrf_users'] = bin2hex(random_bytes(32));
}

$csrfUsers = $_SESSION['csrf_users'];
$loggedUserId = (int) $_SESSION['user']['id'];

function escapeHtml($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function roleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Não definido';
}

// Filtros
$search = trim((string)($_GET['search'] ?? ''));
$tab = (string)($_GET['tab'] ?? 'all');
$filterRole = (string)($_GET['role'] ?? '');
$filterUnit = (string)($_GET['unit'] ?? '');

if (!in_array($tab, ['all', 'active', 'inactive'], true)) {
    $tab = 'all';
}

$allowedRoles = ['admin', 'supervisor', 'technician', 'collaborator'];

if (!in_array($filterRole, $allowedRoles, true)) {
    $filterRole = '';
}

// Unidades disponíveis
$unitStmt = $pdo->query("
    SELECT id, name
    FROM units
    WHERE active = 1
    ORDER BY name ASC
");

$unitsList = $unitStmt->fetchAll(PDO::FETCH_ASSOC);

// Consulta dos usuários
$sql = "
    SELECT
        u.id,
        u.name,
        u.username,
        u.email,
        u.role,
        u.active,
        u.created_at,
        GROUP_CONCAT(
            DISTINCT un.name
            ORDER BY un.name
            SEPARATOR ', '
        ) AS units,
        GROUP_CONCAT(
            DISTINCT un.id
            SEPARATOR ','
        ) AS unit_ids
    FROM users u
    LEFT JOIN user_units uu ON uu.user_id = u.id
    LEFT JOIN units un ON un.id = uu.unit_id
    GROUP BY
        u.id,
        u.name,
        u.username,
        u.email,
        u.role,
        u.active,
        u.created_at
    ORDER BY u.name ASC
";

$stmt = $pdo->query($sql);
$allUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Contadores gerais
$totalUsers = count($allUsers);
$activeUsers = 0;
$inactiveUsers = 0;

foreach ($allUsers as $user) {
    if ((int)$user['active'] === 1) {
        $activeUsers++;
    } else {
        $inactiveUsers++;
    }
}

// Aplicação dos filtros
$users = [];

foreach ($allUsers as $user) {
    $isActive = (int)$user['active'] === 1;

    if ($tab === 'active' && !$isActive) {
        continue;
    }

    if ($tab === 'inactive' && $isActive) {
        continue;
    }

    if ($filterRole !== '' && $user['role'] !== $filterRole) {
        continue;
    }

    if ($filterUnit !== '') {
        $userUnitIds = explode(',', (string)($user['unit_ids'] ?? ''));

        if (!in_array($filterUnit, $userUnitIds, true)) {
            continue;
        }
    }

    if ($search !== '') {
        $searchable = mb_strtolower(
            $user['name'] . ' ' .
            $user['username'] . ' ' .
            $user['email'],
            'UTF-8'
        );

        if (!str_contains($searchable, mb_strtolower($search, 'UTF-8'))) {
            continue;
        }
    }

    $users[] = $user;
}

$filteredCount = count($users);

$currentUserName = $_SESSION['user']['name'] ?? 'Usuário';


// Monta a URL da lista mantendo os filtros atuais
function usersUrl(array $changes): string
{
    $query = array_merge($_GET, $changes);
    unset($query['created'], $query['updated'], $query['status_updated'], $query['status_error']);

    $query = array_filter($query, function ($value) {
        return $value !== '' && $value !== null;
    });

    return '/app/views/users/index.php' . ($query ? '?' . http_build_query($query) : '');
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr($parts[0] ?? '', 0, 1, 'UTF-8');
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1, 'UTF-8') : '';

    return mb_strtoupper($first . $last, 'UTF-8') ?: '?';
}

$hasFilters = $search !== '' || $filterRole !== '' || $filterUnit !== '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Usuários | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .us-actions-col {
            width: 60px;
            text-align: right;
        }

        .us-dialog-icon {
            width: 44px;
            height: 44px;
            margin-bottom: 14px;
            display: grid;
            place-items: center;
            border-radius: 12px;
        }

        .us-dialog-icon svg {
            width: 22px;
            height: 22px;
        }

        .us-dialog-icon.is-inactivate {
            background: #fdeeee;
            color: #b03030;
        }

        .us-dialog-icon.is-activate {
            background: #e6f5ee;
            color: #1c7a52;
        }

        .jr2-table tr.is-inactive .jr2-person-name,
        .jr2-table tr.is-inactive td {
            color: var(--muted);
        }

        .jr2-table tr.is-inactive .jr2-avatar {
            opacity: .55;
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= escapeHtml($currentUserName) ?>
            <small><?= escapeHtml(roleLabel($role)) ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1>Usuários</h1>
                <p>Gerencie quem acessa o Help Desk JR e em quais unidades.</p>
            </div>
            <a href="/app/views/users/create.php" class="jr2-btn jr2-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Novo usuário
            </a>
        </div>

        <?php
        $notice = '';
        $noticeType = 'success';

        if (isset($_GET['created'])) {
            $notice = 'Usuário cadastrado com sucesso.';
        } elseif (isset($_GET['updated'])) {
            $notice = 'Usuário atualizado com sucesso.';
        } elseif (isset($_GET['status_updated'])) {
            $notice = ($_GET['status_updated'] ?? '') === 'activated'
                ? 'Usuário reativado. Ele já pode entrar no sistema.'
                : 'Usuário inativado. Ele não consegue mais entrar no sistema.';
        } elseif (isset($_GET['status_error'])) {
            $noticeType = 'error';
            $notice = [
                'self' => 'Você não pode inativar o seu próprio usuário.',
                'admin' => 'Somente o administrador pode alterar o status de um administrador.',
                'csrf' => 'Sessão do formulário inválida. Atualize a página e tente novamente.'
            ][(string) $_GET['status_error']] ?? 'Não foi possível alterar o status do usuário.';
        }
        ?>

        <?php if ($notice !== ''): ?>
            <div class="jr2-alert <?= $noticeType === 'success' ? 'jr2-alert-success' : 'jr2-alert-error' ?>" role="status">
                <?php if ($noticeType === 'success'): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?php endif; ?>
                <?= escapeHtml($notice) ?>
            </div>
        <?php endif; ?>

        <!-- Abas -->
        <nav class="jr2-tabs" aria-label="Filtrar por situação">
            <a href="<?= escapeHtml(usersUrl(['tab' => ''])) ?>" class="jr2-tab <?= $tab === 'all' ? 'active' : '' ?>">
                Todos <span class="jr2-tab-count"><?= (int) $totalUsers ?></span>
            </a>
            <a href="<?= escapeHtml(usersUrl(['tab' => 'active'])) ?>" class="jr2-tab <?= $tab === 'active' ? 'active' : '' ?>">
                Ativos <span class="jr2-tab-count"><?= (int) $activeUsers ?></span>
            </a>
            <a href="<?= escapeHtml(usersUrl(['tab' => 'inactive'])) ?>" class="jr2-tab <?= $tab === 'inactive' ? 'active' : '' ?>">
                Inativos <span class="jr2-tab-count"><?= (int) $inactiveUsers ?></span>
            </a>
        </nav>

        <!-- Filtros -->
        <form method="GET" class="jr2-filters" role="search">
            <?php if ($tab !== 'all'): ?>
                <input type="hidden" name="tab" value="<?= escapeHtml($tab) ?>">
            <?php endif; ?>

            <div class="jr2-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input
                    type="search"
                    name="search"
                    class="jr2-input"
                    value="<?= escapeHtml($search) ?>"
                    placeholder="Buscar por nome, login ou e-mail"
                    aria-label="Buscar usuários"
                >
            </div>

            <select name="role" class="jr2-select" aria-label="Filtrar por perfil" onchange="this.form.submit()">
                <option value="">Todos os perfis</option>
                <?php foreach ($allowedRoles as $availableRole): ?>
                    <option value="<?= escapeHtml($availableRole) ?>" <?= $filterRole === $availableRole ? 'selected' : '' ?>>
                        <?= escapeHtml(roleLabel($availableRole)) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="unit" class="jr2-select" aria-label="Filtrar por unidade" onchange="this.form.submit()">
                <option value="">Todas as unidades</option>
                <?php foreach ($unitsList as $unit): ?>
                    <option value="<?= (int) $unit['id'] ?>" <?= $filterUnit === (string) $unit['id'] ? 'selected' : '' ?>>
                        <?= escapeHtml($unit['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="jr2-btn jr2-btn-ghost">Buscar</button>

            <?php if ($hasFilters): ?>
                <a href="<?= escapeHtml(usersUrl(['search' => '', 'role' => '', 'unit' => ''])) ?>" class="jr2-clear">Limpar filtros</a>
            <?php endif; ?>
        </form>

        <section class="jr2-card" style="overflow:visible;">
            <div class="jr2-table-wrap" style="overflow:visible;">
                <table class="jr2-table" style="min-width:820px;">
                    <thead>
                        <tr>
                            <th>Usuário</th>
                            <th>Login</th>
                            <th>Perfil</th>
                            <th>Unidades</th>
                            <th>Situação</th>
                            <th>Cadastro</th>
                            <th class="us-actions-col"><span class="jr2-muted" style="font-weight:600;">Ações</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$users): ?>
                        <tr>
                            <td colspan="7">
                                <div class="jr2-empty">
                                    <div class="jr2-empty-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg>
                                    </div>
                                    <strong>Nenhum usuário encontrado</strong>
                                    <span>Tente outra aba ou limpe os filtros.</span>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $item): ?>
                            <?php
                            $isItemActive = (int) $item['active'] === 1;
                            $canManageItem = $role === 'admin' || $item['role'] !== 'admin';
                            $isSelf = (int) $item['id'] === $loggedUserId;
                            ?>
                            <tr class="<?= $isItemActive ? '' : 'is-inactive' ?>">
                                <td>
                                    <div class="jr2-person">
                                        <span class="jr2-avatar"><?= escapeHtml(initials((string) $item['name'])) ?></span>
                                        <div style="min-width:0;">
                                            <span class="jr2-person-name">
                                                <?= escapeHtml($item['name']) ?>
                                                <?php if ($isSelf): ?><span class="jr2-muted" style="font-weight:400;"> (você)</span><?php endif; ?>
                                            </span>
                                            <span class="jr2-person-sub"><?= escapeHtml($item['email'] ?: '—') ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td><?= escapeHtml($item['username']) ?></td>
                                <td><span class="jr2-tag"><?= escapeHtml(roleLabel((string) $item['role'])) ?></span></td>
                                <td><?= $item['units'] ? escapeHtml($item['units']) : '<span class="jr2-muted">—</span>' ?></td>
                                <td>
                                    <span class="jr2-status <?= $isItemActive ? 'jr2-status-active' : 'jr2-status-inactive' ?>">
                                        <?= $isItemActive ? 'Ativo' : 'Inativo' ?>
                                    </span>
                                </td>
                                <td class="jr2-date">
                                    <?= !empty($item['created_at']) ? date('d/m/Y', strtotime((string) $item['created_at'])) : '—' ?>
                                </td>
                                <td class="us-actions-col">
                                    <details class="jr2-menu">
                                        <summary class="jr2-icon-btn" title="Ações do usuário" aria-label="Ações do usuário">
                                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>
                                        </summary>
                                        <div class="jr2-menu-list">
                                            <?php if ($canManageItem): ?>
                                                <a href="/app/views/users/edit.php?id=<?= (int) $item['id'] ?>">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4z"/></svg>
                                                    Editar usuário
                                                </a>

                                                <?php if (!$isSelf): ?>
                                                    <form
                                                        method="POST"
                                                        action="/app/views/users/toggle_status.php"
                                                        class="js-status-form"
                                                        data-name="<?= escapeHtml($item['name']) ?>"
                                                        data-activate="<?= $isItemActive ? '0' : '1' ?>"
                                                    >
                                                        <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfUsers) ?>">
                                                        <input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
                                                        <input type="hidden" name="active" value="<?= $isItemActive ? '0' : '1' ?>">
                                                        <button type="submit" class="<?= $isItemActive ? 'is-danger' : '' ?>">
                                                            <?php if ($isItemActive): ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>
                                                                Inativar usuário
                                                            <?php else: ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>
                                                                Reativar usuário
                                                            <?php endif; ?>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="jr2-menu-note">Somente o administrador gerencia este usuário.</span>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <p class="jr2-footnote"><?= (int) $filteredCount ?> usuário(s) exibido(s).</p>
    </section>
</main>

<!-- Pop-up de confirmação: inativar / reativar -->
<dialog class="jr2-dialog jr2-dialog-sm" id="statusDialog" aria-labelledby="statusDialogTitle">
    <div class="jr2-dialog-body">
        <div class="us-dialog-icon" id="statusDialogIcon" aria-hidden="true"></div>
        <h2 id="statusDialogTitle"></h2>
        <p class="jr2-dialog-text" id="statusDialogText"></p>
        <div class="jr2-dialog-actions">
            <button type="button" class="jr2-btn jr2-btn-ghost" id="statusDialogCancel">Cancelar</button>
            <button type="button" class="jr2-btn" id="statusDialogConfirm"></button>
        </div>
    </div>
</dialog>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Fecha menus ⋮ ao clicar fora ou abrir outro
    document.addEventListener('click', function (event) {
        document.querySelectorAll('.jr2-menu[open]').forEach(function (menu) {
            if (!menu.contains(event.target)) {
                menu.removeAttribute('open');
            }
        });
    });

    var dialog = document.getElementById('statusDialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    var title = document.getElementById('statusDialogTitle');
    var text = document.getElementById('statusDialogText');
    var icon = document.getElementById('statusDialogIcon');
    var confirmBtn = document.getElementById('statusDialogConfirm');
    var cancelBtn = document.getElementById('statusDialogCancel');
    var pendingForm = null;

    var iconInactivate = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>';
    var iconActivate = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>';

    document.querySelectorAll('form.js-status-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') return;

            event.preventDefault();
            pendingForm = form;

            var name = form.dataset.name || 'este usuário';
            var activate = form.dataset.activate === '1';

            var menu = form.closest('.jr2-menu');
            if (menu) menu.removeAttribute('open');

            title.textContent = activate ? 'Reativar usuário?' : 'Inativar usuário?';
            text.textContent = activate
                ? name + ' voltará a conseguir entrar no Help Desk.'
                : name + ' não conseguirá mais entrar no Help Desk. Você pode reativá-lo depois.';
            icon.innerHTML = activate ? iconActivate : iconInactivate;
            icon.className = 'us-dialog-icon ' + (activate ? 'is-activate' : 'is-inactivate');
            confirmBtn.textContent = activate ? 'Reativar' : 'Inativar';
            confirmBtn.className = 'jr2-btn ' + (activate ? 'jr2-btn-primary' : 'jr2-btn-danger');
            confirmBtn.disabled = false;

            dialog.showModal();
        });
    });

    confirmBtn.addEventListener('click', function () {
        if (!pendingForm) return;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Salvando...';
        pendingForm.dataset.confirmed = '1';
        pendingForm.submit();
    });

    function closeDialog() {
        pendingForm = null;
        dialog.close();
    }

    cancelBtn.addEventListener('click', closeDialog);

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) closeDialog();
    });
});
</script>
</body>
</html>
