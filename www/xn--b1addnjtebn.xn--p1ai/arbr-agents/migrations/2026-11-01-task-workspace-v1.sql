-- ARBR Agent Hub: рабочая среда задач, версия 1
-- Выполняется директором вручную в phpMyAdmin после проверки и переноса файлов.
-- Не изменяет существующие таблицы и данные.

CREATE TABLE IF NOT EXISTS arbr_task_chat_threads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id BIGINT UNSIGNED NOT NULL,
    thread_type VARCHAR(30) NOT NULL DEFAULT 'primary',
    title VARCHAR(190) DEFAULT NULL,
    agent_id BIGINT UNSIGNED DEFAULT NULL,
    created_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_task_chat_threads_task (task_id, thread_type, id),
    KEY idx_task_chat_threads_agent (agent_id),
    KEY idx_task_chat_threads_creator (created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS arbr_task_chat_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    thread_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    sender_type VARCHAR(20) NOT NULL,
    sender_user_id BIGINT UNSIGNED DEFAULT NULL,
    sender_agent_id BIGINT UNSIGNED DEFAULT NULL,
    body LONGTEXT NOT NULL,
    metadata JSON DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_task_chat_messages_thread (thread_id, id),
    KEY idx_task_chat_messages_task (task_id, id),
    KEY idx_task_chat_messages_user (sender_user_id),
    KEY idx_task_chat_messages_agent (sender_agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
