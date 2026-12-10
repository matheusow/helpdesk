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

$loggedId = (int) $_SESSION['user']['id'];
$loggedRole = $_SESSION['user']['role'] ?? '';

if (!in_array($loggedRole, ['admin', 'technician'], true)) {
    http_response_code(403);
    exit('Acesso negado.');
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

function h($value): string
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
    ][$role] ?? 'Não definido';
}

$userId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$userId || $userId < 1) {
    http_response_code(400);
    exit('Identificador de usuário inválido.');
}

// Busca o usuário
$stmt = $pdo->prepare("
    SELECT id, name, username, email, role, active
    FROM users
    WHERE id = :id
    LIMIT 1
");
$stmt->execute(['id' => $userId]);
$targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    http_response_code(404);
    exit('Usuário não encontrado.');
}

// Técnico não pode editar administradores
if (
    $loggedRole !== 'admin' &&
    $targetUser['role'] === 'admin'
) {
    http_response_code(403);
    exit('Você não tem permissão para editar este usuário.');
}

// Carrega unidades ativas
$stmt = $pdo->query("
    SELECT id, name
    FROM units
    WHERE active = 1
    ORDER BY name ASC
");
$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Unidades atualmente vinculadas
$stmt = $pdo->prepare("
    SELECT unit_id
    FROM user_units
    WHERE user_id = :id
");
$stmt->execute(['id' => $userId]);

$selectedUnits = array_map(
    'intval',
    array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'unit_id')
);

$errors = [];

$name = $targetUser['name'];
$username = $targetUser['username'];
$email = $targetUser['email'];
$role = $targetUser['role'];

if (empty($_SESSION['csrf_edit_user'])) {
    $_SESSION['csrf_edit_user'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $role = $_POST['role'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $submittedUnits = $_POST['units'] ?? [];

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_edit_user'], $token)
    ) {
        $errors[] = 'Formulário inválido. Atualize a página.';
    }

    if ($name === '' || mb_strlen($name) < 3 || mb_strlen($name) > 150) {
        $errors[] = 'Informe um nome válido entre 3 e 150 caracteres.';
    }

    if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
        $errors[] = 'Login inválido. Utilize letras, números, ponto, hífen ou sublinhado.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        $errors[] = 'Informe um e-mail válido.';
    }

    $allowedRoles = ['admin', 'supervisor', 'technician', 'collaborator'];

    if (!in_array($role, $allowedRoles, true)) {
        $errors[] = 'Perfil inválido.';
    }

    if (
        $loggedRole !== 'admin' &&
        $role === 'admin'
    ) {
        $errors[] = 'Somente o administrador pode atribuir o perfil Administrador.';
    }

    // Impede o administrador de alterar o próprio perfil
    if (
        $loggedId === (int) $userId &&
        $role !== $targetUser['role']
    ) {
        $errors[] = 'Você não pode alterar seu próprio perfil de acesso.';
    }

    if ($password !== '' && strlen($password) < 10) {
        $errors[] = 'A nova senha deve ter pelo menos 10 caracteres.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'As senhas não coincidem.';
    }

    if (!is_array($submittedUnits)) {
        $submittedUnits = [];
        $errors[] = 'Seleção de unidades inválida.';
    }

    $submittedUnits = array_map('intval', $submittedUnits);
    $activeUnitIds = array_map('intval', array_column($units, 'id'));

    foreach ($submittedUnits as $unitId) {
        if (!in_array($unitId, $activeUnitIds, true)) {
            $errors[] = 'Uma das unidades selecionadas é inválida ou está inativa.';
            break;
        }
    }

    $selectedUnits = array_values(array_unique($submittedUnits));

    if (!$selectedUnits) {
        $errors[] = 'Selecione pelo menos uma unidade ativa.';
    }

    // Verifica duplicidade de login ou e-mail
    if (!$errors) {
        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE (username = :username OR email = :email)
              AND id <> :id
            LIMIT 1
        ");

        $stmt->execute([
            'username' => $username,
            'email' => $email,
            'id' => $userId
        ]);

        if ($stmt->fetch()) {
            $errors[] = 'Outro usuário já utiliza esse login ou e-mail.';
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            if ($password !== '') {
                $sql = "
                    UPDATE users
                    SET name = :name,
                        username = :username,
                        email = :email,
                        role = :role,
                        password_hash = :password_hash,
                        updated_at = NOW()
                    WHERE id = :id
                ";

                $params = [
                    'name' => $name,
                    'username' => $username,
                    'email' => $email,
                    'role' => $role,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id' => $userId
                ];
            } else {
                $sql = "
                    UPDATE users
                    SET name = :name,
                        username = :username,
                        email = :email,
                        role = :role,
                        updated_at = NOW()
                    WHERE id = :id
                ";

                $params = [
                    'name' => $name,
                    'username' => $username,
                    'email' => $email,
                    'role' => $role,
                    'id' => $userId
                ];
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            // Atualiza os vínculos de unidade
            $stmt = $pdo->prepare("
                DELETE FROM user_units
                WHERE user_id = :id
            ");
            $stmt->execute(['id' => $userId]);

            $stmt = $pdo->prepare("
                INSERT INTO user_units (user_id, unit_id)
                VALUES (:user_id, :unit_id)
            ");

            foreach ($selectedUnits as $unitId) {
                $stmt->execute([
                    'user_id' => $userId,
                    'unit_id' => $unitId
                ]);
            }

            $pdo->commit();

            header('Location: /app/views/users/index.php?updated=1');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Erro ao editar usuário: ' . $e->getMessage());
            $errors[] = 'Não foi possível salvar as alterações. Consulte o log.';
        }
    }
}


$isTargetActive = (int) $targetUser['active'] === 1;
$isSelf = $loggedId === (int) $userId;

$initialsParts = preg_split('/\s+/', trim((string) $targetUser['name'])) ?: [];
$targetInitials = mb_strtoupper(
    mb_substr($initialsParts[0] ?? '', 0, 1) .
    (count($initialsParts) > 1 ? mb_substr((string) end($initialsParts), 0, 1) : '')
);

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar usuário | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .ue-identity {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 22px;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--border-soft);
        }

        .ue-identity .jr2-avatar {
            width: 44px;
            height: 44px;
            font-size: 15px;
        }

        .ue-identity-name {
            display: block;
            color: var(--text);
            font-size: 16px;
            font-weight: 650;
        }

        .ue-identity-sub {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-top: 4px;
            color: var(--muted);
            font-size: 13px;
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
            <small><?= h(roleLabel($loggedRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content jr2-content-narrow">
        <a href="/app/views/users/index.php" class="jr2-back">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            Voltar para usuários
        </a>

        <div class="jr2-heading">
            <div>
                <h1>Editar usuário</h1>
                <p>Atualize os dados e as permissões do usuário.</p>
            </div>
        </div>

        <?php if (!$isTargetActive): ?>
            <div class="jr2-alert jr2-alert-warning" role="status">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M4.9 4.9l14.2 14.2"/></svg>
                <div>
                    <strong>Este usuário está inativo.</strong>
                    Ele não consegue entrar no sistema. Para reativá-lo, use o menu ⋮ na lista de usuários.
                </div>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <div>
                    <strong>Verifique os seguintes pontos:</strong>
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= h($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" id="jrUserForm" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_edit_user']) ?>">

            <section class="jr2-card jr2-card-pad">
                <div class="ue-identity">
                    <span class="jr2-avatar" aria-hidden="true"><?= h($targetInitials) ?></span>
                    <div>
                        <span class="ue-identity-name"><?= h($targetUser['name']) ?></span>
                        <span class="ue-identity-sub">
                            <?= h($targetUser['username']) ?>
                            <span class="jr2-status <?= $isTargetActive ? 'jr2-status-active' : 'jr2-status-inactive' ?>">
                                <?= $isTargetActive ? 'Ativo' : 'Inativo' ?>
                            </span>
                        </span>
                    </div>
                </div>

                <h2 class="jr2-section-title">Dados de acesso</h2>
                <p class="jr2-section-desc">Deixe a senha em branco se não quiser alterá-la.</p>

                <div class="jr2-form-grid">
                    <div class="jr2-field">
                        <label for="name">Nome completo *</label>
                        <input type="text" id="name" name="name" class="jr2-input" maxlength="150" required value="<?= h($name) ?>">
                    </div>

                    <div class="jr2-field">
                        <label for="email">E-mail *</label>
                        <input type="email" id="email" name="email" class="jr2-input" maxlength="150" required value="<?= h($email) ?>">
                    </div>

                    <div class="jr2-field">
                        <label for="username">Login *</label>
                        <input type="text" id="username" name="username" class="jr2-input" maxlength="50" required value="<?= h($username) ?>">
                        <span class="jr2-help">Letras, números, ponto, hífen ou sublinhado.</span>
                    </div>

                    <div class="jr2-field">
                        <label for="role">Perfil de acesso *</label>
                        <select id="role" name="role" class="jr2-select" required>
                            <?php if ($loggedRole === 'admin'): ?>
                                <option value="admin" <?= $role === 'admin' ? 'selected' : '' ?>>Administrador</option>
                            <?php endif; ?>
                            <option value="supervisor" <?= $role === 'supervisor' ? 'selected' : '' ?>>Supervisor</option>
                            <option value="technician" <?= $role === 'technician' ? 'selected' : '' ?>>Técnico</option>
                            <option value="collaborator" <?= $role === 'collaborator' ? 'selected' : '' ?>>Colaborador</option>
                        </select>
                        <?php if ($isSelf): ?>
                            <span class="jr2-help">Você não pode alterar o seu próprio perfil.</span>
                        <?php endif; ?>
                    </div>

                    <div class="jr2-field">
                        <label for="password">Nova senha</label>
                        <input type="password" id="password" name="password" class="jr2-input" minlength="10"
                               autocomplete="new-password" placeholder="Deixe em branco para manter">
                    </div>

                    <div class="jr2-field">
                        <label for="confirm_password">Confirmar nova senha</label>
                        <input type="password" id="confirm_password" name="confirm_password" class="jr2-input" minlength="10"
                               autocomplete="new-password" placeholder="Repita a nova senha">
                        <span class="jr2-help" id="jrPassMatch" aria-live="polite"></span>
                    </div>
                </div>

                <hr class="jr2-divider">

                <h2 class="jr2-section-title">Unidades vinculadas *</h2>
                <p class="jr2-section-desc">Selecione todas as unidades às quais o usuário terá acesso.</p>

                <?php if ($units): ?>
                    <div class="jr2-checks">
                        <?php foreach ($units as $unit): ?>
                            <label class="jr2-check">
                                <input type="checkbox" name="units[]" value="<?= (int) $unit['id'] ?>"
                                    <?= in_array((int) $unit['id'], $selectedUnits, true) ? 'checked' : '' ?>>
                                <?= h($unit['name']) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="jr2-help">Nenhuma unidade ativa cadastrada.</p>
                <?php endif; ?>

                <div class="jr2-form-actions">
                    <a href="/app/views/users/index.php" class="jr2-btn jr2-btn-ghost">Cancelar</a>
                    <button type="submit" class="jr2-btn jr2-btn-primary" id="jrUserSubmit">Salvar alterações</button>
                </div>
            </section>
        </form>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var pass = document.getElementById('password');
    var confirmPass = document.getElementById('confirm_password');
    var match = document.getElementById('jrPassMatch');
    var form = document.getElementById('jrUserForm');
    var submit = document.getElementById('jrUserSubmit');

    function updateMatch() {
        if (!pass || !confirmPass || !match) return;
        if (pass.value === '' && confirmPass.value === '') { match.textContent = ''; return; }
        if (confirmPass.value === '') { match.textContent = ''; return; }
        var ok = pass.value === confirmPass.value;
        match.textContent = ok ? 'As senhas coincidem.' : 'As senhas não coincidem.';
        match.style.color = ok ? '#1c7a52' : '#b54040';
    }

    if (pass) pass.addEventListener('input', updateMatch);
    if (confirmPass) confirmPass.addEventListener('input', updateMatch);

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
