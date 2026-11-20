-- Таймер для серий Raven SPM: четыре минуты с момента первого открытия заданий.
-- Выполнить один раз в базе PsySpace через phpMyAdmin.
SET @psyspace_schema = DATABASE();
SET @psyspace_sql = IF(
 (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_progress' AND COLUMN_NAME='started_at')=0,
 'ALTER TABLE method_test_progress ADD COLUMN started_at DATETIME DEFAULT NULL AFTER answers_json',
 'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;
