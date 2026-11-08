-- PsySpace: пользовательский профиль — описание и фотография.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.
ALTER TABLE users
  ADD COLUMN bio TEXT NULL AFTER full_name,
  ADD COLUMN avatar_path VARCHAR(255) NULL AFTER bio;
