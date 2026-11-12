-- Уведомления PsySpace: событие хранится один раз, отметка просмотра — отдельно для каждого получателя.
CREATE TABLE IF NOT EXISTS psyspace_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type VARCHAR(48) NOT NULL,
    title VARCHAR(190) NOT NULL,
    message VARCHAR(500) NOT NULL,
    target_page VARCHAR(48) NOT NULL DEFAULT 'calendar',
    related_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_psyspace_notifications_created (created_at, id),
    KEY idx_psyspace_notifications_related (event_type, related_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS psyspace_notification_recipients (
    notification_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    read_at DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (notification_id, user_id),
    KEY idx_psyspace_notification_unread (user_id, read_at, notification_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
