-- ARBR Agent Hub — стратегические планы координатора и директора
-- MySQL 8.0
-- Выполнить один раз в phpMyAdmin на той же базе, где находятся arbr_management_reports.

CREATE TABLE IF NOT EXISTS arbr_strategic_plans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(255) NOT NULL,
    main_goal LONGTEXT NOT NULL,
    current_stage LONGTEXT DEFAULT NULL,
    directions_json LONGTEXT NOT NULL,
    next_actions_json LONGTEXT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending_approval',
    source_report_id BIGINT UNSIGNED DEFAULT NULL,
    parent_plan_id BIGINT UNSIGNED DEFAULT NULL,
    created_by_agent_id BIGINT UNSIGNED DEFAULT NULL,
    created_by_user_id BIGINT UNSIGNED DEFAULT NULL,
    reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,
    review_comment LONGTEXT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_arbr_strategic_plans_status_updated (status, updated_at),
    KEY idx_arbr_strategic_plans_source_report (source_report_id),
    KEY idx_arbr_strategic_plans_parent (parent_plan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS arbr_strategic_plan_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    plan_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_arbr_strategic_plan_task (plan_id, task_id),
    KEY idx_arbr_strategic_plan_tasks_task (task_id),
    CONSTRAINT fk_arbr_strategic_plan_tasks_plan
        FOREIGN KEY (plan_id) REFERENCES arbr_strategic_plans(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_arbr_strategic_plan_tasks_task
        FOREIGN KEY (task_id) REFERENCES arbr_tasks(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
