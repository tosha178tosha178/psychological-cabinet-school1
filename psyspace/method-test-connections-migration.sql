-- Дополнительные методики: управление открытым подключением и счётчик активных устройств.
ALTER TABLE method_test_sessions
  ADD COLUMN connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER expires_at;

CREATE TABLE IF NOT EXISTS method_test_connections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  connection_token_hash CHAR(64) NOT NULL,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_method_test_connection_token (session_id, connection_token_hash),
  KEY idx_method_test_connections_active (session_id, last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
