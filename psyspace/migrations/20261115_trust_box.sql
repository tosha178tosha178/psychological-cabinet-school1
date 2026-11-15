-- Анонимный «Ящик доверия» PsySpace.
-- Выполнить один раз в базе PsySpace до публикации обновления.

CREATE TABLE IF NOT EXISTS trust_box_chats (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    topic VARCHAR(120) NOT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    device_hash CHAR(64) NULL,
    token_hash CHAR(64) NULL,
    token_cipher TEXT NULL,
    secret_hash VARCHAR(255) NULL,
    risk_flag TINYINT(1) NOT NULL DEFAULT 0,
    saved TINYINT(1) NOT NULL DEFAULT 0,
    content_deleted TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trust_box_active_device (device_hash, status),
    UNIQUE KEY uq_trust_box_token_hash (token_hash),
    KEY idx_trust_box_status_updated (status, updated_at),
    KEY idx_trust_box_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trust_box_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    chat_id BIGINT UNSIGNED NOT NULL,
    sender ENUM('student','psychologist') NOT NULL,
    user_id INT UNSIGNED NULL,
    message_cipher MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_trust_box_messages_chat (chat_id, id),
    CONSTRAINT fk_trust_box_messages_chat
        FOREIGN KEY (chat_id) REFERENCES trust_box_chats(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trust_box_ip_activity (
    ip_hash CHAR(64) NOT NULL,
    window_start DATETIME NOT NULL,
    request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (ip_hash, window_start),
    KEY idx_trust_box_ip_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
