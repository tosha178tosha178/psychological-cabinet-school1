-- PsySpace: фамилия и секретное слово для повторного входа во фронтальный комплекс.
-- Выполнить один раз в базе u3674659_psyspace после миграций front-test-v1 и front-test-pin-rate-limit.
-- Секретное слово хранится только в виде password_hash; открытый текст в БД не записывается.

ALTER TABLE front_test_pins
  ADD COLUMN surname_key VARCHAR(191) DEFAULT NULL AFTER pin_ciphertext,
  ADD COLUMN secret_word_hash VARCHAR(255) DEFAULT NULL AFTER surname_key;

