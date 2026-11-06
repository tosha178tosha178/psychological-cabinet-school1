-- PsySpace: отдельная роль классного руководителя.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.
-- Существующие роли и учётные записи не меняются.
ALTER TABLE users
  MODIFY COLUMN role ENUM('admin','psychologist','assistant','class_teacher')
  NOT NULL DEFAULT 'psychologist';
