<?php
declare(strict_types=1);

/*
 * Help Desk JR - Categorias (somente administrador)
 *
 * - Cadastrar, editar, inativar, reativar e excluir categorias.
 * - A prioridade padrão da categoria é a que o chamado recebe ao ser aberto.
 * - Categoria inativa some do "Novo chamado", mas os chamados antigos continuam com ela.
 * - Só pode excluir categoria que nunca foi usada em chamado.
 * - Não deixa inativar a última categoria ativa (senão ninguém abre chamado).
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

// Autenticação
if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

// Banco de dados
require_once '/home1/spgvt567/private_helpdesk/database.php';

// Permissão: somente administrador ativo (perfil lido do banco)
$permStmt = $pdo->prepare('SELECT role, active FROM users WHERE id = :id LIMIT 1');
$permStmt->execute(['id' => (int) $_SESSION['user']['id']]);
$permUser = $permStmt->fetch(PDO::FETCH_ASSOC);

if (!$permUser || (int) $permUser['active'] !== 1 || $permUser['role'] !== 'admin') {
    http_response_code(403);
    exit('Acesso negado.');
}

// Token CSRF
if (empty($_SESSION['csrf_categories'])) {
    $_SESSION['csrf_categories'] = bin2hex(random_bytes(32));
}

$priorityLabels = [
    'low' => 'Baixa',
    'normal' => 'Normal',
    'high' => 'Alta',
    'urgent' => 'Urgente'
];

$flash = $_SESSION['categories_flash'] ?? null;
unset($_SESSION['categories_flash']);

function categoriesFinish(string $type, string $text): never
{
    $_SESSION['categories_flash'] = ['type' => $type, 'text' => $text];
    header('Location: /app/views/categories/index.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$errors = [];
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';

// Valores do formulário (cadastro ou edição)
$formId = 0;
$formName = '';
$formDescription = '';
$formPriority = 'normal';

// Modo edição pela URL: ?edit=ID
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;

if ($action !== '') {
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf_categories'], $token)) {
        categoriesFinish('error', 'Formulário inválido. Atualize a página e tente novamente.');
    }
}

// Inativar, reativar ou excluir
if (in_array($action, ['toggle', 'delete'], true)) {
    $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

    $stmt = $pdo->prepare('
        SELECT
            c.id,
            c.name,
            c.active,
            (SELECT COUNT(*) FROM tickets t WHERE t.category_id = c.id) AS tickets_total
        FROM categories c
        WHERE c.id = :id
        LIMIT 1
    ');
    $stmt->execute(['id' => $categoryId]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$target) {
        categoriesFinish('error', 'Categoria não encontrada.');
    }

    try {
        if ($action === 'toggle') {
            $newActive = ($_POST['active'] ?? '') === '1' ? 1 : 0;

            if ($newActive === 0) {
                $activeCount = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE active = 1')->fetchColumn();

                if ($activeCount <= 1 && (int) $target['active'] === 1) {
                    categoriesFinish('error', 'Essa é a única categoria ativa. Cadastre ou reative outra antes, senão ninguém consegue abrir chamado.');
                }
            }

            $stmt = $pdo->prepare('UPDATE categories SET active = :active WHERE id = :id');
            $stmt->execute(['active' => $newActive, 'id' => (int) $target['id']]);

            categoriesFinish(
                'success',
                $newActive === 1
                    ? 'Categoria ' . $target['name'] . ' reativada.'
                    : 'Categoria ' . $target['name'] . ' inativada. Ela não aparece mais em novos chamados.'
            );
        }

        // Exclusão: somente categoria nunca usada
        if ((int) $target['tickets_total'] > 0) {
            categoriesFinish('error', 'A categoria ' . $target['name'] . ' já foi usada em chamados e não pode ser excluída. Use "Inativar".');
        }

        if ((int) $target['active'] === 1) {
            $activeCount = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE active = 1')->fetchColumn();

            if ($activeCount <= 1) {
                categoriesFinish('error', 'Essa é a única categoria ativa. Cadastre outra antes de excluir.');
            }
        }

        $stmt = $pdo->prepare('
            DELETE FROM categories
            WHERE id = :id
              AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.category_id = categories.id)
        ');
        $stmt->execute(['id' => (int) $target['id']]);

        if ($stmt->rowCount() !== 1) {
            categoriesFinish('error', 'Não foi possível excluir a categoria. Atualize a página e tente novamente.');
        }

        categoriesFinish('success', 'Categoria ' . $target['name'] . ' excluída.');
    } catch (Throwable $e) {
        error_log('Erro ao alterar categoria: ' . $e->getMessage());
        categoriesFinish('error', 'Não foi possível concluir a ação. Consulte o log.');
    }
}

// Cadastrar ou salvar edição
if (in_array($action, ['create', 'update'], true)) {
    $formId = $action === 'update' ? (filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT) ?: 0) : 0;
    $formName = trim((string) ($_POST['name'] ?? ''));
    $formDescription = trim((string) ($_POST['description'] ?? ''));
    $formPriority = (string) ($_POST['default_priority'] ?? '');
    $editId = $formId;

    if ($action === 'update' && $formId < 1) {
        categoriesFinish('error', 'Categoria não encontrada.');
    }

    if (mb_strlen($formName) < 2) {
        $errors[] = 'Informe o nome da categoria (mínimo 2 caracteres).';
    }

    if (mb_strlen($formName) > 120) {
        $errors[] = 'O nome deve ter no máximo 120 caracteres.';
    }

    if (mb_strlen($formDescription) > 500) {
        $errors[] = 'A descrição deve ter no máximo 500 caracteres.';
    }

    if (!isset($priorityLabels[$formPriority])) {
        $errors[] = 'Escolha a prioridade padrão.';
        $formPriority = 'normal';
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare('
                SELECT id FROM categories
                WHERE LOWER(name) = LOWER(:name) AND id <> :id
                LIMIT 1
            ');
            $stmt->execute(['name' => $formName, 'id' => $formId]);

            if ($stmt->fetch()) {
                $errors[] = 'Já existe uma categoria com esse nome.';
            } elseif ($action === 'create') {
                $stmt = $pdo->prepare('
                    INSERT INTO categories (name, description, default_priority, active, created_at)
                    VALUES (:name, :description, :priority, 1, NOW())
                ');
                $stmt->execute([
                    'name' => $formName,
                    'description' => $formDescription !== '' ? $formDescription : null,
                    'priority' => $formPriority
                ]);

                categoriesFinish('success', 'Categoria ' . $formName . ' cadastrada.');
            } else {
                $exists = $pdo->prepare('SELECT id FROM categories WHERE id = :id LIMIT 1');
                $exists->execute(['id' => $formId]);

                if (!$exists->fetch()) {
                    categoriesFinish('error', 'Categoria não encontrada.');
                }

                $stmt = $pdo->prepare('
                    UPDATE categories
                    SET name = :name, description = :description, default_priority = :priority
                    WHERE id = :id
                ');
                $stmt->execute([
                    'name' => $formName,
                    'description' => $formDescription !== '' ? $formDescription : null,
                    'priority' => $formPriority,
                    'id' => $formId
                ]);

                categoriesFinish('success', 'Categoria ' . $formName . ' atualizada. A nova prioridade vale para os próximos chamados.');
            }
        } catch (Throwable $e) {
            error_log('Erro ao salvar categoria: ' . $e->getMessage());
            $errors[] = 'Não foi possível salvar a categoria. Consulte o log.';
        }
    }
}

// Listagem
$categories = $pdo->query("
    SELECT
        c.id,
        c.name,
        c.description,
        c.default_priority,
        c.active,
        c.created_at,
        (SELECT COUNT(*) FROM tickets t WHERE t.category_id = c.id) AS tickets_total,
        (
            SELECT COUNT(*) FROM tickets t
            WHERE t.category_id = c.id
              AND t.status NOT IN ('resolved', 'closed')
        ) AS open_tickets
    FROM categories c
    ORDER BY c.active DESC, c.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Preenche o formulário de edição ao abrir ?edit=ID (sem erro de envio)
$editing = null;

if ($editId > 0) {
    foreach ($categories as $category) {
        if ((int) $category['id'] === $editId) {
            $editing = $category;
            break;
        }
    }

    if ($editing && $action === '') {
        $formId = (int) $editing['id'];
        $formName = (string) $editing['name'];
        $formDescription = (string) ($editing['description'] ?? '');
        $formPriority = (string) $editing['default_priority'];
    }
}

$isEditing = $editing !== null;
$activeCount = count(array_filter($categories, fn ($c) => (int) $c['active'] === 1));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categorias | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .ct-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 320px;
            gap: 16px;
            align-items: start;
        }

        .ct-name {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .ct-icon {
            width: 32px;
            height: 32px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            border-radius: 9px;
            background: #f1f0ec;
            color: var(--text-2);
        }

        .ct-icon svg { width: 16px; height: 16px; }

        .ct-desc {
            display: block;
            max-width: 340px;
            margin-top: 2px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.4;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .ct-num {
            font-variant-numeric: tabular-nums;
            color: var(--text);
            font-weight: 500;
        }

        .ct-num small {
            color: var(--muted);
            font-weight: 400;
        }

        .ct-actions-col { width: 56px; text-align: right; }
        .ct-actions-col .jr2-menu-list { text-align: left; }

        .ct-menu-link {
            display: flex;
            align-items: center;
            gap: 9px;
            width: 100%;
            padding: 8px 10px;
            border-radius: 7px;
            color: var(--text);
            font-size: 13px;
            text-decoration: none;
        }

        .ct-menu-link:hover { background: #f1f0ec; }
        .ct-menu-link svg { width: 15px; height: 15px; }

        .jr2-table tr.is-inactive td,
        .jr2-table tr.is-inactive .jr2-person-name { color: var(--muted); }

        .jr2-table tr.is-editing td { background: #faf6ee; }

        .ct-form .jr2-field + .jr2-field { margin-top: 14px; }

        .ct-form-actions {
            display: flex;
            gap: 8px;
            margin-top: 18px;
        }

        .ct-form-actions .jr2-btn { flex: 1; justify-content: center; }

        .ct-prio {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
        }

        .ct-prio label {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 9px 10px;
            border: 1px solid var(--line, #e5e3dc);
            border-radius: 9px;
            cursor: pointer;
            font-size: 13px;
            transition: border-color .15s ease, background .15s ease;
        }

        .ct-prio input { position: absolute; opacity: 0; pointer-events: none; }
        .ct-prio label:hover { background: #faf9f6; }
        .ct-prio input:checked + label { border-color: var(--text); background: #f6f5f1; }
        .ct-prio input:focus-visible + label { outline: 2px solid var(--text); outline-offset: 2px; }

        .ct-side [hidden] { display: none !important; }

        .ct-side { transition: box-shadow .25s ease; }

        /* No computador o formulário acompanha a rolagem e fica sempre à vista */
        @media (min-width: 981px) {
            .ct-side { position: sticky; top: 88px; }
        }
        .ct-side.is-flash { box-shadow: 0 0 0 3px #f3e3c3; }

        .ct-edit-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 6px;
            padding: 3px 9px;
            border-radius: 99px;
            background: #fdf3e1;
            color: #9a6212;
            font-size: 12px;
            font-weight: 600;
        }

        .ct-counter {
            display: block;
            margin-top: 4px;
            text-align: right;
            color: var(--muted);
            font-size: 11px;
        }

        .ct-dialog-icon {
            width: 44px;
            height: 44px;
            margin-bottom: 14px;
            display: grid;
            place-items: center;
            border-radius: 12px;
        }

        .ct-dialog-icon svg { width: 22px; height: 22px; }
        .ct-dialog-icon.is-danger { background: #fdeeee; color: #b03030; }
        .ct-dialog-icon.is-activate { background: #e6f5ee; color: #1c7a52; }

        @media (max-width: 980px) {
            .ct-layout { grid-template-columns: 1fr; }
            .ct-layout .ct-side { order: -1; }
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
            <small>Administrador</small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1>Categorias</h1>
                <p><?= $activeCount ?> <?= $activeCount === 1 ? 'categoria ativa' : 'categorias ativas' ?>. A prioridade da categoria é a que o chamado recebe ao ser aberto.</p>
            </div>
        </div>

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

        <div class="ct-layout">
            <section class="jr2-card" style="overflow:visible;">
                <div class="jr2-card-head">
                    <h2>Categorias cadastradas</h2>
                    <span class="jr2-muted"><?= count($categories) ?> no total</span>
                </div>

                <?php if (!$categories): ?>
                    <div class="jr2-empty">
                        <div class="jr2-empty-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12l-8 8-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/></svg>
                        </div>
                        <strong>Nenhuma categoria cadastrada</strong>
                        <span class="jr2-muted">Use o formulário ao lado para cadastrar a primeira.</span>
                    </div>
                <?php else: ?>
                    <div class="jr2-table-wrap" style="overflow:visible;">
                        <table class="jr2-table" style="min-width: 640px;">
                            <thead>
                                <tr>
                                    <th>Categoria</th>
                                    <th>Prioridade padrão</th>
                                    <th>Chamados</th>
                                    <th>Status</th>
                                    <th class="ct-actions-col">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($categories as $category): ?>
                                    <?php
                                        $isActive = (int) $category['active'] === 1;
                                        $canDelete = (int) $category['tickets_total'] === 0;
                                        $prio = (string) $category['default_priority'];
                                        $rowClass = trim(($isActive ? '' : 'is-inactive') . ($isEditing && (int) $editing['id'] === (int) $category['id'] ? ' is-editing' : ''));
                                    ?>
                                    <tr class="<?= $rowClass ?>">
                                        <td>
                                            <div class="ct-name">
                                                <span class="ct-icon" aria-hidden="true">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12l-8 8-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/></svg>
                                                </span>
                                                <div>
                                                    <span class="jr2-person-name"><?= h($category['name']) ?></span>
                                                    <?php if (!empty($category['description'])): ?>
                                                        <span class="ct-desc" title="<?= h($category['description']) ?>"><?= h($category['description']) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="jr2-priority jr2-priority-<?= h($prio) ?>">
                                                <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                                                <?= h($priorityLabels[$prio] ?? $prio) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="ct-num"><?= (int) $category['tickets_total'] ?></span>
                                            <?php if ((int) $category['open_tickets'] > 0): ?>
                                                <span class="ct-num"><small>· <?= (int) $category['open_tickets'] ?> em aberto</small></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="jr2-status <?= $isActive ? 'jr2-status-active' : 'jr2-status-inactive' ?>">
                                                <?= $isActive ? 'Ativa' : 'Inativa' ?>
                                            </span>
                                        </td>
                                        <td class="ct-actions-col">
                                            <details class="jr2-menu">
                                                <summary class="jr2-icon-btn" title="Ações da categoria" aria-label="Ações da categoria">
                                                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>
                                                </summary>
                                                <div class="jr2-menu-list">
                                                    <a class="ct-menu-link js-cat-edit" href="/app/views/categories/index.php?edit=<?= (int) $category['id'] ?>"
                                                       data-id="<?= (int) $category['id'] ?>"
                                                       data-name="<?= h($category['name']) ?>"
                                                       data-description="<?= h($category['description'] ?? '') ?>"
                                                       data-priority="<?= h($prio) ?>">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
                                                        Editar categoria
                                                    </a>

                                                    <form method="POST" class="js-cat-form" data-kind="<?= $isActive ? 'inactivate' : 'activate' ?>" data-name="<?= h($category['name']) ?>">
                                                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_categories']) ?>">
                                                        <input type="hidden" name="action" value="toggle">
                                                        <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                                                        <input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>">
                                                        <button type="submit">
                                                            <?php if ($isActive): ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>
                                                                Inativar categoria
                                                            <?php else: ?>
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>
                                                                Reativar categoria
                                                            <?php endif; ?>
                                                        </button>
                                                    </form>

                                                    <?php if ($canDelete): ?>
                                                        <form method="POST" class="js-cat-form" data-kind="delete" data-name="<?= h($category['name']) ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_categories']) ?>">
                                                            <input type="hidden" name="action" value="delete">
                                                            <input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>">
                                                            <button type="submit" class="is-danger">
                                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
                                                                Excluir categoria
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="jr2-menu-note">Já foi usada em chamados, então não pode ser excluída. Use "Inativar".</span>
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

            <aside class="jr2-card jr2-card-pad ct-side" id="ctForm">
                <span class="ct-edit-badge" id="ctEditBadge" <?= $isEditing ? '' : 'hidden' ?>>Editando</span>
                <h2 class="jr2-section-title" id="ctFormTitle"><?= $isEditing ? h($editing['name']) : 'Nova categoria' ?></h2>
                <p class="jr2-section-desc" id="ctFormDesc"><?= $isEditing ? 'A mudança vale para os próximos chamados. Os chamados já abertos não mudam.' : 'Ela aparece na hora para quem for abrir um chamado.' ?></p>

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

                <form method="POST" class="ct-form" id="ctCategoryForm" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_categories']) ?>">
                    <input type="hidden" name="action" id="ctAction" value="<?= $isEditing ? 'update' : 'create' ?>">
                    <input type="hidden" name="category_id" id="ctCategoryId" value="<?= $isEditing ? (int) $editing['id'] : '' ?>">

                    <div class="jr2-field">
                        <label for="name">Nome da categoria *</label>
                        <input type="text" id="name" name="name" class="jr2-input" maxlength="120" required
                               value="<?= h($formName) ?>" placeholder="Ex.: Impressora">
                    </div>

                    <div class="jr2-field">
                        <label for="description">Descrição <span class="jr2-muted">(opcional)</span></label>
                        <textarea id="description" name="description" class="jr2-textarea" rows="3" maxlength="500"
                                  placeholder="Ex.: Impressora sem imprimir, papel enroscado, toner"><?= h($formDescription) ?></textarea>
                        <span class="ct-counter" id="ctDescCount"><?= mb_strlen($formDescription) ?>/500</span>
                    </div>

                    <div class="jr2-field">
                        <span class="jr2-field-label" id="ctPrioLabel">Prioridade padrão *</span>
                        <div class="ct-prio" role="radiogroup" aria-labelledby="ctPrioLabel">
                            <?php foreach ($priorityLabels as $value => $label): ?>
                                <input type="radio" name="default_priority" id="prio_<?= h($value) ?>" value="<?= h($value) ?>" <?= $formPriority === $value ? 'checked' : '' ?>>
                                <label for="prio_<?= h($value) ?>">
                                    <span class="jr2-priority jr2-priority-<?= h($value) ?>">
                                        <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                                        <?= h($label) ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="ct-form-actions">
                        <a href="/app/views/categories/index.php" class="jr2-btn jr2-btn-ghost" id="ctCancel" <?= $isEditing ? '' : 'hidden' ?>>Cancelar</a>
                        <button type="submit" class="jr2-btn jr2-btn-primary" id="ctSubmit">
                            <?= $isEditing ? 'Salvar alterações' : 'Cadastrar categoria' ?>
                        </button>
                    </div>
                </form>
            </aside>
        </div>
    </section>
</main>

<!-- Pop-up de confirmação: inativar / reativar / excluir -->
<dialog class="jr2-dialog jr2-dialog-sm" id="catDialog" aria-labelledby="catDialogTitle">
    <div class="jr2-dialog-body">
        <div class="ct-dialog-icon" id="catDialogIcon" aria-hidden="true"></div>
        <h2 id="catDialogTitle"></h2>
        <p class="jr2-dialog-text" id="catDialogText"></p>
        <div class="jr2-dialog-actions">
            <button type="button" class="jr2-btn jr2-btn-ghost" id="catDialogCancel">Cancelar</button>
            <button type="button" class="jr2-btn" id="catDialogConfirm"></button>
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

    // Contador da descrição
    var desc = document.getElementById('description');
    var descCount = document.getElementById('ctDescCount');
    if (desc && descCount) {
        desc.addEventListener('input', function () { descCount.textContent = desc.value.length + '/500'; });
    }

    var dialog = document.getElementById('catDialog');
    if (dialog && typeof dialog.showModal === 'function') {
        var dTitle = document.getElementById('catDialogTitle');
        var dText = document.getElementById('catDialogText');
        var dIcon = document.getElementById('catDialogIcon');
        var dConfirm = document.getElementById('catDialogConfirm');
        var dCancel = document.getElementById('catDialogCancel');
        var pending = null;

        var icons = {
            inactivate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M6 18L18 6"/></svg>',
            activate: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12a8 8 0 1 0 3-6.2"/><path d="M4 4v4h4"/></svg>',
            'delete': '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>'
        };

        var texts = {
            inactivate: ['Inativar categoria?', ' deixa de aparecer no "Novo chamado". Os chamados antigos continuam com ela e você pode reativá-la depois.', 'Inativar', 'jr2-btn-danger', 'is-danger'],
            activate: ['Reativar categoria?', ' volta a aparecer no "Novo chamado".', 'Reativar', 'jr2-btn-primary', 'is-activate'],
            'delete': ['Excluir categoria?', ' será apagada de forma definitiva. Essa ação não pode ser desfeita.', 'Excluir', 'jr2-btn-danger', 'is-danger']
        };

        document.querySelectorAll('form.js-cat-form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.confirmed === '1') return;
                event.preventDefault();
                pending = form;

                var t = texts[form.dataset.kind];
                var menu = form.closest('.jr2-menu');
                if (menu) menu.removeAttribute('open');

                dTitle.textContent = t[0];
                dText.textContent = 'A categoria ' + (form.dataset.name || '') + t[1];
                dIcon.innerHTML = icons[form.dataset.kind];
                dIcon.className = 'ct-dialog-icon ' + t[4];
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

    /*
     * Editar sem recarregar a página: preenche o formulário ao lado na hora,
     * sem a tela subir e descer.
     */
    var side = document.getElementById('ctForm');
    var fTitle = document.getElementById('ctFormTitle');
    var fDesc = document.getElementById('ctFormDesc');
    var fBadge = document.getElementById('ctEditBadge');
    var fAction = document.getElementById('ctAction');
    var fId = document.getElementById('ctCategoryId');
    var fName = document.getElementById('name');
    var fCancel = document.getElementById('ctCancel');
    var fSubmit = document.getElementById('ctSubmit');
    var baseUrl = '/app/views/categories/index.php';

    function setPriority(value) {
        var radio = document.getElementById('prio_' + value);
        if (radio) radio.checked = true;
    }

    function markRow(id) {
        document.querySelectorAll('.jr2-table tbody tr.is-editing').forEach(function (tr) { tr.classList.remove('is-editing'); });
        if (!id) return;
        var link = document.querySelector('.js-cat-edit[data-id="' + id + '"]');
        var row = link && link.closest('tr');
        if (row) row.classList.add('is-editing');
    }

    function clearErrors() {
        var err = side.querySelector('.jr2-alert-error');
        if (err) err.parentNode.removeChild(err);
    }

    function startEdit(link) {
        clearErrors();
        fAction.value = 'update';
        fId.value = link.dataset.id;
        fName.value = link.dataset.name || '';
        desc.value = link.dataset.description || '';
        descCount.textContent = desc.value.length + '/500';
        setPriority(link.dataset.priority || 'normal');
        fTitle.textContent = link.dataset.name || '';
        fDesc.textContent = 'A mudança vale para os próximos chamados. Os chamados já abertos não mudam.';
        fBadge.hidden = false;
        fCancel.hidden = false;
        fSubmit.textContent = 'Salvar alterações';
        markRow(link.dataset.id);

        try { history.replaceState(null, '', baseUrl + '?edit=' + link.dataset.id); } catch (e) {}

        // Só rola se o formulário estiver fora da tela (ex.: celular)
        var rect = side.getBoundingClientRect();
        if (rect.top < 0 || rect.top > window.innerHeight - 120) {
            side.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        side.classList.add('is-flash');
        setTimeout(function () { side.classList.remove('is-flash'); }, 600);
        fName.focus({ preventScroll: true });
    }

    function stopEdit() {
        clearErrors();
        fAction.value = 'create';
        fId.value = '';
        fName.value = '';
        desc.value = '';
        descCount.textContent = '0/500';
        setPriority('normal');
        fTitle.textContent = 'Nova categoria';
        fDesc.textContent = 'Ela aparece na hora para quem for abrir um chamado.';
        fBadge.hidden = true;
        fCancel.hidden = true;
        fSubmit.textContent = 'Cadastrar categoria';
        markRow(null);
        try { history.replaceState(null, '', baseUrl); } catch (e) {}
    }

    document.querySelectorAll('.js-cat-edit').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            var menu = link.closest('.jr2-menu');
            if (menu) menu.removeAttribute('open');
            startEdit(link);
        });
    });

    if (fCancel) {
        fCancel.addEventListener('click', function (event) {
            event.preventDefault();
            stopEdit();
        });
    }

    var form = document.getElementById('ctCategoryForm');
    var submit = document.getElementById('ctSubmit');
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
