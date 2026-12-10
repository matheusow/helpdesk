-- Help Desk JR - login único (OAuth) para o JR AI
-- Cria apenas tabelas novas. Nenhuma tabela existente é alterada.
-- Rodar no phpMyAdmin do banco do Help Desk (primeiro no ambiente dev).

CREATE TABLE IF NOT EXISTS oauth_auth_codes (
    code_hash      CHAR(64)        NOT NULL,
    client_id      VARCHAR(80)     NOT NULL,
    user_id        BIGINT UNSIGNED NOT NULL,
    redirect_uri   VARCHAR(500)    NOT NULL,
    code_challenge VARCHAR(128)    NOT NULL,
    scope          VARCHAR(255)    NOT NULL DEFAULT '',
    expires_at     DATETIME        NOT NULL COMMENT 'UTC',
    used_at        DATETIME        NULL     COMMENT 'UTC',
    created_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (code_hash),
    KEY idx_oauth_codes_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oauth_access_tokens (
    token_hash CHAR(64)        NOT NULL,
    client_id  VARCHAR(80)     NOT NULL,
    user_id    BIGINT UNSIGNED NOT NULL,
    scope      VARCHAR(255)    NOT NULL DEFAULT '',
    expires_at DATETIME        NOT NULL COMMENT 'UTC',
    revoked_at DATETIME        NULL     COMMENT 'UTC',
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_hash),
    KEY idx_oauth_tokens_user (user_id),
    KEY idx_oauth_tokens_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
