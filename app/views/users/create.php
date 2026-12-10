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

// Verifica autenticação
if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

// Apenas administrador e técnico
$loggedRole = $_SESSION['user']['role'] ?? '';

if (!in_array($loggedRole, ['admin', 'technician'], true)) {
    http_response_code(403);
    exit('Acesso negado.');
}

// Conexão com o banco
require_once '/home1/spgvt567/private_helpdesk/database.php';

// Token CSRF
if (empty($_SESSION['csrf_users'])) {
    $_SESSION['csrf_users'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_users'];

$errors = [];
$success = false;

// Carrega unidades ativas
$stmt = $pdo->query("
    SELECT id, name
    FROM units
    WHERE active = 1
    ORDER BY name ASC
");

$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Valores do formulário
$name = '';
$username = '';
$email = '';
$role = 'collaborator';
$selectedUnits = [];

// Processamento do formulário
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $role = $_POST['role'] ?? 'collaborator';

    $selectedUnits = array_map(
        'intval',
        $_POST['units'] ?? []
    );

    // Validação CSRF
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errors[] = 'Sessão do formulário inválida. Atualize a página e tente novamente.';
    }

    // Validação dos campos
    if ($name === '' || mb_strlen($name) < 3) {
        $errors[] = 'Informe o nome completo do usuário.';
    }

    if (
        $username === '' ||
        !preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)
    ) {
        $errors[] = 'O login deve ter entre 3 e 50 caracteres e aceitar apenas letras, números, ponto, hífen e sublinhado.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Informe um endereço de e-mail válido.';
    }

    if (strlen($password) < 10) {
        $errors[] = 'A senha deve ter pelo menos 10 caracteres.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'As senhas não coincidem.';
    }

    $allowedRoles = [
        'admin',
        'supervisor',
        'technician',
        'collaborator'
    ];

    if (!in_array($role, $allowedRoles, true)) {
        $errors[] = 'Perfil de acesso inválido.';
    }

    // Somente o administrador pode criar outro administrador
    if (
        $loggedRole !== 'admin' &&
        $role === 'admin'
    ) {
        $errors[] = 'Somente o administrador pode cadastrar outro administrador.';
    }

    // Verifica unidades selecionadas
    $activeUnitIds = array_map(
        'intval',
        array_column($units, 'id')
    );

    foreach ($selectedUnits as $unitId) {
        if (!in_array($unitId, $activeUnitIds, true)) {
            $errors[] = 'Uma das unidades selecionadas é inválida.';
            break;
        }
    }

    if (!$selectedUnits) {
        $errors[] = 'Selecione pelo menos uma unidade.';
    }

    // Verifica duplicidade
    if (!$errors) {
        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE username = :username
               OR email = :email
            LIMIT 1
        ");

        $stmt->execute([
            'username' => $username,
            'email' => $email
        ]);

        if ($stmt->fetch()) {
            $errors[] = 'Já existe um usuário com esse login ou e-mail.';
        }
    }

    // Grava usuário e unidades
    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    name,
                    username,
                    email,
                    password_hash,
                    role,
                    active,
                    created_at,
                    updated_at
                ) VALUES (
                    :name,
                    :username,
                    :email,
                    :password_hash,
                    :role,
                    1,
                    NOW(),
                    NOW()
                )
            ");

            $stmt->execute([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'password_hash' => $passwordHash,
                'role' => $role
            ]);

            $newUserId = (int) $pdo->lastInsertId();

            $unitStmt = $pdo->prepare("
                INSERT INTO user_units (
                    user_id,
                    unit_id
                ) VALUES (
                    :user_id,
                    :unit_id
                )
            ");

            foreach (array_unique($selectedUnits) as $unitId) {
                $unitStmt->execute([
                    'user_id' => $newUserId,
                    'unit_id' => $unitId
                ]);
            }

            $pdo->commit();

            // Limpa os campos sensíveis
            $password = '';
            $confirmPassword = '';

            // Redireciona para evitar reenvio do formulário
            header('Location: /app/views/users/index.php?created=1');
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Erro ao cadastrar usuário: ' . $e->getMessage()
            );

            $errors[] = 'Não foi possível cadastrar o usuário. Verifique o log do sistema.';
        }
    }
}

function h($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function profileName(string $role): string
{
    return [
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor',
        'technician' => 'Técnico',
        'collaborator' => 'Colaborador'
    ][$role] ?? 'Não definido';
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Novo usuário | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= h($_SESSION['user']['name'] ?? 'Usuário') ?>
            <small><?= h(profileName($loggedRole)) ?></small>
        </div>
    </header>

    <section class="jr2-content jr2-content-narrow">
        <a href="/app/views/users/index.php" class="jr2-back">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            Voltar para usuários
        </a>

        <div class="jr2-heading">
            <div>
                <h1>Novo usuário</h1>
                <p>Cadastre um novo acesso ao Help Desk JR.</p>
            </div>
        </div>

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

        <?php if (!$units): ?>
            <div class="jr2-alert jr2-alert-warning" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                Nenhuma unidade ativa cadastrada. Cadastre uma unidade antes de criar usuários.
            </div>
        <?php endif; ?>

        <form method="POST" id="jrUserForm" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <section class="jr2-card jr2-card-pad">
                <h2 class="jr2-section-title">Dados de acesso</h2>
                <p class="jr2-section-desc">Campos marcados com * são obrigatórios.</p>

                <div class="jr2-form-grid">
                    <div class="jr2-field">
                        <label for="name">Nome completo *</label>
                        <input type="text" id="name" name="name" class="jr2-input" maxlength="150" required
                               value="<?= h($name) ?>" placeholder="Nome do colaborador">
                    </div>

                    <div class="jr2-field">
                        <label for="email">E-mail *</label>
                        <input type="email" id="email" name="email" class="jr2-input" maxlength="150" required
                               value="<?= h($email) ?>" placeholder="usuario@empresa.com.br">
                    </div>

                    <div class="jr2-field">
                        <label for="username">Login *</label>
                        <input type="text" id="username" name="username" class="jr2-input" maxlength="50" required
                               value="<?= h($username) ?>" placeholder="Ex.: joao.silva">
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
                        <span class="jr2-help" id="jrRoleHelp"></span>
                    </div>

                    <div class="jr2-field">
                        <label for="password">Senha *</label>
                        <input type="password" id="password" name="password" class="jr2-input" minlength="10" required
                               autocomplete="new-password" placeholder="Mínimo de 10 caracteres">
                    </div>

                    <div class="jr2-field">
                        <label for="confirm_password">Confirmar senha *</label>
                        <input type="password" id="confirm_password" name="confirm_password" class="jr2-input" minlength="10" required
                               autocomplete="new-password" placeholder="Digite a senha novamente">
                        <span class="jr2-help" id="jrPassMatch" aria-live="polite"></span>
                    </div>
                </div>

                <hr class="jr2-divider">

                <h2 class="jr2-section-title">Unidades vinculadas *</h2>
                <p class="jr2-section-desc">O usuário pode ser vinculado a mais de uma unidade.</p>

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
                    <p class="jr2-help">Nenhuma unidade ativa disponível.</p>
                <?php endif; ?>

                <div class="jr2-form-actions">
                    <a href="/app/views/users/index.php" class="jr2-btn jr2-btn-ghost">Cancelar</a>
                    <button type="submit" class="jr2-btn jr2-btn-primary" id="jrUserSubmit" <?= !$units ? 'disabled' : '' ?>>
                        Cadastrar usuário
                    </button>
                </div>
            </section>
        </form>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var roleSelect = document.getElementById('role');
    var roleHelp = document.getElementById('jrRoleHelp');
    var pass = document.getElementById('password');
    var confirmPass = document.getElementById('confirm_password');
    var match = document.getElementById('jrPassMatch');
    var form = document.getElementById('jrUserForm');
    var submit = document.getElementById('jrUserSubmit');

    // Apenas texto de ajuda. As permissões são validadas no servidor.
    var roleTexts = {
        admin: 'Acesso total ao sistema.',
        supervisor: 'Vê e aprova os chamados das unidades vinculadas.',
        technician: 'Atende os chamados e gerencia usuários.',
        collaborator: 'Abre chamados, que passam pela aprovação do supervisor.'
    };

    function updateRoleHelp() {
        if (roleSelect && roleHelp) roleHelp.textContent = roleTexts[roleSelect.value] || '';
    }

    function updateMatch() {
        if (!pass || !confirmPass || !match) return;
        if (confirmPass.value === '') { match.textContent = ''; return; }
        var ok = pass.value === confirmPass.value;
        match.textContent = ok ? 'As senhas coincidem.' : 'As senhas não coincidem.';
        match.style.color = ok ? '#1c7a52' : '#b54040';
    }

    if (roleSelect) { roleSelect.addEventListener('change', updateRoleHelp); updateRoleHelp(); }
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
