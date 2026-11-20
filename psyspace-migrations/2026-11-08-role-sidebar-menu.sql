-- PsySpace: единое боковое меню администратора с настройками видимости по ролям.
-- Выполнить один раз в базе u3674659_psyspace.
-- Для существующих ролей изначально включаются все обычные разделы меню;
-- администратор затем может отключить ненужные разделы для каждой роли.
-- Индивидуальные настройки сотрудников удаляются полностью.

CREATE TABLE IF NOT EXISTS role_sidebar_menu (
    role_code VARCHAR(64) NOT NULL,
    menu_code VARCHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_code, menu_code),
    KEY idx_role_sidebar_menu_code (menu_code)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_sidebar_menu (role_code, menu_code)
SELECT r.role_code, m.menu_code
FROM user_roles AS r
CROSS JOIN (
    SELECT 'home' AS menu_code
    UNION ALL SELECT 'students'
    UNION ALL SELECT 'diagnostics'
    UNION ALL SELECT 'consultations'
    UNION ALL SELECT 'development'
    UNION ALL SELECT 'prevention'
    UNION ALL SELECT 'events'
    UNION ALL SELECT 'calendar'
    UNION ALL SELECT 'documents'
    UNION ALL SELECT 'reports'
    UNION ALL SELECT 'audit'
    UNION ALL SELECT 'library'
    UNION ALL SELECT 'assistant'
) AS m;

DROP TABLE IF EXISTS user_sidebar_menu;
