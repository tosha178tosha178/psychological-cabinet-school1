-- PsySpace: сохраняем фактическую дату завершения социометрического тестирования.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.
ALTER TABLE sociometry_sessions
  ADD COLUMN closed_at DATETIME NULL DEFAULT NULL AFTER created_at;
