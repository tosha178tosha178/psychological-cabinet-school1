-- Универсальные школьные опросники PsySpace (11 авторских скрининговых анкет).
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.
CREATE TABLE IF NOT EXISTS method_test_sessions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 class_id BIGINT UNSIGNED NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 method_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(150) NOT NULL,
 public_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 status ENUM('open','closed') NOT NULL DEFAULT 'open',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 closed_at DATETIME DEFAULT NULL,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_method_test_token(public_token),
 KEY idx_method_test_class(class_id,method_key,status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS method_test_pins (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 session_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 pin_ciphertext VARBINARY(255) NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 blocked_until DATETIME DEFAULT NULL,
 used_at DATETIME DEFAULT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_method_pin_student(session_id,student_id),
 UNIQUE KEY uq_method_pin_hash(session_id,pin_hash),
 KEY idx_method_pin_used(session_id,used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS method_test_responses (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 session_id BIGINT UNSIGNED NOT NULL,
 student_id BIGINT UNSIGNED NOT NULL,
 answers_json JSON NOT NULL,
 score DECIMAL(7,3) NOT NULL DEFAULT 0,
 submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_method_response_student(session_id,student_id),
 KEY idx_method_response_session(session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS method_test_attempt_limits (
 session_id BIGINT UNSIGNED NOT NULL,
 ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 blocked_until DATETIME DEFAULT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(session_id,ip_hash),
 KEY idx_method_attempt_blocked(blocked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
