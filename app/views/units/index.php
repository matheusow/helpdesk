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

// Autenticação
if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

// Banco de dados
require_once '/home1/spgvt567/private_helpdesk/database.php';

// Permissão: somente administrador ativo.
// O perfil é lido do banco para valer mesmo se tiver mudado após o login.
$permStmt = $pdo->prepare("
    SELECT role, active
    FROM users
    WHERE id = :id
    LIMIT 1
");
$permStmt->execute(['id' => (int) $_SESSION['user']['id']]);
$permUser = $permStmt->fetch(PDO::FETCH_ASSOC);

if (
    !$permUser ||
    (int) $permUser['active'] !== 1 ||
    $permUser['role'] !== 'admin'
) {
    http_response_code(403);
    exit('Acesso negado.');
}

$role = 'admin';

// Token CSRF
if (empty($_SESSION['csrf_units'])) {
    $_SESSION['csrf_units'] = bin2hex(random_bytes(32));
}

$errors = [];
$success = isset($_GET['created']) && $_GET['created'] === '1';

// Mensagem após inativar, reativar ou excluir
$flash = $_SESSION['units_flash'] ?? null;
unset($_SESSION['units_flash']);

function unitsFinish(string $type, string $text): never
{
    $_SESSION['units_flash'] = ['type' => $type, 'text' => $text];
    header('Location: /app/views/units/index.php');
    exit;
}

// Cadastro
$name = '';
$action = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (string) ($_POST['action'] ?? 'create')
    : '';

// Inativar, reativar ou excluir
if (in_array($action, ['toggle', 'delete'], true)) {

    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf_units'], $token)) {
        unitsFinish('error', 'Formulário inválido. Atualize a página e tente novamente.');
    }

    $unitId = filter_var($_POST['unit_id'] ?? null, FILTER_VALIDATE_INT);

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.name,
            u.active,
            (SELECT COUNT(*) FROM tickets t WHERE t.unit_id = u.id) AS tickets_total,
            (
                SELECT COUNT(*)
                FROM tickets t
                WHERE t.unit_id = u.id
                  AND t.status NOT IN ('resolved', 'closed')
            ) AS open_tickets,
            (SELECT COUNT(*) FROM user_units uu WHERE uu.unit_id = u.id) AS links_total
        FROM units u
        WHERE u.id = :id
        LIMIT 1
    ");
    $stmt->execute(['id' => $unitId ?: 0]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$target) {
        unitsFinish('error', 'Unidade não encontrada.');
    }

    try {
        if ($action === 'toggle') {
            $newActive = ($_POST['active'] ?? '') === '1' ? 1 : 0;

            // Não inativa unidade com chamados em andamento
            if ($newActive === 0 && (int) $target['open_tickets'] > 0) {
                unitsFinish(
                    'error',
                    'A unidade ' . $target['name'] . ' tem ' . (int) $target['open_tickets'] .
                    ' chamado(s) em aberto. Finalize-os antes de inativar.'
                );
            }

            $stmt = $pdo->prepare("UPDATE units SET active = :active WHERE id = :id");
            $stmt->execute(['active' => $newActive, 'id' => (int) $target['id']]);

            unitsFinish(
                'success',
                $newActive === 1
                    ? 'Unidade ' . $target['name'] . ' reativada.'
                    : 'Unidade ' . $target['name'] . ' inativada. Ela não aparece mais para novos chamados e usuários.'
            );
        }

        // Exclusão definitiva: somente sem chamados e sem usuários vinculados
        if ((int) $target['tickets_total'] > 0 || (int) $target['links_total'] > 0) {
            unitsFinish(
                'error',
                'A unidade ' . $target['name'] . ' não pode ser excluída porque tem chamados ou usuários vinculados. Use "Inativar".'
            );
        }

        $stmt = $pdo->prepare("
            DELETE FROM units
            WHERE id = :id
              AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.unit_id = units.id)
              AND NOT EXISTS (SELECT 1 FROM user_units uu WHERE uu.unit_id = units.id)
        ");
        $stmt->execute(['id' => (int) $target['id']]);

        if ($stmt->rowCount() !== 1) {
            unitsFinish('error', 'Não foi possível excluir a unidade. Atualize a página e tente novamente.');
        }

        unitsFinish('success', 'Unidade ' . $target['name'] . ' excluída.');

    } catch (Throwable $e) {
        error_log('Erro ao alterar unidade: ' . $e->getMessage());
        unitsFinish('error', 'Não foi possível concluir a ação. Consulte o log.');
    }
}

if ($action === 'create') {

    $name = trim($_POST['name'] ?? '');
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) ||
        !hash_equals($_SESSION['csrf_units'], $token)) {
        $errors[] = 'Formulário inválido. Atualize a página.';
    }

    if ($name === '' || mb_strlen($name) < 2) {
        $errors[] = 'Informe um nome de unidade válido.';
    }

    if (mb_strlen($name) > 150) {
        $errors[] = 'O nome da unidade deve ter no máximo 150 caracteres.';
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare("
                SELECT id
                FROM units
                WHERE LOWER(name) = LOWER(:name)
                LIMIT 1
            ");

            $stmt->execute(['name' => $name]);

            if ($stmt->fetch()) {
                $errors[] = 'Essa unidade já está cadastrada.';
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO units (name, active, created_at)
                    VALUES (:name, 1, NOW())
                ");

                $stmt->execute(['name' => $name]);

                header('Location: /app/views/units/index.php?created=1');
                exit;
            }

        } catch (Throwable $e) {
            error_log('Erro ao cadastrar unidade: ' . $e->getMessage());
            $errors[] = 'Não foi possível cadastrar a unidade. Consulte o log.';
        }
    }
}

// Listagem
$stmt = $pdo->query("
    SELECT
        u.id,
        u.name,
        u.active,
        u.created_at,
        (
            SELECT COUNT(*)
            FROM user_units uu
            INNER JOIN users us ON us.id = uu.user_id
            WHERE uu.unit_id = u.id
              AND us.active = 1
        ) AS users_count,
        (
            SELECT COUNT(*)
            FROM user_units uu
            INNER JOIN users us ON us.id = uu.user_id
            WHERE uu.unit_id = u.id
              AND us.active = 1
              AND us.role = 'supervisor'
        ) AS supervisors_count,
        (
            SELECT COUNT(*)
            FROM tickets t
            WHERE t.unit_id = u.id
              AND t.status NOT IN ('resolved', 'closed')
        ) AS open_tickets,
        (SELECT COUNT(*) FROM tickets t WHERE t.unit_id = u.id) AS tickets_total,
        (SELECT COUNT(*) FROM user_units uu WHERE uu.unit_id = u.id) AS links_total
    FROM units u
    ORDER BY u.active DESC, u.name ASC
");

$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function unitRoleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Usuário';
}

$activeUnitsCount = count(array_filter($units, fn ($u) => (int) $u['active'] === 1));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unidades | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .un-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 300px;
            gap: 16px;
            align-items: start;
        }

        .un-unit {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .un-unit-icon {
            width: 32px;
            height: 32px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            border-radius: 9px;
            background: #f1f0ec;
            color: var(--text-2);
        }

        .un-unit-icon svg {
            width: 16px;
            height: 16px;
        }

        .un-num {
            font-variant-numeric: tabular-nums;
            color: var(--text);
            font-weight: 500;
        }

        .un-warn {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: #a3551b;
            font-size: 12px;
            font-weight: 500;
        }

        .un-warn svg {
            width: 14px;
            height: 14px;
        }

        .un-form .jr2-btn {
            width: 100%;
            justify-content: center;
            margin-top: 16px;
        }

        .un-actions-col {
            width: 56px;
            text-align: right;
        }

        .un-actions-col .jr2-menu-list {
            text-align: left;
        }

        .jr2-table tr.is-inactive td,
        .jr2-table tr.is-inactive .jr2-person-name {
            color: var(--muted);
        }

        .un-dialog-icon {
            width: 44px;
            height: 44px;
            margin-bottom: 14px;
            display: grid;
            place-items: center;
            border-radius: 12px;
        }

        .un-dialog-icon svg {
            width: 22px;
            height: 22px;
        }

        .un-dialog-icon.is-danger {
            background: #fdeeee;
            color: #b03030;
        }

        .un-dialog-icon.is-activate {
            background: #e6f5ee;
            color: #1c7a52;
        }

        @media (max-width: 980px) {
            .un-layout { grid-template-columns: 1fr; }
            .un-layout .un-side { order: -1; }
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= h($_SESSION['user']['name'] ?? 'Usuário') ?>
            <small><?= h(unitRoleLabel($role)) ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1>Unidades</h1>
                <p><?= $activeUnitsCount ?> <?= $activeUnitsCount === 1 ? 'unidade ativa' : 'unidades ativas' ?> na JR.</p>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="jr2-alert jr2-alert-success" role="status">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                Unidade cadastrada com sucesso.
            </div>
        <?php endif; ?>

        <?php if ($flash): ?>
            <div class="jr2-alert <?= $flash['type'] === 'success' ? 'jr2-alert-success' : 'jr2-alert-error' ?>" role="status">
                <?php if ($flash['type'] === 'success'): ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                <?php else: ?>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?php endif; ?>
                <?= h($flash['text']) ?>
            </div>
        <?php endif; ?>

        <div class="un-layout">
            <section class="jr2-card" style="overflow:visible;">
                <div class="jr2-card-head">
                    <h2>Unidades cadastradas</h2>
                    <span class="jr2-muted"><?= count($units) ?> no total</span>
                </div>

                <?php if (!$units): ?>
                    <div class="jr2-empty">
                        <div class="jr2-empty-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/></svg>
                        </div>
                        <strong>Nenhuma unidade cadastrada</strong>
                        <span class="jr2-muted">Use o formulário ao lado para cadastrar a primeira.</span>
                    </div>
                <?php else: ?>
                    <div class="jr2-table-wrap" style="overflow:visible;">
                        <table class="jr2-table" style="min-width: 640px;">
                            <thead>
                                <tr>
                                    <th>Unidade</th>
                                    <th>Usuários</th>
                                    <th>Em aberto</th>
                                    <th>Status</th>
                                    <th>Cadastro</th>
                                    <th class="un-actions-col">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($units as $unit): ?>
                                    <?php
                                        $isActive = (int) $unit['active'] === 1;
                                        $canDelete = (int) $unit['tickets_total'] === 0 && (int) $unit['links_total'] === 0;
                                    ?>
                                    <tr class="<?= $isActive ? '' : 'is-inactive' ?>">
                                        <td>
                                            <div class="un-unit">
                                                <span class="un-unit-icon" aria-hidden="true">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/></svg>
                                                </span>
                                                <div>
                                                    <span class="jr2-person-name"><?= h($unit['name']) ?></span>
                                                    <?php if ($isActive && (int) $unit['supervisors_count'] === 0): ?>
                                                        <span class="un-warn">
                                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                                                            Sem supervisor vinculado
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td><span class="un-num"><?= (int) $unit['users_count'] ?></span></td>
                                        <td><span class="un-num"><?= (int) $unit['open_tickets'] ?></span></td>
                                        <td>
                                            <span class="jr2-status <?= $isActive ? 'jr2-status-active' : 'jr2-status-inactive' ?>">
                                                <?= $isActive ? 'Ativa' : 'Inativa' ?>
                                            </span>
                                        </td>
                                        <td class="jr2-muted">
                                            <?= $unit['created_at'] ? date('d/m/Y', strtotime((string) $unit['created_at'])) : '—' ?>
                                        </td>
                                        <td class="un-actions-col">
                                            <details class="jr2-menu">
                                                <summary class="jr2-icon-btn" title="Ações da unidade" aria-label="Ações da unidade">
                                                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>
                                                </summary>
                                                <div class="jr2-menu-list">
                                                    <form method="POST" class="js-unit-form" data-kind="<?= $isActive ? 'inactivate' : 'activate' ?>" data-name="<?= h($unit['name']) ?>">
                                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_units']) ?>">
                                                        <input type="hidden" name="action" value="toggle">
                                                        <input type="hidden" name="unit_id" value="<?= (int) $unit['id'] ?>">
                                                        <input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>">
                                                        <button type="submit">
                                                            <?php if ($isActive): ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>
                                                                Inativar unidade
                                                            <?php else: ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>
                                                                Reativar unidade
                                                            <?php endif; ?>
                                                        </button>
                                                    </form>

                                                    <?php if ($canDelete): ?>
                                                        <form method="POST" class="js-unit-form" data-kind="delete" data-name="<?= h($unit['name']) ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_units']) ?>">
                                                            <input type="hidden" name="action" value="delete">
                                                            <input type="hidden" name="unit_id" value="<?= (int) $unit['id'] ?>">
                                                            <button type="submit" class="is-danger">
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
                                                                Excluir unidade
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="jr2-menu-note">Não pode ser excluída porque tem chamados ou usuários vinculados. Use "Inativar".</span>
                                                    <?php endif; ?>
                                                </div>
                                            </details>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <aside class="jr2-card jr2-card-pad un-side">
                <h2 class="jr2-section-title">Nova unidade</h2>
                <p class="jr2-section-desc">Ela ficará disponível para usuários e chamados.</p>

                <?php if ($errors): ?>
                    <div class="jr2-alert jr2-alert-error" role="alert">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                        <div>
                            <?php foreach ($errors as $error): ?>
                                <div><?= h($error) ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <form method="POST" class="un-form" id="jrUnitForm" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_units']) ?>">
                    <input type="hidden" name="action" value="create">

                    <div class="jr2-field">
                        <label for="name">Nome da unidade *</label>
                        <input type="text" id="name" name="name" class="jr2-input" maxlength="150" required
                               value="<?= h($name) ?>" placeholder="Ex.: Matriz">
                    </div>

                    <button type="submit" class="jr2-btn jr2-btn-primary" id="jrUnitSubmit">Cadastrar unidade</button>
                </form>
            </aside>
        </div>
    </section>
</main>

<!-- Pop-up de confirmação: inativar / reativar / excluir -->
<dialog class="jr2-dialog jr2-dialog-sm" id="unitDialog" aria-labelledby="unitDialogTitle">
    <div class="jr2-dialog-body">
        <div class="un-dialog-icon" id="unitDialogIcon" aria-hidden="true"></div>
        <h2 id="unitDialogTitle"></h2>
        <p class="jr2-dialog-text" id="unitDialogText"></p>
        <div class="jr2-dialog-actions">
            <button type="button" class="jr2-btn jr2-btn-ghost" id="unitDialogCancel">Cancelar</button>
            <button type="button" class="jr2-btn" id="unitDialogConfirm"></button>
        </div>
    </div>
</dialog>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Fecha menus ⋮ ao clicar fora
    document.addEventListener('click', function (event) {
        document.querySelectorAll('.jr2-menu[open]').forEach(function (menu) {
            if (!menu.contains(event.target)) menu.removeAttribute('open');
        });
    });

    var dialog = document.getElementById('unitDialog');
    if (dialog && typeof dialog.showModal === 'function') {
        var dTitle = document.getElementById('unitDialogTitle');
        var dText = document.getElementById('unitDialogText');
        var dIcon = document.getElementById('unitDialogIcon');
        var dConfirm = document.getElementById('unitDialogConfirm');
        var dCancel = document.getElementById('unitDialogCancel');
        var pending = null;

        var icons = {
            inactivate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>',
            activate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>',
            'delete': '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>'
        };

        var texts = {
            inactivate: ['Inativar unidade?', ' deixa de aparecer para novos chamados e cadastros de usuários. Os chamados antigos continuam guardados e você pode reativá-la depois.', 'Inativar', 'jr2-btn-danger', 'is-danger'],
            activate: ['Reativar unidade?', ' volta a aparecer para novos chamados e cadastros de usuários.', 'Reativar', 'jr2-btn-primary', 'is-activate'],
            'delete': ['Excluir unidade?', ' será apagada de forma definitiva. Essa ação não pode ser desfeita.', 'Excluir', 'jr2-btn-danger', 'is-danger']
        };

        document.querySelectorAll('form.js-unit-form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.confirmed === '1') return;
                event.preventDefault();
                pending = form;

                var t = texts[form.dataset.kind];
                var menu = form.closest('.jr2-menu');
                if (menu) menu.removeAttribute('open');

                dTitle.textContent = t[0];
                dText.textContent = 'A unidade ' + (form.dataset.name || '') + t[1];
                dIcon.innerHTML = icons[form.dataset.kind];
                dIcon.className = 'un-dialog-icon ' + t[4];
                dConfirm.textContent = t[2];
                dConfirm.className = 'jr2-btn ' + t[3];
                dConfirm.disabled = false;
                dialog.showModal();
            });
        });

        dConfirm.addEventListener('click', function () {
            if (!pending) return;
            dConfirm.disabled = true;
            dConfirm.textContent = 'Salvando...';
            pending.dataset.confirmed = '1';
            pending.submit();
        });

        function closeDialog() { pending = null; dialog.close(); }
        dCancel.addEventListener('click', closeDialog);
        dialog.addEventListener('click', function (event) { if (event.target === dialog) closeDialog(); });
    }

    var form = document.getElementById('jrUnitForm');
    var submit = document.getElementById('jrUnitSubmit');
    if (form && submit) {
        form.addEventListener('submit', function () {
            submit.disabled = true;
            submit.textContent = 'Salvando...';
        });
    }
});
</script>
</body>
</html>
