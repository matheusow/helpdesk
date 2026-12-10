<?php
declare(strict_types=1);

/*
 * Help Desk JR - Meu perfil
 *
 * Qualquer usuário logado vê os próprios dados e troca a própria senha.
 * Nome, login, e-mail, perfil e unidades continuam sendo alterados só
 * por quem gerencia usuários (admin e técnico).
 *
 * Troca de senha:
 * - exige a senha atual;
 * - nova senha com no mínimo 10 caracteres, diferente da atual;
 * - depois de trocar, gera um novo identificador de sessão.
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

function pfEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$currentUserId = (int) $_SESSION['user']['id'];

function pfLoadUser(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('
        SELECT id, name, username, email, password_hash, role, active, last_login, created_at
        FROM users
        WHERE id = :id
        LIMIT 1
    ');
    $stmt->execute(['id' => $id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$me = pfLoadUser($pdo, $currentUserId);

if (!$me || (int) $me['active'] !== 1) {
    header('Location: /app/views/auth/logout.php');
    exit;
}

if (empty($_SESSION['csrf_profile'])) {
    $_SESSION['csrf_profile'] = bin2hex(random_bytes(32));
}

$errors = [];

// Mensagem depois de salvar
$success = !empty($_SESSION['profile_flash']);
unset($_SESSION['profile_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['csrf_profile'], $submittedToken)) {
        $errors[] = 'Sessão do formulário inválida. Atualize a página e tente novamente.';
    }

    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!$errors) {
        if ($currentPassword === '' || !password_verify($currentPassword, (string) $me['password_hash'])) {
            $errors[] = 'A senha atual não confere.';
        }

        if (strlen($newPassword) < 10) {
            $errors[] = 'A nova senha deve ter no mínimo 10 caracteres.';
        } elseif (strlen($newPassword) > 255) {
            $errors[] = 'A nova senha é longa demais.';
        }

        if ($newPassword !== $confirmPassword) {
            $errors[] = 'A confirmação não é igual à nova senha.';
        }

        if (!$errors && password_verify($newPassword, (string) $me['password_hash'])) {
            $errors[] = 'A nova senha precisa ser diferente da atual.';
        }
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare('
                UPDATE users
                SET password_hash = :password_hash,
                    updated_at = NOW()
                WHERE id = :id
                  AND active = 1
            ');
            $stmt->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $currentUserId
            ]);

            session_regenerate_id(true);
            $_SESSION['csrf_profile'] = bin2hex(random_bytes(32));
            $_SESSION['profile_flash'] = true;

            header('Location: /app/views/profile/index.php');
            exit;
        } catch (Throwable $e) {
            error_log('Erro ao trocar a senha: ' . $e->getMessage());
            $errors[] = 'Não foi possível trocar a senha agora. Tente novamente.';
        }
    }
}

// Unidades vinculadas
$unitsStmt = $pdo->prepare('
    SELECT u.name, u.active
    FROM user_units uu
    INNER JOIN units u ON u.id = uu.unit_id
    WHERE uu.user_id = :id
    ORDER BY u.name ASC
');
$unitsStmt->execute(['id' => $currentUserId]);
$myUnits = $unitsStmt->fetchAll(PDO::FETCH_ASSOC);

$roleName = [
    'admin' => 'Administrador',
    'supervisor' => 'Supervisor',
    'technician' => 'Técnico',
    'collaborator' => 'Colaborador'
][(string) $me['role']] ?? 'Usuário';

$nameParts = preg_split('/\s+/', trim((string) $me['name'])) ?: [];
$initials = mb_strtoupper(
    mb_substr($nameParts[0] ?? '', 0, 1) .
    (count($nameParts) > 1 ? mb_substr((string) end($nameParts), 0, 1) : '')
);

function pfDate(?string $value): string
{
    return $value ? date('d/m/Y \à\s H:i', strtotime($value)) : '—';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Meu perfil | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .pf-identity {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .pf-identity .jr2-avatar {
            width: 56px;
            height: 56px;
            font-size: 18px;
        }

        .pf-identity h2 {
            margin: 0 0 4px;
            font-size: 18px;
            font-weight: 650;
        }

        .pf-role {
            display: inline-flex;
            align-items: center;
            height: 24px;
            padding: 0 10px;
            border-radius: 99px;
            background: #f1f0ec;
            color: var(--text-2);
            font-size: 12px;
            font-weight: 600;
        }

        .pf-details {
            margin: 18px 0 0;
        }

        .pf-details div {
            display: flex;
            justify-content: space-between;
            gap: 14px;
            padding: 11px 0;
            border-top: 1px solid var(--border-soft);
            font-size: 13px;
        }

        .pf-details dt {
            color: var(--muted);
        }

        .pf-details dd {
            margin: 0;
            color: var(--text);
            font-weight: 500;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .pf-units {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 6px;
        }

        .pf-units span {
            padding: 2px 9px;
            border: 1px solid var(--border);
            border-radius: 99px;
            font-size: 12px;
        }

        .pf-note {
            margin-top: 14px;
            color: var(--muted);
            font-size: 12px;
        }

        .pf-pass {
            position: relative;
        }

        .pf-pass .jr2-input {
            padding-right: 44px;
        }

        .pf-eye {
            position: absolute;
            top: 50%;
            right: 6px;
            width: 32px;
            height: 32px;
            display: grid;
            place-items: center;
            padding: 0;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: var(--muted);
            cursor: pointer;
            transform: translateY(-50%);
        }

        .pf-eye:hover {
            background: #f1f0ec;
            color: var(--text);
        }

        .pf-eye svg {
            width: 17px;
            height: 17px;
        }

        .pf-meter {
            height: 4px;
            margin-top: 8px;
            border-radius: 99px;
            background: #efeee9;
            overflow: hidden;
        }

        .pf-meter span {
            display: block;
            height: 100%;
            width: 0;
            border-radius: 99px;
            background: #b54040;
            transition: width .25s ease, background .25s ease;
        }

        .pf-form .jr2-form-grid {
            align-items: start;
        }

        .pf-form .jr2-field + .jr2-field {
            margin-top: 14px;
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= pfEscape($me['name']) ?>
            <small><?= pfEscape($roleName) ?></small>
        </div>
    </header>

    <section class="jr2-content jr2-content-narrow">
        <div class="jr2-heading">
            <div>
                <h1>Meu perfil</h1>
                <p>Seus dados de acesso ao Help Desk JR.</p>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="jr2-alert jr2-alert-success" role="status">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
                Senha alterada. Use a nova senha no próximo login.
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <div>
                    <?php foreach ($errors as $error): ?>
                        <div><?= pfEscape($error) ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <section class="jr2-card jr2-card-pad" style="margin-bottom:16px;">
            <div class="pf-identity">
                <span class="jr2-avatar" aria-hidden="true"><?= pfEscape($initials ?: '?') ?></span>
                <div>
                    <h2><?= pfEscape($me['name']) ?></h2>
                    <span class="pf-role"><?= pfEscape($roleName) ?></span>
                </div>
            </div>

            <dl class="pf-details">
                <div>
                    <dt>Login</dt>
                    <dd><?= pfEscape($me['username']) ?></dd>
                </div>
                <div>
                    <dt>E-mail</dt>
                    <dd><?= $me['email'] ? pfEscape($me['email']) : '<span class="jr2-muted">Não informado</span>' ?></dd>
                </div>
                <div>
                    <dt>Unidades</dt>
                    <dd>
                        <?php if ($myUnits): ?>
                            <span class="pf-units">
                                <?php foreach ($myUnits as $unit): ?>
                                    <span><?= pfEscape($unit['name']) ?><?= (int) $unit['active'] === 1 ? '' : ' (inativa)' ?></span>
                                <?php endforeach; ?>
                            </span>
                        <?php else: ?>
                            <span class="jr2-muted">Nenhuma</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Último acesso</dt>
                    <dd><?= pfEscape(pfDate($me['last_login'])) ?></dd>
                </div>
                <div>
                    <dt>Cadastro</dt>
                    <dd><?= pfEscape(pfDate($me['created_at'])) ?></dd>
                </div>
            </dl>

            <p class="pf-note">Para mudar nome, login, e-mail ou unidades, fale com a equipe de TI.</p>
        </section>

        <section class="jr2-card jr2-card-pad">
            <h2 class="jr2-section-title">Trocar senha</h2>
            <p class="jr2-section-desc">Use no mínimo 10 caracteres. Misturar letras, números e símbolos deixa a senha mais forte.</p>

            <form method="POST" class="pf-form" id="pfForm" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= pfEscape($_SESSION['csrf_profile']) ?>">
                <input type="text" name="username" value="<?= pfEscape($me['username']) ?>" autocomplete="username" hidden>

                <div class="jr2-field">
                    <label for="current_password">Senha atual *</label>
                    <div class="pf-pass">
                        <input type="password" id="current_password" name="current_password" class="jr2-input" required autocomplete="current-password">
                        <button type="button" class="pf-eye" data-target="current_password" aria-label="Mostrar senha"></button>
                    </div>
                </div>

                <div class="jr2-form-grid" style="margin-top:14px;">
                    <div class="jr2-field">
                        <label for="new_password">Nova senha *</label>
                        <div class="pf-pass">
                            <input type="password" id="new_password" name="new_password" class="jr2-input" minlength="10" required autocomplete="new-password">
                            <button type="button" class="pf-eye" data-target="new_password" aria-label="Mostrar senha"></button>
                        </div>
                        <div class="pf-meter" aria-hidden="true"><span id="pfMeter"></span></div>
                        <span class="jr2-help" id="pfStrength" aria-live="polite"></span>
                    </div>

                    <div class="jr2-field">
                        <label for="confirm_password">Confirmar nova senha *</label>
                        <div class="pf-pass">
                            <input type="password" id="confirm_password" name="confirm_password" class="jr2-input" minlength="10" required autocomplete="new-password">
                            <button type="button" class="pf-eye" data-target="confirm_password" aria-label="Mostrar senha"></button>
                        </div>
                        <span class="jr2-help" id="pfMatch" aria-live="polite"></span>
                    </div>
                </div>

                <div class="jr2-form-actions">
                    <button type="submit" class="jr2-btn jr2-btn-primary" id="pfSubmit">Trocar senha</button>
                </div>
            </form>
        </section>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var EYE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
    var EYE_OFF = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.1M6.6 6.6A17 17 0 0 0 2 12s3.5 7 10 7a10 10 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

    // Mostrar / esconder senha
    document.querySelectorAll('.pf-eye').forEach(function (btn) {
        var input = document.getElementById(btn.getAttribute('data-target'));
        btn.innerHTML = EYE;
        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.innerHTML = show ? EYE_OFF : EYE;
            btn.setAttribute('aria-label', show ? 'Esconder senha' : 'Mostrar senha');
        });
    });

    // Força da senha (só uma dica; a regra é conferida no servidor)
    var pass = document.getElementById('new_password');
    var confirmPass = document.getElementById('confirm_password');
    var meter = document.getElementById('pfMeter');
    var strength = document.getElementById('pfStrength');
    var match = document.getElementById('pfMatch');

    function updateStrength() {
        var v = pass.value;
        var score = 0;
        if (v.length >= 10) score++;
        if (v.length >= 14) score++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) score++;
        if (/\d/.test(v)) score++;
        if (/[^A-Za-z0-9]/.test(v)) score++;

        var levels = [
            ['0%', '#b54040', ''],
            ['25%', '#b54040', 'Fraca'],
            ['50%', '#c27a1e', 'Razoável'],
            ['75%', '#2f7fb3', 'Boa'],
            ['100%', '#1c7a52', 'Forte']
        ];
        var level = v === '' ? levels[0] : (v.length < 10 ? ['15%', '#b54040', 'Muito curta (mínimo 10)'] : levels[Math.min(4, Math.max(1, score - 1))]);
        meter.style.width = level[0];
        meter.style.background = level[1];
        strength.textContent = level[2];
    }

    function updateMatch() {
        if (confirmPass.value === '') { match.textContent = ''; return; }
        var ok = pass.value === confirmPass.value;
        match.textContent = ok ? 'As senhas coincidem.' : 'As senhas não coincidem.';
        match.style.color = ok ? '#1c7a52' : '#b54040';
    }

    pass.addEventListener('input', function () { updateStrength(); updateMatch(); });
    confirmPass.addEventListener('input', updateMatch);

    var form = document.getElementById('pfForm');
    var submit = document.getElementById('pfSubmit');
    form.addEventListener('submit', function (event) {
        if (pass.value !== confirmPass.value) {
            event.preventDefault();
            confirmPass.focus();
            updateMatch();
            return;
        }
        submit.disabled = true;
        submit.textContent = 'Salvando...';
    });
});
</script>
</body>
</html>
