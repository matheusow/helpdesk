<?php

declare(strict_types=1);

// Inicia a sessão, caso ainda não esteja ativa.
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

// Impede que o navegador reutilize páginas autenticadas em cache.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Limpa os dados da sessão.
$_SESSION = [];

// Expira o cookie da sessão no navegador.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax'
        ]
    );
}

// Destrói a sessão no servidor.
session_destroy();

// Volta para a tela de login.
header('Location: /app/views/auth/login.php');
exit;
