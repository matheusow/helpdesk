<?php

declare(strict_types=1);

/*
 * Login único - etapa 3 (servidor do sistema cliente).
 * GET /oauth/userinfo  com  Authorization: Bearer <access_token>
 * Resposta: { "sub", "name", "email", "preferred_username", "role" }
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/php_errors.log');

require_once __DIR__ . '/../../private_helpdesk/database.php';
require_once __DIR__ . '/../app/controllers/OAuthServer.php';

$token = OAuthServer::bearerToken();

if ($token === '') {
    header('WWW-Authenticate: Bearer');
    OAuthServer::json(401, ['error' => 'invalid_token']);
}

$server = new OAuthServer($pdo, isset($oauthClients) && is_array($oauthClients) ? $oauthClients : []);

try {
    $user = $server->userForToken($token);
} catch (Throwable $e) {
    error_log('Erro no oauth/userinfo: ' . $e->getMessage());
    OAuthServer::json(500, ['error' => 'server_error']);
}

if ($user === null) {
    header('WWW-Authenticate: Bearer error="invalid_token"');
    OAuthServer::json(401, ['error' => 'invalid_token']);
}

OAuthServer::json(200, [
    'sub' => (string) $user['id'],
    'name' => (string) $user['name'],
    'email' => strtolower((string) $user['username']),
    'preferred_username' => (string) $user['username'],
    'role' => (string) $user['role'],
]);
