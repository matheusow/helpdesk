<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CONFIGURAÇÃO DE ERROS
|--------------------------------------------------------------------------
*/

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../../../storage/logs/php_errors.log');

/*
|--------------------------------------------------------------------------
| CONFIGURAÇÃO DA SESSÃO
|--------------------------------------------------------------------------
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

/*
|--------------------------------------------------------------------------
| USUÁRIO JÁ AUTENTICADO
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['user']['id'])) {
    header('Location: /');
    exit;
}

/*
|--------------------------------------------------------------------------
| CONEXÃO E CONTROLADOR
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../../../../private_helpdesk/database.php';
require_once __DIR__ . '/../../controllers/AuthController.php';

/*
|--------------------------------------------------------------------------
| VARIÁVEIS DA TELA
|--------------------------------------------------------------------------
*/

$error = '';
$username = '';

/*
|--------------------------------------------------------------------------
| TOKEN CSRF
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/*
|--------------------------------------------------------------------------
| PROCESSAMENTO DO LOGIN
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tokenReceived = $_POST['csrf_token'] ?? '';

    if (
        !is_string($tokenReceived) ||
        !hash_equals($_SESSION['csrf_token'], $tokenReceived)
    ) {

        $error = 'Sessão inválida. Atualize a página e tente novamente.';

    } else {

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($username === '' || $password === '') {

            $error = 'Informe seu usuário e sua senha.';

        } else {

            try {

                $auth = new AuthController($pdo);

                if ($auth->login($username, $password)) {

                    // Gera um novo token CSRF após autenticação.
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    // Login iniciado por outro sistema (login único / OAuth):
                    // volta para a autorização. Só aceita esse endereço interno.
                    $oauthReturn = $_SESSION['oauth_return'] ?? '';
                    unset($_SESSION['oauth_return']);

                    if (is_string($oauthReturn) && str_starts_with($oauthReturn, '/oauth/authorize')) {
                        header('Location: ' . $oauthReturn);
                        exit;
                    }

                    // Redireciona para a página inicial.
                    header('Location: /');
                    exit;

                } elseif ($auth->lastError === 'inactive') {

                    $error = 'Login inativo. Entre em contato com o administrador do sistema.';

                } else {

                    $error = 'Usuário ou senha inválidos.';

                }

            } catch (Throwable $e) {

                error_log(
                    'Erro no login do Help Desk: ' . $e->getMessage()
                );

                $error = 'Não foi possível realizar o login. Tente novamente.';

            }
        }
    }
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entrar | Help Desk JR</title>
    <link rel="icon" href="/favicon.ico?v=1" sizes="any">
    <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png?v=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* Mesmo visual do restante do Help Desk (cores e fonte do app.css) */
        :root {
            --bg: #f7f7f5;
            --surface: #ffffff;
            --surface-soft: #fafaf8;
            --border: #e7e5e0;
            --border-soft: #f0efeb;
            --border-strong: #d9d6cf;
            --text: #292929;
            --text-2: #5f5e5a;
            --muted: #8f8d87;
            --accent: #6a4bd6;
            --focus: rgba(106, 75, 214, .18);
            --ease: cubic-bezier(.2, .8, .2, 1);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            min-height: 100vh;
            display: grid;
            grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr);
            background: var(--bg);
            color: var(--text);
            font-family: Inter, "Segoe UI", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        /* ---------- Lado esquerdo: apresentação ---------- */

        .lg-side {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 40px 56px;
            border-right: 1px solid var(--border);
            background: var(--surface-soft);
            overflow: hidden;
        }

        .lg-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 15px;
            font-weight: 600;
        }

        .lg-brand-icon {
            width: 34px;
            height: 34px;
            display: grid;
            place-items: center;
            border-radius: 10px;
            background: #292929;
            color: #fff;
            font-size: 12px;
            font-weight: 700;
        }

        .lg-logo {
            display: block;
            width: auto;
            height: 128px;
            animation: lgLogo .6s var(--ease) backwards;
        }

        @keyframes lgLogo { from { opacity: 0; transform: scale(.94) rotate(-6deg); } to { opacity: 1; transform: none; } }

        .lg-hero { max-width: 440px; }

        .lg-hero h1 {
            margin-bottom: 12px;
            font-size: 34px;
            font-weight: 700;
            line-height: 1.15;
            letter-spacing: -.02em;
            text-wrap: balance;
        }

        .lg-hero p {
            color: var(--text-2);
            font-size: 15px;
            line-height: 1.6;
        }

        .lg-points {
            display: grid;
            gap: 10px;
            margin-top: 28px;
            list-style: none;
        }

        .lg-points li {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface);
            color: var(--text-2);
            font-size: 13px;
            animation: lgUp .5s var(--ease) backwards;
        }

        .lg-points li:nth-child(1) { animation-delay: .08s; }
        .lg-points li:nth-child(2) { animation-delay: .16s; }
        .lg-points li:nth-child(3) { animation-delay: .24s; }

        .lg-points strong {
            display: block;
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
        }

        .lg-point-icon {
            width: 34px;
            height: 34px;
            flex: 0 0 auto;
            display: grid;
            place-items: center;
            border-radius: 9px;
        }

        .lg-point-icon svg { width: 17px; height: 17px; }
        .lg-point-icon.is-info { background: #e9f0fd; color: #2f5fb3; }
        .lg-point-icon.is-success { background: #e6f5ee; color: #1c7a52; }
        .lg-point-icon.is-warning { background: #fdf3e1; color: #9a6212; }

        .lg-side-foot {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        /* ---------- Lado direito: formulário ---------- */

        .lg-main {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 24px;
        }

        .lg-card {
            width: 100%;
            max-width: 380px;
            animation: lgUp .45s var(--ease) backwards;
        }

        .lg-card-brand { display: none; }

        .lg-card h2 {
            margin-bottom: 6px;
            font-size: 24px;
            font-weight: 700;
            letter-spacing: -.01em;
        }

        .lg-card > p {
            margin-bottom: 22px;
            color: var(--muted);
            font-size: 14px;
        }

        .lg-field + .lg-field { margin-top: 16px; }

        .lg-field label {
            display: block;
            margin-bottom: 7px;
            color: var(--text-2);
            font-size: 13px;
            font-weight: 500;
        }

        .lg-input-wrap { position: relative; }

        .lg-input-wrap > svg {
            position: absolute;
            left: 13px;
            top: 50%;
            width: 16px;
            height: 16px;
            transform: translateY(-50%);
            color: var(--muted);
            pointer-events: none;
        }

        .lg-input {
            width: 100%;
            height: 44px;
            padding: 0 14px 0 38px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--surface);
            color: var(--text);
            font: inherit;
            font-size: 14px;
            outline: none;
            transition: border-color .15s ease, box-shadow .15s ease;
        }

        .lg-input::placeholder { color: #b3b1ab; }
        .lg-input:hover { border-color: var(--border-strong); }
        .lg-input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--focus); }

        .lg-input.has-toggle { padding-right: 44px; }

        .show-password {
            position: absolute;
            right: 6px;
            top: 50%;
            width: 32px;
            height: 32px;
            display: grid;
            place-items: center;
            transform: translateY(-50%);
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: var(--muted);
            cursor: pointer;
            transition: background .15s ease, color .15s ease;
        }

        .show-password:hover { background: #f1f0ec; color: var(--text); }
        .show-password svg { width: 17px; height: 17px; }

        /* Espaço fixo para a mensagem: a caixa não muda de tamanho */
        .error-slot {
            min-height: 52px;
            margin-bottom: 14px;
        }

        .error-message {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 52px;
            padding: 10px 12px;
            border: 1px solid #f3cfcf;
            border-radius: 10px;
            background: #fdf1f1;
            color: #9b2c2c;
            font-size: 13px;
            line-height: 1.4;
            animation: lgIn .35s var(--ease) backwards, lgShake .42s ease .12s;
            transition: opacity .25s ease, transform .25s ease;
        }

        .error-message svg { width: 18px; height: 18px; flex: 0 0 auto; color: #c93a3a; }
        .error-message.is-hiding { opacity: 0; transform: translateY(-4px); }

        .login-button {
            width: 100%;
            height: 44px;
            margin-top: 22px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 0;
            border-radius: 10px;
            background: #292929;
            color: #fff;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background .15s ease, transform .1s ease, box-shadow .15s ease;
        }

        .login-button:hover { background: #000; box-shadow: 0 6px 18px rgba(0, 0, 0, .14); }
        .login-button:active { transform: translateY(1px); }
        .login-button:focus-visible { outline: 0; box-shadow: 0 0 0 3px var(--focus); }
        .login-button svg { width: 16px; height: 16px; transition: transform .15s ease; }
        .login-button:hover svg { transform: translateX(2px); }
        .login-button.is-loading { opacity: .85; cursor: wait; }

        .login-button .spinner {
            width: 15px;
            height: 15px;
            border: 2px solid rgba(255, 255, 255, .4);
            border-top-color: #fff;
            border-radius: 50%;
            animation: lgSpin .7s linear infinite;
        }

        .lg-help {
            margin-top: 18px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
            text-align: center;
        }

        @keyframes lgUp { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
        @keyframes lgIn { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }
        @keyframes lgShake {
            0%, 100% { margin-left: 0; }
            20% { margin-left: -5px; }
            40% { margin-left: 5px; }
            60% { margin-left: -3px; }
            80% { margin-left: 2px; }
        }
        @keyframes lgSpin { to { transform: rotate(360deg); } }

        @media (prefers-reduced-motion: reduce) {
            .lg-points li, .lg-card, .error-message, .lg-logo { animation: none; }
            .login-button .spinner { animation-duration: 1.6s; }
        }

        /* ---------- Celular e telas menores ---------- */

        @media (max-width: 900px) {
            body { grid-template-columns: 1fr; }
            .lg-side { display: none; }
            .lg-main { align-items: flex-start; padding-top: 12vh; }

            .lg-card-brand {
                display: flex;
                justify-content: center;
                margin-bottom: 26px;
            }

            .lg-card-brand .lg-logo { height: 96px; }
            .lg-main { padding-top: 8vh; }
        }
    </style>
</head>
<body>

    <aside class="lg-side">
        <div class="lg-brand">
            <img src="/assets/img/logo-jr.png?v=1" class="lg-logo" alt="JR Promoções de Vendas" width="500" height="511">
        </div>

        <div class="lg-hero">
            <h1>Central de Atendimento de TI</h1>
            <p>Abra chamados, acompanhe o andamento e converse com a equipe de TI da JR em um só lugar.</p>

            <ul class="lg-points">
                <li>
                    <span class="lg-point-icon is-info">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    </span>
                    <span><strong>Abra um chamado</strong>Conte o problema e anexe fotos ou arquivos.</span>
                </li>
                <li>
                    <span class="lg-point-icon is-warning">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    </span>
                    <span><strong>Converse com a TI</strong>Tire dúvidas pelo próprio chamado.</span>
                </li>
                <li>
                    <span class="lg-point-icon is-success">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7"/></svg>
                    </span>
                    <span><strong>Acompanhe até resolver</strong>Veja cada etapa no histórico.</span>
                </li>
            </ul>
        </div>

        <div class="lg-side-foot">
            JR Promoções de Vendas · Sistema interno de Tecnologia da Informação
        </div>
    </aside>

    <main class="lg-main">
        <div class="lg-card">
            <div class="lg-card-brand">
                <img src="/assets/img/logo-jr.png?v=1" class="lg-logo" alt="JR Promoções de Vendas" width="500" height="511">
            </div>

            <h2>Entrar</h2>
            <p>Use o usuário e a senha que a TI passou para você.</p>

            <div class="error-slot" aria-live="polite">
                <?php if ($error !== ''): ?>
                    <div class="error-message" id="loginError" role="alert">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="12" y1="8" x2="12" y2="12"></line>
                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                        </svg>
                        <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                <div class="lg-field">
                    <label for="username">Usuário</label>
                    <div class="lg-input-wrap">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg>
                        <input
                            type="text"
                            id="username"
                            name="username"
                            class="lg-input"
                            placeholder="Seu usuário"
                            autocomplete="username"
                            autocapitalize="none"
                            spellcheck="false"
                            value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                            required
                            <?= $username === '' ? 'autofocus' : '' ?>
                        >
                    </div>
                </div>

                <div class="lg-field">
                    <label for="password">Senha</label>
                    <div class="lg-input-wrap">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="lg-input has-toggle"
                            placeholder="Sua senha"
                            autocomplete="current-password"
                            required
                            <?= $username !== '' ? 'autofocus' : '' ?>
                        >
                        <button type="button" class="show-password" id="togglePassword" aria-label="Mostrar senha" title="Mostrar senha">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="login-button">
                    Entrar no sistema
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                </button>
            </form>

            <p class="lg-help">Esqueceu a senha? Fale com a equipe de TI.</p>
        </div>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.querySelector('form');
            var button = document.querySelector('.login-button');
            var errorBox = document.getElementById('loginError');
            var password = document.getElementById('password');
            var toggle = document.getElementById('togglePassword');

            var eyeOpen = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
            var eyeOff = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.4 10.4 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.2M6.6 6.6A17 17 0 0 0 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

            // Mostrar / ocultar senha
            if (toggle && password) {
                toggle.addEventListener('click', function () {
                    var show = password.type === 'password';
                    password.type = show ? 'text' : 'password';
                    toggle.innerHTML = show ? eyeOff : eyeOpen;
                    toggle.setAttribute('aria-label', show ? 'Ocultar senha' : 'Mostrar senha');
                    toggle.title = show ? 'Ocultar senha' : 'Mostrar senha';
                    password.focus();
                });
            }

            // A mensagem some suavemente quando o usuário volta a digitar
            if (errorBox) {
                ['username', 'password'].forEach(function (id) {
                    var field = document.getElementById(id);
                    if (!field) return;
                    field.addEventListener('input', function hideError() {
                        errorBox.classList.add('is-hiding');
                        field.removeEventListener('input', hideError);
                    });
                });
            }

            // Mostra "Entrando..." e evita clique duplo
            if (form && button) {
                form.addEventListener('submit', function () {
                    button.disabled = true;
                    button.classList.add('is-loading');
                    button.innerHTML = '<span class="spinner" aria-hidden="true"></span>Entrando...';
                });
            }
        });
    </script>

</body>
</html>
