<?php
declare(strict_types=1);

/*
 * Help Desk JR - Abertura de chamado
 *
 * Regras aplicadas no servidor:
 * - O solicitante é sempre o usuário autenticado.
 * - admin e technician: podem abrir chamado em qualquer unidade ativa.
 * - supervisor e collaborator: somente em unidades ativas vinculadas ao usuário.
 * - Status: collaborator => pending_approval; demais perfis => open.
 * - Prioridade: sempre a default_priority da categoria escolhida.
 * - O chamado e o histórico ("created") são gravados na mesma transação.
 * - Anexos ainda não são tratados nesta etapa.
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

// Verifica autenticação
if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

require_once '/home1/spgvt567/private_helpdesk/database.php';
require_once __DIR__ . '/attachments_lib.php';

function tcEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tcStatusLabel(string $status): string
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

function tcPriorityLabel(string $priority): string
{
    return [
        'low' => 'Baixa',
        'normal' => 'Normal',
        'high' => 'Alta',
        'urgent' => 'Urgente'
    ][$priority] ?? $priority;
}

function tcRoleLabel(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Não definido';
}

$currentUserId = (int) $_SESSION['user']['id'];

/*
 * Confere o usuário direto no banco a cada acesso.
 * Assim um usuário desativado ou com perfil alterado não consegue
 * abrir chamados usando uma sessão antiga.
 */
try {
    $userStmt = $pdo->prepare('
        SELECT id, name, role, active
        FROM users
        WHERE id = :id
        LIMIT 1
    ');
    $userStmt->execute(['id' => $currentUserId]);
    $dbUser = $userStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Erro ao carregar usuário na abertura de chamado: ' . $e->getMessage());
    http_response_code(500);
    exit('Não foi possível carregar seus dados. Tente novamente em instantes.');
}

if (!$dbUser || !(bool) $dbUser['active']) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

$currentUserRole = (string) $dbUser['role'];
$currentUserName = (string) $dbUser['name'];

$allowedRoles = ['admin', 'supervisor', 'technician', 'collaborator'];

if (!in_array($currentUserRole, $allowedRoles, true)) {
    http_response_code(403);
    exit('Acesso negado.');
}

$isCollaborator = $currentUserRole === 'collaborator';

// Unidades: admin e técnico veem todas as ativas; supervisor e colaborador só as vinculadas
$canUseAnyUnit = in_array($currentUserRole, ['admin', 'technician'], true);

// Status definido somente no servidor
$initialStatus = $isCollaborator ? 'pending_approval' : 'open';

// Token CSRF próprio deste formulário
if (empty($_SESSION['csrf_tickets'])) {
    $_SESSION['csrf_tickets'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_tickets'];

$errors = [];
$pageError = '';
$units = [];
$categories = [];

// Carrega unidades permitidas e categorias ativas
try {
    if ($canUseAnyUnit) {
        $unitStmt = $pdo->query('
            SELECT id, name
            FROM units
            WHERE active = 1
            ORDER BY name ASC
        ');
    } else {
        $unitStmt = $pdo->prepare('
            SELECT u.id, u.name
            FROM units u
            INNER JOIN user_units uu ON uu.unit_id = u.id
            WHERE u.active = 1
              AND uu.user_id = :user_id
            ORDER BY u.name ASC
        ');
        $unitStmt->execute(['user_id' => $currentUserId]);
    }

    $units = $unitStmt->fetchAll(PDO::FETCH_ASSOC);

    $categoryStmt = $pdo->query('
        SELECT id, name, description, default_priority
        FROM categories
        WHERE active = 1
        ORDER BY name ASC
    ');

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Erro ao carregar dados do formulário de chamado: ' . $e->getMessage());
    $pageError = 'Não foi possível carregar unidades e categorias. Consulte o log de erros.';
}

// Índices para validação no servidor
$unitsById = [];
foreach ($units as $unit) {
    $unitsById[(int) $unit['id']] = $unit;
}

$categoriesById = [];
foreach ($categories as $category) {
    $categoriesById[(int) $category['id']] = $category;
}

// Valores do formulário
$subject = '';
$description = '';
$selectedUnitId = count($units) === 1 ? (int) $units[0]['id'] : 0;
$selectedCategoryId = 0;

// Mensagem de sucesso (após redirecionamento)
$createdTicket = null;
if (!empty($_SESSION['ticket_created_flash']) && is_array($_SESSION['ticket_created_flash'])) {
    $createdTicket = $_SESSION['ticket_created_flash'];
    unset($_SESSION['ticket_created_flash']);
}

// Processamento do formulário
if ($pageError === '' && attPostTooLarge()) {
    $errors[] = 'Os anexos são maiores do que o servidor permite. Envie arquivos menores.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $pageError === '') {

    $subject = trim((string) ($_POST['subject'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $selectedUnitId = (int) ($_POST['unit_id'] ?? 0);
    $selectedCategoryId = (int) ($_POST['category_id'] ?? 0);

    // Validação CSRF
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Sessão do formulário inválida. Atualize a página e tente novamente.';
    }

    // Unidade: precisa estar na lista permitida para o perfil
    if (!isset($unitsById[$selectedUnitId])) {
        $errors[] = 'Selecione uma unidade válida para o seu perfil.';
    }

    // Categoria: precisa estar ativa
    if (!isset($categoriesById[$selectedCategoryId])) {
        $errors[] = 'Selecione uma categoria válida.';
    }

    // Assunto
    $subjectLength = mb_strlen($subject);
    if ($subjectLength < 5 || $subjectLength > 200) {
        $errors[] = 'O assunto deve ter entre 5 e 200 caracteres.';
    }

    // Descrição
    $descriptionLength = mb_strlen($description);
    if ($descriptionLength < 10) {
        $errors[] = 'Descreva o problema com pelo menos 10 caracteres.';
    } elseif ($descriptionLength > 10000) {
        $errors[] = 'A descrição deve ter no máximo 10.000 caracteres.';
    }

    // Anexos (opcionais): validados antes de gravar qualquer coisa
    $validAttachments = attValidate(attCollect($_FILES['attachments'] ?? null), $errors);

    if (!$errors) {
        // Prioridade vem do banco, nunca do navegador
        $priority = (string) $categoriesById[$selectedCategoryId]['default_priority'];

        if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) {
            $priority = 'normal';
        }

        $movedAttachments = [];

        try {
            $pdo->beginTransaction();

            $ticketStmt = $pdo->prepare('
                INSERT INTO tickets (
                    requester_id,
                    unit_id,
                    category_id,
                    assigned_to_id,
                    subject,
                    description,
                    status,
                    priority,
                    created_at,
                    updated_at
                ) VALUES (
                    :requester_id,
                    :unit_id,
                    :category_id,
                    NULL,
                    :subject,
                    :description,
                    :status,
                    :priority,
                    NOW(),
                    NOW()
                )
            ');

            $ticketStmt->execute([
                'requester_id' => $currentUserId,
                'unit_id' => $selectedUnitId,
                'category_id' => $selectedCategoryId,
                'subject' => $subject,
                'description' => $description,
                'status' => $initialStatus,
                'priority' => $priority
            ]);

            $newTicketId = (int) $pdo->lastInsertId();

            $historyComment = $isCollaborator
                ? 'Chamado aberto por colaborador. Aguardando aprovação do supervisor da unidade.'
                : 'Chamado aberto e liberado para atendimento.';

            $historyStmt = $pdo->prepare('
                INSERT INTO ticket_history (
                    ticket_id,
                    user_id,
                    action,
                    old_value,
                    new_value,
                    comment,
                    created_at
                ) VALUES (
                    :ticket_id,
                    :user_id,
                    :action,
                    NULL,
                    :new_value,
                    :comment,
                    NOW()
                )
            ');

            $historyStmt->execute([
                'ticket_id' => $newTicketId,
                'user_id' => $currentUserId,
                'action' => 'created',
                'new_value' => $initialStatus,
                'comment' => $historyComment
            ]);

            // Anexos: move para a pasta privada e registra no banco
            attStore($pdo, $newTicketId, $currentUserId, $validAttachments, $movedAttachments);

            $pdo->commit();

            // Novo token após gravação bem-sucedida
            $_SESSION['csrf_tickets'] = bin2hex(random_bytes(32));

            $_SESSION['ticket_created_flash'] = [
                'id' => $newTicketId,
                'status' => $initialStatus,
                'priority' => $priority
            ];

            // Redireciona para evitar reenvio do formulário
            header('Location: /app/views/tickets/create.php');
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            attCleanup($movedAttachments);

            error_log('Erro ao abrir chamado: ' . $e->getMessage());

            $errors[] = 'Não foi possível registrar o chamado. Verifique o log do sistema.';
        }
    }
}

$canSubmit = $pageError === '' && $units && $categories;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Novo chamado | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        /* Resumo do chamado (solicitante, status inicial e prioridade) */
        .tc-summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            padding: 16px;
            border: 1px solid var(--border-soft);
            border-radius: 12px;
            background: var(--surface-soft);
        }

        .tc-summary strong {
            display: block;
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
        }

        /* Anexos */
        .tc-drop {
            position: relative;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px;
            border: 1px dashed var(--border-strong, #d6d3cc);
            border-radius: 12px;
            background: var(--surface-soft);
            color: var(--text-2);
            font-size: 13px;
            cursor: pointer;
            transition: border-color .15s ease, background .15s ease;
        }

        .tc-drop:hover,
        .tc-drop.is-over {
            border-color: var(--text);
            background: #f4f3ef;
        }

        .tc-drop input[type="file"] {
            position: absolute;
            inset: 0;
            opacity: 0;
            cursor: pointer;
        }

        .tc-drop-icon {
            width: 36px;
            height: 36px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            border-radius: 10px;
            background: var(--surface, #fff);
            border: 1px solid var(--border-soft);
            color: var(--text-2);
        }

        .tc-drop-icon svg { width: 18px; height: 18px; }
        .tc-drop strong { color: var(--text); font-weight: 600; }

        .tc-files {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin: 8px 0 0;
            padding: 0;
            list-style: none;
        }

        .tc-files li {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 8px 12px;
            border: 1px solid var(--border-soft);
            border-radius: 9px;
            background: var(--surface, #fff);
            font-size: 13px;
            color: var(--text);
        }

        .tc-files li { align-items: center; }
        .tc-file-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .tc-file-right { display: inline-flex; align-items: center; gap: 8px; color: var(--muted); white-space: nowrap; }
        .tc-file-remove {
            width: 24px; height: 24px; display: grid; place-items: center;
            padding: 0; border: 0; border-radius: 6px; background: transparent;
            color: var(--muted); cursor: pointer;
        }
        .tc-file-remove:hover { background: #f1f0ec; color: var(--text); }
        .tc-file-remove svg { width: 14px; height: 14px; }
        .tc-files li.is-error { border-color: #f3d4d4; background: #fdf3f3; color: #8a2c2c; }

        .tc-counter {
            align-self: flex-end;
            color: var(--muted);
            font-size: 12px;
            font-variant-numeric: tabular-nums;
        }

        @media (max-width: 750px) {
            .tc-summary { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= tcEscape($currentUserName) ?>
            <small><?= tcEscape(tcRoleLabel($currentUserRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content jr2-content-narrow">
        <a href="/app/views/tickets/index.php" class="jr2-back">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            Voltar para chamados
        </a>

        <div class="jr2-heading">
            <div>
                <h1>Novo chamado</h1>
                <p>Descreva o problema para a equipe de TI.</p>
            </div>
        </div>

        <?php if ($createdTicket): ?>
            <div class="jr2-alert jr2-alert-success" role="status">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                <div>
                    <strong>Chamado #<?= (int) $createdTicket['id'] ?> registrado.</strong>
                    Status: <?= tcEscape(tcStatusLabel((string) $createdTicket['status'])) ?>,
                    prioridade <?= tcEscape(mb_strtolower(tcPriorityLabel((string) $createdTicket['priority']))) ?>.
                    <?php if (($createdTicket['status'] ?? '') === 'pending_approval'): ?>
                        Ele será analisado pelo supervisor da unidade antes de ir para a TI.
                    <?php endif; ?>
                    <a href="/app/views/tickets/index.php" style="color:inherit;font-weight:600;">Ver chamados</a>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($pageError !== ''): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= tcEscape($pageError) ?>
            </div>
        <?php endif; ?>

        <?php if ($pageError === '' && !$units): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                Seu usuário não está vinculado a nenhuma unidade ativa, por isso não é possível abrir chamados. Procure o administrador do sistema.
            </div>
        <?php endif; ?>

        <?php if ($pageError === '' && !$categories): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                Nenhuma categoria ativa cadastrada. Procure o administrador do sistema.
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <div>
                    <strong>Verifique os seguintes pontos:</strong>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= tcEscape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($isCollaborator && $canSubmit): ?>
            <div class="jr2-alert jr2-alert-warning">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 7v5l3 2"/></svg>
                Seu chamado será enviado para aprovação do supervisor da unidade antes de entrar na fila da TI.
            </div>
        <?php endif; ?>

        <section class="jr2-card jr2-card-pad">
            <h2 class="jr2-section-title">Dados do chamado</h2>
            <p class="jr2-section-desc">Campos marcados com * são obrigatórios.</p>

            <form method="POST" id="jrTicketForm" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= tcEscape($csrfToken) ?>">

                <div class="jr2-form-grid">

                    <div class="jr2-field">
                        <label for="unit_id">Unidade *</label>
                        <select id="unit_id" name="unit_id" class="jr2-select" required <?= !$units ? 'disabled' : '' ?>>
                            <?php if (count($units) !== 1): ?>
                                <option value="">Selecione a unidade</option>
                            <?php endif; ?>
                            <?php foreach ($units as $unit): ?>
                                <option value="<?= (int) $unit['id'] ?>" <?= $selectedUnitId === (int) $unit['id'] ? 'selected' : '' ?>>
                                    <?= tcEscape($unit['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="jr2-help">
                            <?= $canUseAnyUnit
                                ? 'Seu perfil pode abrir chamados para qualquer unidade ativa.'
                                : 'São exibidas somente as unidades vinculadas ao seu usuário.' ?>
                        </span>
                    </div>

                    <div class="jr2-field">
                        <label for="category_id">Categoria *</label>
                        <select id="category_id" name="category_id" class="jr2-select" required <?= !$categories ? 'disabled' : '' ?>>
                            <option value="" data-priority="">Selecione a categoria</option>
                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= (int) $category['id'] ?>"
                                    data-priority="<?= tcEscape($category['default_priority']) ?>"
                                    data-priority-label="<?= tcEscape(tcPriorityLabel((string) $category['default_priority'])) ?>"
                                    <?= $selectedCategoryId === (int) $category['id'] ? 'selected' : '' ?>
                                >
                                    <?= tcEscape($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="jr2-help">A prioridade é definida automaticamente pela categoria.</span>
                    </div>

                    <div class="jr2-field full">
                        <label for="subject">Assunto *</label>
                        <input
                            type="text"
                            id="subject"
                            name="subject"
                            class="jr2-input"
                            minlength="5"
                            maxlength="200"
                            required
                            value="<?= tcEscape($subject) ?>"
                            placeholder="Ex.: Computador da recepção não liga"
                        >
                    </div>

                    <div class="jr2-field full">
                        <label for="description">Descrição *</label>
                        <textarea
                            id="description"
                            name="description"
                            class="jr2-textarea"
                            minlength="10"
                            maxlength="10000"
                            required
                            placeholder="Explique o que aconteceu, desde quando e se aparece alguma mensagem de erro."
                        ><?= tcEscape($description) ?></textarea>
                        <span class="tc-counter" id="jrDescCounter">0 / 10.000</span>
                    </div>

                    <div class="jr2-field full">
                        <span class="jr2-field-label">Anexos <span class="jr2-muted" style="font-weight:400;">(opcional)</span></span>
                        <label class="tc-drop" id="jrDrop">
                            <span class="tc-drop-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg>
                            </span>
                            <span>
                                <strong>Clique para adicionar</strong> ou arraste os arquivos aqui<br>
                                <span class="jr2-muted" style="font-size:12px;">Prints, fotos ou PDF · até 5 arquivos de 5 MB</span>
                            </span>
                            <input type="file" id="attachments" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,image/jpeg,image/png,image/gif,image/webp,application/pdf">
                        </label>
                        <ul class="tc-files" id="jrFileList" hidden></ul>
                    </div>

                    <div class="jr2-field full">
                        <div class="tc-summary">
                            <div>
                                <span class="jr2-label">Solicitante</span>
                                <strong><?= tcEscape($currentUserName) ?></strong>
                            </div>
                            <div>
                                <span class="jr2-label">Status inicial</span>
                                <span class="jr2-status <?= $initialStatus === 'pending_approval' ? 'jr2-status-approval' : 'jr2-status-open' ?>">
                                    <?= tcEscape(tcStatusLabel($initialStatus)) ?>
                                </span>
                            </div>
                            <div>
                                <span class="jr2-label">Prioridade</span>
                                <span class="jr2-priority" id="jrPriorityPreview">
                                    <span class="jr2-bars" aria-hidden="true"><i></i><i></i><i></i></span>
                                    <span id="jrPriorityText">Selecione a categoria</span>
                                </span>
                            </div>
                        </div>
                    </div>

                </div>

                <div class="jr2-form-actions">
                    <a href="/app/views/tickets/index.php" class="jr2-btn jr2-btn-ghost">Cancelar</a>
                    <button type="submit" class="jr2-btn jr2-btn-primary" id="jrTicketSubmit" <?= !$canSubmit ? 'disabled' : '' ?>>
                        Abrir chamado
                    </button>
                </div>
            </form>
        </section>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var categorySelect = document.getElementById('category_id');
    var preview = document.getElementById('jrPriorityPreview');
    var previewText = document.getElementById('jrPriorityText');
    var description = document.getElementById('description');
    var counter = document.getElementById('jrDescCounter');
    var form = document.getElementById('jrTicketForm');
    var submitButton = document.getElementById('jrTicketSubmit');

    // Apenas exibe a prioridade. O valor gravado é sempre definido no servidor.
    function updatePriorityPreview() {
        if (!categorySelect || !preview) return;

        var option = categorySelect.options[categorySelect.selectedIndex];
        var priority = option ? option.getAttribute('data-priority') : '';
        var label = option ? option.getAttribute('data-priority-label') : '';

        preview.className = 'jr2-priority' + (priority ? ' jr2-priority-' + priority : '');
        previewText.textContent = priority ? label : 'Selecione a categoria';
    }

    function updateCounter() {
        if (!description || !counter) return;
        counter.textContent = description.value.length.toLocaleString('pt-BR') + ' / 10.000';
    }

    if (categorySelect) {
        categorySelect.addEventListener('change', updatePriorityPreview);
        updatePriorityPreview();
    }

    if (description) {
        description.addEventListener('input', updateCounter);
        updateCounter();
    }

    // Lista os anexos escolhidos e avisa sobre tipo/tamanho antes de enviar
    var fileInput = document.getElementById('attachments');
    var fileList = document.getElementById('jrFileList');
    var drop = document.getElementById('jrDrop');
    var allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
    var hasFileError = false;

    function humanSize(bytes) {
        return bytes >= 1048576
            ? (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB'
            : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    // Arquivos escolhidos vão se somando (escolher de novo não apaga os anteriores)
    var picked = [];
    var canMerge = typeof DataTransfer !== 'undefined';

    function syncInput() {
        if (!canMerge) return;
        var dt = new DataTransfer();
        picked.forEach(function (file) { dt.items.add(file); });
        fileInput.files = dt.files;
    }

    function renderFiles() {
        if (!fileInput || !fileList) return;
        fileList.innerHTML = '';
        hasFileError = false;
        var files = canMerge ? picked : Array.prototype.slice.call(fileInput.files || []);
        fileList.hidden = files.length === 0;

        if (files.length > 5) {
            hasFileError = true;
            var warn = document.createElement('li');
            warn.className = 'is-error';
            warn.textContent = 'Escolha no máximo 5 arquivos. Remova ' + (files.length - 5) + '.';
            fileList.appendChild(warn);
        }

        files.forEach(function (file, index) {
            var li = document.createElement('li');
            var name = document.createElement('span');
            var right = document.createElement('span');
            var info = document.createElement('span');
            name.className = 'tc-file-name';
            name.textContent = file.name;
            info.textContent = humanSize(file.size);
            right.className = 'tc-file-right';

            if (allowed.indexOf(file.type) === -1) {
                li.className = 'is-error';
                info.textContent = 'tipo não permitido';
                hasFileError = true;
            } else if (file.size > 5 * 1024 * 1024) {
                li.className = 'is-error';
                info.textContent = 'maior que 5 MB';
                hasFileError = true;
            }

            right.appendChild(info);

            if (canMerge) {
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'tc-file-remove';
                remove.setAttribute('aria-label', 'Remover ' + file.name);
                remove.title = 'Remover';
                remove.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
                remove.addEventListener('click', function () {
                    picked.splice(index, 1);
                    syncInput();
                    renderFiles();
                });
                right.appendChild(remove);
            }

            li.appendChild(name);
            li.appendChild(right);
            fileList.appendChild(li);
        });
    }

    function addFiles() {
        if (canMerge) {
            Array.prototype.forEach.call(fileInput.files || [], function (file) {
                var duplicate = picked.some(function (p) {
                    return p.name === file.name && p.size === file.size && p.lastModified === file.lastModified;
                });
                if (!duplicate) picked.push(file);
            });
            syncInput();
        }
        renderFiles();
    }

    if (fileInput) {
        fileInput.addEventListener('change', addFiles);
        ['dragenter', 'dragover'].forEach(function (evt) {
            drop.addEventListener(evt, function () { drop.classList.add('is-over'); });
        });
        ['dragleave', 'drop'].forEach(function (evt) {
            drop.addEventListener(evt, function () { drop.classList.remove('is-over'); });
        });
    }

    if (form) {
        form.addEventListener('submit', function (event) {
            if (hasFileError) {
                event.preventDefault();
                event.stopImmediatePropagation();
                fileList.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }, true);
    }

    // Evita clique duplo gerando dois chamados
    if (form && submitButton) {
        form.addEventListener('submit', function () {
            submitButton.disabled = true;
            submitButton.textContent = 'Enviando...';
        });
    }
});
</script>
</body>
</html>
