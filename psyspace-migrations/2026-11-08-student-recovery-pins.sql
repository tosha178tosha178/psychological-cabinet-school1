-- Резервные PIN-коды для восстановления доступа к незавершённым тестированиям.
-- Значения PIN хранятся в зашифрованном виде для показа психологу, а для проверки используется HMAC.
ALTER TABLE front_test_pins
  ADD COLUMN recovery_pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN recovery_pin_ciphertext TEXT DEFAULT NULL;

ALTER TABLE method_test_pins
  ADD COLUMN recovery_pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN recovery_pin_ciphertext TEXT DEFAULT NULL;

ALTER TABLE sociometry_pins
  ADD COLUMN recovery_pin_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN recovery_pin_ciphertext TEXT DEFAULT NULL;
