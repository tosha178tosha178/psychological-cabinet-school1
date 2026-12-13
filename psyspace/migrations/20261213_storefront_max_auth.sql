CREATE TABLE IF NOT EXISTS psyspace_store_users (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, max_user_id BIGINT UNSIGNED NOT NULL,
 display_name VARCHAR(190) NOT NULL DEFAULT 'Пользователь MAX', avatar_url VARCHAR(1000) NULL,
 balance DECIMAL(12,2) NOT NULL DEFAULT 0.00, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_login_at DATETIME NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 PRIMARY KEY(id), UNIQUE KEY uq_store_users_max(max_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psyspace_store_auth_challenges (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, token_hash CHAR(64) NOT NULL,
 max_user_id BIGINT UNSIGNED NULL, display_name VARCHAR(190) NULL, avatar_url VARCHAR(1000) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, expires_at DATETIME NOT NULL,
 confirmed_at DATETIME NULL, consumed_at DATETIME NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_store_auth_challenge_hash(token_hash), KEY idx_store_auth_challenge_expiry(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psyspace_store_remember_tokens (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL,
 selector CHAR(24) NOT NULL, validator_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, expires_at DATETIME NOT NULL, last_used_at DATETIME NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_store_remember_selector(selector), KEY idx_store_remember_user(user_id),
 KEY idx_store_remember_expiry(expires_at),
 CONSTRAINT fk_store_remember_user FOREIGN KEY(user_id) REFERENCES psyspace_store_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Одноразовые ссылки из MAX для открытия личного кабинета в браузере
CREATE TABLE IF NOT EXISTS psyspace_store_login_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash CHAR(64) NOT NULL,
    max_user_id BIGINT UNSIGNED NOT NULL,
    display_name VARCHAR(190) NOT NULL DEFAULT 'Пользователь MAX',
    avatar_url VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_store_login_link_hash (token_hash),
    KEY idx_store_login_link_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
