-- PsySpace: комплексные фронтальные тестирования с единым PIN на весь запуск.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.
-- Требует ранее выполненных миграций социометрии:
-- 2026-11-04-sociometry.sql, 2026-11-05-sociometry-pin-access.sql,
-- 2026-11-07-sociometry-closed-at.sql.

CREATE TABLE IF NOT EXISTS front_test_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  class_id BIGINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  title VARCHAR(150) NOT NULL DEFAULT 'Фронтальное тестирование',
  public_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at DATETIME DEFAULT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_public_token (public_token),
  KEY idx_front_test_class_status (class_id,status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS front_test_methods (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  front_session_id BIGINT UNSIGNED NOT NULL,
  method_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  method_session_id BIGINT UNSIGNED NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_method_order (front_session_id,sort_order),
  UNIQUE KEY uq_front_test_method_session (method_session_id),
  KEY idx_front_test_methods_session (front_session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS front_test_connections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  front_session_id BIGINT UNSIGNED NOT NULL,
  connection_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_id BIGINT UNSIGNED DEFAULT NULL,
  pin_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  blocked_until DATETIME DEFAULT NULL,
  connected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_connection_token (connection_token_hash),
  KEY idx_front_test_connection_session_seen (front_session_id,last_seen_at),
  KEY idx_front_test_connection_student (front_session_id,student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS front_test_pins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  front_session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pin_ciphertext VARBINARY(255) NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_pin_student (front_session_id,student_id),
  UNIQUE KEY uq_front_test_pin_value (front_session_id,pin_hash),
  KEY idx_front_test_pin_used (front_session_id,used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
