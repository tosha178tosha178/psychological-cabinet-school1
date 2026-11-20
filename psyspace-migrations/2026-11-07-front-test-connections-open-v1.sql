-- PsySpace: состояние QR-подключения фронтального тестирования.
-- Выполнить один раз после 2026-11-07-front-test-v1.sql.
ALTER TABLE front_test_sessions
  ADD COLUMN connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER status;
