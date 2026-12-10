<?php

declare(strict_types=1);

/**
 * Provedor de login único (OAuth 2.0, authorization code + PKCE) do Help Desk JR.
 *
 * Usado por oauth/authorize.php, oauth/token.php e oauth/userinfo.php.
 * Clientes autorizados (ex.: JR AI) ficam em $oauthClients, definido no
 * private_helpdesk/database.php, fora do site e fora do git.
 *
 * Códigos e tokens são guardados apenas como hash SHA-256.
 */
class OAuthServer
{
    public const CODE_TTL_SECONDS = 60;
    public const TOKEN_TTL_SECONDS = 600;

    private PDO $db;

    /** @var array<string, array{name?: string, secret_hash: string, redirect_uris: list<string>}> */
    private array $clients;

    public function __construct(PDO $db, array $clients)
    {
        $this->db = $db;
        $this->clients = $clients;
    }

    public function client(string $clientId): ?array
    {
        $client = $this->clients[$clientId] ?? null;

        return is_array($client) && !empty($client['secret_hash']) && !empty($client['redirect_uris'])
            ? $client
            : null;
    }

    public function isValidRedirectUri(array $client, string $redirectUri): bool
    {
        // Comparação exata: nada de prefixos ou curingas.
        return in_array($redirectUri, $client['redirect_uris'], true);
    }

    public function authenticateClient(string $clientId, string $secret): bool
    {
        $client = $this->client($clientId);

        if ($client === null || $secret === '') {
            // Mantém o tempo de resposta parecido com o de um cliente válido.
            password_verify($secret, password_hash('cliente-inexistente', PASSWORD_DEFAULT));
            return false;
        }

        return password_verify($secret, $client['secret_hash']);
    }

    public static function isValidCodeChallenge(string $challenge): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge);
    }

    public static function isValidCodeVerifier(string $verifier): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier);
    }

    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function userIsActive(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT active FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        return $user !== false && (bool) $user['active'];
    }

    /** Cria um código de autorização de uso único e devolve o valor em texto. */
    public function issueCode(string $clientId, int $userId, string $redirectUri, string $codeChallenge, string $scope): string
    {
        $this->purgeExpired();

        $code = bin2hex(random_bytes(32));

        $stmt = $this->db->prepare('
            INSERT INTO oauth_auth_codes
                (code_hash, client_id, user_id, redirect_uri, code_challenge, scope, expires_at)
            VALUES
                (:code_hash, :client_id, :user_id, :redirect_uri, :code_challenge, :scope,
                 DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::CODE_TTL_SECONDS . ' SECOND))
        ');
        $stmt->execute([
            'code_hash' => hash('sha256', $code),
            'client_id' => $clientId,
            'user_id' => $userId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'scope' => $scope,
        ]);

        return $code;
    }

    /**
     * Troca o código por um access token.
     *
     * @return array{access_token: string, scope: string}|string  Dados do token ou o código de erro OAuth.
     */
    public function exchangeCode(string $clientId, string $code, string $redirectUri, string $codeVerifier): array|string
    {
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare('
                SELECT code_hash, client_id, user_id, redirect_uri, code_challenge, scope, used_at,
                       expires_at > UTC_TIMESTAMP() AS still_valid
                FROM oauth_auth_codes
                WHERE code_hash = :code_hash
                LIMIT 1
                FOR UPDATE
            ');
            $stmt->execute(['code_hash' => hash('sha256', $code)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $valid = $row !== false
                && $row['used_at'] === null
                && (bool) $row['still_valid']
                && hash_equals($row['client_id'], $clientId)
                && hash_equals($row['redirect_uri'], $redirectUri)
                && hash_equals($row['code_challenge'], self::pkceChallenge($codeVerifier));

            if ($row !== false) {
                // Uso único: qualquer tentativa queima o código.
                $this->db->prepare('UPDATE oauth_auth_codes SET used_at = UTC_TIMESTAMP() WHERE code_hash = :h AND used_at IS NULL')
                    ->execute(['h' => $row['code_hash']]);
            }

            if (!$valid || !$this->userIsActive((int) $row['user_id'])) {
                $this->db->commit();
                return 'invalid_grant';
            }

            $token = bin2hex(random_bytes(32));

            $this->db->prepare('
                INSERT INTO oauth_access_tokens (token_hash, client_id, user_id, scope, expires_at)
                VALUES (:token_hash, :client_id, :user_id, :scope,
                        DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::TOKEN_TTL_SECONDS . ' SECOND))
            ')->execute([
                'token_hash' => hash('sha256', $token),
                'client_id' => $clientId,
                'user_id' => (int) $row['user_id'],
                'scope' => $row['scope'],
            ]);

            $this->db->commit();

            return ['access_token' => $token, 'scope' => (string) $row['scope']];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Dados do usuário dono de um access token válido, ou null. */
    public function userForToken(string $token): ?array
    {
        $stmt = $this->db->prepare('
            SELECT u.id, u.name, u.username, u.role
            FROM oauth_access_tokens t
            INNER JOIN users u ON u.id = t.user_id
            WHERE t.token_hash = :token_hash
              AND t.revoked_at IS NULL
              AND t.expires_at > UTC_TIMESTAMP()
              AND u.active = 1
            LIMIT 1
        ');
        $stmt->execute(['token_hash' => hash('sha256', $token)]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        return $user === false ? null : $user;
    }

    /** Remove de vez em quando códigos e tokens vencidos há mais de um dia. */
    private function purgeExpired(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }

        $this->db->exec('DELETE FROM oauth_auth_codes WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $this->db->exec('DELETE FROM oauth_access_tokens WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
    }

    /** Lê o "Authorization: Bearer ..." mesmo em servidores que escondem o cabeçalho. */
    public static function bearerToken(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $header = $value;
                    break;
                }
            }
        }

        return preg_match('/^Bearer\s+([A-Za-z0-9._~+\/-]+=*)$/i', trim((string) $header), $m) ? $m[1] : '';
    }

    public static function json(int $status, array $data): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
