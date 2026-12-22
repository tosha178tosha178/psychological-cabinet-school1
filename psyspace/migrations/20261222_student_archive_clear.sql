-- Archive list clearing is persistent, while student cards and diagnostic history remain intact.
CREATE TABLE IF NOT EXISTS student_archive_cleared (
    history_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    cleared_by BIGINT UNSIGNED NOT NULL,
    cleared_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
