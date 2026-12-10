<?php

class AuthController
{
    private PDO $db;

    /**
     * Motivo da última falha de login.
     * 'inactive' = senha correta, mas usuário inativo.
     */
    public string $lastError = '';

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function login(string $username, string $password): bool
    {
        $sql = "SELECT id, name, username, password_hash, role, active
                FROM users
                WHERE username = :username
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'username' => trim($username)
        ]);

        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->lastError = '';

        if (!$user) {
            return false;
        }

        if (!password_verify($password, $user['password_hash'])) {
            return false;
        }

        // Só informa "inativo" para quem acertou a senha,
        // assim ninguém descobre quais logins existem.
        if (!(bool) $user['active']) {
            $this->lastError = 'inactive';
            return false;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        session_regenerate_id(true);

        $_SESSION['user'] = [
            'id'       => $user['id'],
            'name'     => $user['name'],
            'username' => $user['username'],
            'role'     => $user['role']
        ];

        return true;
    }
}
