-- PsySpace: возобновление обычных индивидуальных тестирований после закрытия вкладки.
-- Выполнить один раз в базе u3674659_psyspace после 2026-11-07-method-tests-v1.sql.
-- Повторный запуск безопасен для MySQL 8.0: существующие колонки и таблицы сохраняются.

SET @psyspace_schema = DATABASE();
SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_sessions' AND COLUMN_NAME='connections_open')=0,
  'ALTER TABLE method_test_sessions ADD COLUMN connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER status',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

CREATE TABLE IF NOT EXISTS method_test_connections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  connection_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_id BIGINT UNSIGNED DEFAULT NULL,
  pin_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  blocked_until DATETIME DEFAULT NULL,
  connected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_method_test_connection_token (connection_token_hash),
  KEY idx_method_test_connection_session_seen (session_id,last_seen_at),
  KEY idx_method_test_connection_student (session_id,student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_connections' AND COLUMN_NAME='student_id')=0,
  'ALTER TABLE method_test_connections ADD COLUMN student_id BIGINT UNSIGNED DEFAULT NULL AFTER connection_token_hash',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_connections' AND COLUMN_NAME='pin_attempts')=0,
  'ALTER TABLE method_test_connections ADD COLUMN pin_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER student_id',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_connections' AND COLUMN_NAME='blocked_until')=0,
  'ALTER TABLE method_test_connections ADD COLUMN blocked_until DATETIME DEFAULT NULL AFTER pin_attempts',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

SET @psyspace_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@psyspace_schema AND TABLE_NAME='method_test_connections' AND COLUMN_NAME='connected_at')=0,
  'ALTER TABLE method_test_connections ADD COLUMN connected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER blocked_until',
  'SELECT 1'
);
PREPARE psyspace_stmt FROM @psyspace_sql; EXECUTE psyspace_stmt; DEALLOCATE PREPARE psyspace_stmt;

CREATE TABLE IF NOT EXISTS method_test_progress (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  current_question_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  answers_json JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_method_test_progress_student (session_id,student_id),
  KEY idx_method_test_progress_updated (session_id,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
