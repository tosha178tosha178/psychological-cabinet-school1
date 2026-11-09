-- PsySpace: расширение индивидуального сопровождения — текст запроса и первичный психологический портрет.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin до публикации обновлённого API.
ALTER TABLE student_support
  ADD COLUMN request_description TEXT NULL AFTER request_type,
  ADD COLUMN psychological_profile LONGTEXT NULL AFTER request_description;
