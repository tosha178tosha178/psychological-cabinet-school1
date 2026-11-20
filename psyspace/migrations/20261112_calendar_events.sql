-- PsySpace: personal and shared calendar events.
CREATE TABLE IF NOT EXISTS calendar_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id BIGINT UNSIGNED NOT NULL,
    visibility ENUM('private','shared') NOT NULL DEFAULT 'private',
    title VARCHAR(190) NOT NULL,
    details TEXT NULL,
    start_at DATETIME NOT NULL,
    end_at DATETIME NULL,
    all_day TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_calendar_events_start_visibility (start_at, visibility),
    KEY idx_calendar_events_owner_start (owner_id, start_at),
    KEY idx_calendar_events_visibility_start (visibility, start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
