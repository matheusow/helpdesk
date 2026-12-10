<?php

declare(strict_types=1);

/*
 * Login único - etapa 1 (navegador do colaborador).
 * GET /oauth/authorize?response_type=code&client_id=...&redirect_uri=...
 *     &scope=...&state=...&code_challenge=...&code_challenge_method=S256
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/php_errors.log');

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

header('Cache-Control: no-store');

require_once __DIR__ . '/../../private_helpdesk/database.php';
require_once __DIR__ . '/../app/controllers/OAuthServer.php';

function oauthErrorPage(string $message): never
{
    http_response_code(400);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Login | Help Desk JR</title></head>'
        . '<body style="font-family:sans-serif;padding:40px"><h1>Não foi possível continuar o login</h1><p>'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
        . '</p><p><a href="/">Voltar ao Help Desk</a></p></body></html>';
    exit;
}

function redirectWithParams(string $redirectUri, array $params): never
{
    $separator = str_contains($redirectUri, '?') ? '&' : '?';
    header('Location: ' . $redirectUri . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    exit;
}

$server = new OAuthServer($pdo, isset($oauthClients) && is_array($oauthClients) ? $oauthClients : []);

$clientId = (string) ($_GET['client_id'] ?? '');
$redirectUri = (string) ($_GET['redirect_uri'] ?? '');
$client = $server->client($clientId);

// Cliente ou endereço de retorno inválidos: nunca redireciona (evita redirecionamento aberto).
if ($client === null || !$server->isValidRedirectUri($client, $redirectUri)) {
    oauthErrorPage('Sistema de origem não autorizado.');
}

$state = (string) ($_GET['state'] ?? '');
$back = $state !== '' ? ['state' => $state] : [];

if (strlen($state) > 500) {
    redirectWithParams($redirectUri, ['error' => 'invalid_request']);
}

if (($_GET['response_type'] ?? '') !== 'code') {
    redirectWithParams($redirectUri, ['error' => 'unsupported_response_type'] + $back);
}

$codeChallenge = (string) ($_GET['code_challenge'] ?? '');

if (($_GET['code_challenge_method'] ?? '') !== 'S256' || !OAuthServer::isValidCodeChallenge($codeChallenge)) {
    redirectWithParams($redirectUri, ['error' => 'invalid_request', 'error_description' => 'PKCE S256 obrigatorio'] + $back);
}

$scope = substr(preg_replace('/[^a-z_ ]/', '', strtolower((string) ($_GET['scope'] ?? ''))), 0, 255);

// Ainda não logado no Help Desk: mostra a tela de login e volta para cá depois.
if (empty($_SESSION['user']['id'])) {
    $_SESSION['oauth_return'] = (string) $_SERVER['REQUEST_URI'];
    header('Location: /app/views/auth/login.php');
    exit;
}

$userId = (int) $_SESSION['user']['id'];

try {
    if (!$server->userIsActive($userId)) {
        redirectWithParams($redirectUri, ['error' => 'access_denied'] + $back);
    }

    $code = $server->issueCode($clientId, $userId, $redirectUri, $codeChallenge, $scope);
} catch (Throwable $e) {
    error_log('Erro no oauth/authorize: ' . $e->getMessage());
    redirectWithParams($redirectUri, ['error' => 'server_error'] + $back);
}

redirectWithParams($redirectUri, ['code' => $code] + $back);
