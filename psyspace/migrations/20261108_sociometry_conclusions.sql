-- Заключение психолого-педагогической службы для каждого социометрического тестирования.
-- Выполнить один раз в базе PsySpace до публикации обновлённого интерфейса и API.

CREATE TABLE IF NOT EXISTS sociometry_conclusions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    content MEDIUMTEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sociometry_conclusions_session (session_id),
    KEY idx_sociometry_conclusions_created_by (created_by),
    KEY idx_sociometry_conclusions_updated_by (updated_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
