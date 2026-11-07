-- PsySpace: возобновление обычных индивидуальных тестирований после закрытия вкладки.
-- Выполнить один раз в базе u3674659_psyspace после 2026-11-07-method-tests-v1.sql.
-- Миграция идемпотентна: существующие подключения и ответы не удаляются.

ALTER TABLE method_test_sessions
  ADD COLUMN IF NOT EXISTS connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER status;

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
