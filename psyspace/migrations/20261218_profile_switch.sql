-- Separate account PIN hashes and durable throttling for profile switching.
CREATE TABLE IF NOT EXISTS profile_switch_pins (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    pin_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS profile_switch_attempts (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
