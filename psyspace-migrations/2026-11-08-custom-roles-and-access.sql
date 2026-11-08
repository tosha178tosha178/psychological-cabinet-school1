-- PsySpace: управляемые роли сотрудников и редактируемые права классных руководителей.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.

ALTER TABLE users
  MODIFY COLUMN role VARCHAR(64) NOT NULL DEFAULT 'psychologist';

CREATE TABLE IF NOT EXISTS user_roles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_code VARCHAR(64) NOT NULL,
  role_name VARCHAR(80) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_roles_code (role_code),
  UNIQUE KEY uq_user_roles_name (role_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO user_roles (role_code, role_name) VALUES
  ('psychologist', 'Психолог'),
  ('assistant', 'Ассистент'),
  ('class_teacher', 'Классный руководитель');
