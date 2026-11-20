-- Управление доступностью встроенных методик каталога PsySpace.
-- Скрытие методики не удаляет её определения, созданные тестирования и ответы.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.

CREATE TABLE IF NOT EXISTS method_catalog_visibility (
 method_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 is_visible TINYINT(1) NOT NULL DEFAULT 1,
 updated_by BIGINT UNSIGNED DEFAULT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (method_key),
 KEY idx_method_catalog_visible (is_visible)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO method_catalog_visibility (method_key, is_visible) VALUES
 ('sociometry', 1),
 ('class_climate', 1),
 ('school_anxiety', 1),
 ('psychological_safety', 1),
 ('learning_motivation', 1),
 ('self_esteem', 1),
 ('conflict_strategies', 1),
 ('emotional_wellbeing', 1),
 ('communication_skills', 1),
 ('career_interests', 1),
 ('leadership_potential', 1),
 ('values_orientation', 1),
 ('school_adaptation', 1)
ON DUPLICATE KEY UPDATE method_key = VALUES(method_key);
