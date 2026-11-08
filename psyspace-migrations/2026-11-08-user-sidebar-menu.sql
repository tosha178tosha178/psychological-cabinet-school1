-- PsySpace: индивидуальные пункты бокового меню для каждой учётной записи.
-- Выполнить один раз в базе u3674659_psyspace до публикации обновлённых файлов.

CREATE TABLE IF NOT EXISTS user_sidebar_menu (
    user_id BIGINT UNSIGNED NOT NULL,
    menu_code VARCHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, menu_code),
    KEY idx_user_sidebar_menu_code (menu_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
