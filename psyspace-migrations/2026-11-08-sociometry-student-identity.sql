-- PsySpace: единый вход в социометрию по фамилии и секретному слову.
-- Выполнить один раз в базе u3674659_psyspace.
-- Повторный запуск безопасен для MySQL 8.0.

SET @psyspace_schema = DATABASE();

SET @psyspace_sql = IF(
 (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='sociometry_pins' AND COLUMN_NAME='surname_key')=0,
 'ALTER TABLE sociometry_pins ADD COLUMN surname_key VARCHAR(191) DEFAULT NULL',
 'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

SET @psyspace_sql = IF(
 (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='sociometry_pins' AND COLUMN_NAME='secret_word_hash')=0,
 'ALTER TABLE sociometry_pins ADD COLUMN secret_word_hash VARCHAR(255) DEFAULT NULL',
 'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

CREATE TABLE IF NOT EXISTS sociometry_progress (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 session_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 current_step TINYINT UNSIGNED NOT NULL DEFAULT 0,
 answers_json JSON NOT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_sociometry_progress_student (session_id,student_id),
 KEY idx_sociometry_progress_updated (session_id,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
