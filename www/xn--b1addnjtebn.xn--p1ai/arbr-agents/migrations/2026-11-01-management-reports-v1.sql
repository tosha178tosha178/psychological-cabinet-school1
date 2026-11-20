-- ARBR Agent Hub
-- Управленческие отчёты координатора и связь с задачами
-- Миграция v1
-- MySQL 8.0
-- Таблицы уже могли быть созданы вручную; CREATE IF NOT EXISTS безопасен для повторного запуска.

CREATE TABLE IF NOT EXISTS arbr_management_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(255) NOT NULL,
    analysis_summary LONGTEXT DEFAULT NULL,
    report_content LONGTEXT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending_approval',
    created_by_agent_id BIGINT UNSIGNED DEFAULT NULL,
    reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,
    review_comment TEXT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    delivered_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    metadata JSON DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_management_reports_status (status, created_at),
    KEY idx_management_reports_creator (created_by_agent_id),
    KEY idx_management_reports_reviewer (reviewed_by_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS arbr_management_report_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    report_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_management_report_task (report_id, task_id),
    KEY idx_management_report_tasks_report (report_id),
    KEY idx_management_report_tasks_task (task_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
