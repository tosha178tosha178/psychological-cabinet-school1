-- PsySpace: вход в стандартизированные и авторские методики по фамилии и секретному слову.
-- Выполнить один раз в базе u3674659_psyspace после миграции method-test-resume-v1.
-- Повторный запуск безопасен: колонки добавляются только при их отсутствии.

SET @psyspace_schema = DATABASE();

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_pins' AND COLUMN_NAME='surname_key')=0,
  'ALTER TABLE method_test_pins ADD COLUMN surname_key VARCHAR(191) DEFAULT NULL',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_pins' AND COLUMN_NAME='secret_word_hash')=0,
  'ALTER TABLE method_test_pins ADD COLUMN secret_word_hash VARCHAR(255) DEFAULT NULL',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;
