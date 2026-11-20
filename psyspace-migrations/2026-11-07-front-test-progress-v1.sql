-- PsySpace: серверное сохранение черновиков фронтального тестирования.
-- Выполнить один раз в базе u3674659_psyspace после 2026-11-07-front-test-v1.sql.

CREATE TABLE IF NOT EXISTS front_test_progress (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  front_session_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  method_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  current_question_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  answers_json JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_progress_student_method (front_session_id,student_id,method_key),
  KEY idx_front_test_progress_updated (front_session_id,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
