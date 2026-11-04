-- PsySpace: отдельное хранение социометрических тестирований.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin до запуска тестирования.
CREATE TABLE IF NOT EXISTS sociometry_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  class_id BIGINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  title VARCHAR(150) NOT NULL DEFAULT 'Социометрия',
  public_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sociometry_public_token (public_token),
  KEY idx_sociometry_class (class_id,status),
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sociometry_responses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sociometry_response (session_id,student_id),
  KEY idx_sociometry_response_student (student_id),
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sociometry_choices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  response_id BIGINT UNSIGNED NOT NULL,
  question_code ENUM('seat_positive','seat_negative','birthday_positive','birthday_negative') NOT NULL,
  chosen_student_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sociometry_choice (response_id,question_code,chosen_student_id),
  KEY idx_sociometry_chosen_student (chosen_student_id,question_code),
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
