<?php

declare(strict_types=1);

/*
 * Login único - etapa 2 (servidor do sistema cliente, nunca o navegador).
 * POST /oauth/token  (application/x-www-form-urlencoded)
 *   grant_type=authorization_code, code, redirect_uri, client_id,
 *   client_secret (ou HTTP Basic), code_verifier
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/php_errors.log');

require_once __DIR__ . '/../../private_helpdesk/database.php';
require_once __DIR__ . '/../app/controllers/OAuthServer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    OAuthServer::json(405, ['error' => 'invalid_request']);
}

$server = new OAuthServer($pdo, isset($oauthClients) && is_array($oauthClients) ? $oauthClients : []);

$clientId = (string) ($_POST['client_id'] ?? $_SERVER['PHP_AUTH_USER'] ?? '');
$clientSecret = (string) ($_POST['client_secret'] ?? $_SERVER['PHP_AUTH_PW'] ?? '');

if (!$server->authenticateClient($clientId, $clientSecret)) {
    OAuthServer::json(401, ['error' => 'invalid_client']);
}

if (($_POST['grant_type'] ?? '') !== 'authorization_code') {
    OAuthServer::json(400, ['error' => 'unsupported_grant_type']);
}

$code = (string) ($_POST['code'] ?? '');
$redirectUri = (string) ($_POST['redirect_uri'] ?? '');
$codeVerifier = (string) ($_POST['code_verifier'] ?? '');

if ($code === '' || $redirectUri === '' || !OAuthServer::isValidCodeVerifier($codeVerifier)) {
    OAuthServer::json(400, ['error' => 'invalid_request']);
}

try {
    $result = $server->exchangeCode($clientId, $code, $redirectUri, $codeVerifier);
} catch (Throwable $e) {
    error_log('Erro no oauth/token: ' . $e->getMessage());
    OAuthServer::json(500, ['error' => 'server_error']);
}

if (is_string($result)) {
    OAuthServer::json(400, ['error' => $result]);
}

OAuthServer::json(200, [
    'access_token' => $result['access_token'],
    'token_type' => 'Bearer',
    'expires_in' => OAuthServer::TOKEN_TTL_SECONDS,
    'scope' => $result['scope'],
]);
