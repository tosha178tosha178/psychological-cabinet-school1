-- Add an explicit terminal state for class-teacher cancellation.
-- Apply once on the REG.RU database after the original emergency-assistance migration.
ALTER TABLE emergency_assistance_alerts
  MODIFY status ENUM('pending','accepted','delivery_failed','cancelled') NOT NULL DEFAULT 'pending';
