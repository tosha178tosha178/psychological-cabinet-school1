CREATE TABLE IF NOT EXISTS psyspace_store_demo_tests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  class_name VARCHAR(80) NOT NULL,
  student_name VARCHAR(160) NOT NULL,
  test_title VARCHAR(150) NOT NULL,
  method_key VARCHAR(80) NOT NULL DEFAULT 'class_climate',
  status ENUM('open','completed') NOT NULL DEFAULT 'open',
  answers_json LONGTEXT NULL,
  score DECIMAL(5,3) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_store_demo_token (token_hash),
  KEY idx_store_demo_user_expiry (user_id, expires_at),
  CONSTRAINT fk_store_demo_user FOREIGN KEY (user_id) REFERENCES psyspace_store_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;