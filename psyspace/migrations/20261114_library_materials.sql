-- PsySpace: общая методическая библиотека памяток и рекомендаций.
-- Выполнить один раз в базе данных PsySpace до публикации нового API.

CREATE TABLE IF NOT EXISTS psyspace_library_materials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    audience VARCHAR(100) NOT NULL,
    material_type VARCHAR(80) NOT NULL,
    summary VARCHAR(500) NULL,
    body MEDIUMTEXT NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_psyspace_library_created (created_at, id),
    KEY idx_psyspace_library_author (created_by, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
