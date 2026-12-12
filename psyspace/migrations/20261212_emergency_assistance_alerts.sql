-- Emergency alert workflow initiated by a class teacher and acknowledged by a psychologist/admin in MAX.
CREATE TABLE IF NOT EXISTS emergency_assistance_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id INT UNSIGNED NOT NULL,
  class_id INT UNSIGNED NOT NULL,
  class_name VARCHAR(80) NOT NULL,
  status ENUM('pending','accepted','delivery_failed') NOT NULL DEFAULT 'pending',
  accept_token_hash CHAR(64) NOT NULL,
  accepted_by INT UNSIGNED NULL,
  accepted_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_emergency_alert_teacher_status (teacher_id,status,created_at),
  KEY idx_emergency_alert_status_created (status,created_at),
  KEY idx_emergency_alert_class (class_id,created_at),
  KEY idx_emergency_alert_acceptor (accepted_by,accepted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
