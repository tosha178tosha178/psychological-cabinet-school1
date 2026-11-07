-- PsySpace: дополнительная защита от перебора PIN фронтального тестирования.
-- Выполнить один раз в базе u3674659_psyspace после front-test-v1.
-- Хранится только HMAC IP-адреса; исходный IP не записывается.

CREATE TABLE IF NOT EXISTS front_test_pin_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  front_session_id BIGINT UNSIGNED NOT NULL,
  ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  blocked_until DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_front_test_pin_limit_ip (front_session_id,ip_hash),
  KEY idx_front_test_pin_limit_blocked (blocked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
