-- PsySpace: безопасное подключение к социометрии и индивидуальные PIN-коды.
-- Выполнить один раз в базе u3674659_psyspace после базовой миграции 2026-11-04-sociometry.sql.
-- На production не запускать до отдельного согласования.

ALTER TABLE sociometry_sessions
  ADD COLUMN connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER status;

CREATE TABLE IF NOT EXISTS sociometry_connections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  connection_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_id BIGINT UNSIGNED DEFAULT NULL,
  pin_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  blocked_until DATETIME DEFAULT NULL,
  connected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sociometry_connection_token (connection_token_hash),
  KEY idx_sociometry_connection_session_seen (session_id,last_seen_at),
  KEY idx_sociometry_connection_student (session_id,student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sociometry_pins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pin_ciphertext VARBINARY(255) NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sociometry_pin_student (session_id,student_id),
  UNIQUE KEY uq_sociometry_pin_value (session_id,pin_hash),
  KEY idx_sociometry_pin_used (session_id,used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
