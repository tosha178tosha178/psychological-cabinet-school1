-- Emergency psychological assistance case journal
CREATE TABLE IF NOT EXISTS emergency_assistance_cases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NULL,
  scenario_id VARCHAR(40) NOT NULL,
  scenario_title VARCHAR(180) NOT NULL,
  class_name VARCHAR(80) NOT NULL DEFAULT '',
  student_name VARCHAR(180) NOT NULL DEFAULT '',
  status VARCHAR(30) NOT NULL DEFAULT 'completed',
  details_json LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_emergency_cases_created (created_at),
  KEY idx_emergency_cases_student (student_id, created_at),
  KEY idx_emergency_cases_status (status, created_at),
  KEY idx_emergency_cases_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
