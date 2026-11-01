-- ARBR Agent Hub: AI administrator dispatch and director approval
-- MySQL 8.0
-- Stores the administrator's proposal separately from real agent tasks.
-- Real tasks are inserted into arbr_tasks only after director approval.

CREATE TABLE IF NOT EXISTS arbr_admin_dispatches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    report_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    admin_agent_id BIGINT UNSIGNED NOT NULL,
    admin_task_id BIGINT UNSIGNED DEFAULT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'queued',
    proposal_json JSON DEFAULT NULL,
    review_comment TEXT DEFAULT NULL,
    error_message TEXT DEFAULT NULL,
    reviewed_by_user_id BIGINT UNSIGNED DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    generated_at DATETIME DEFAULT NULL,
    created_task_ids_json JSON DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_arbr_admin_dispatch_report (report_id),
    UNIQUE KEY uq_arbr_admin_dispatch_task (admin_task_id),
    KEY idx_arbr_admin_dispatch_status (status, updated_at),
    KEY idx_arbr_admin_dispatch_plan (plan_id),
    KEY idx_arbr_admin_dispatch_agent (admin_agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
