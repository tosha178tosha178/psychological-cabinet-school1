-- PsySpace: закрытый журнал консультаций и заявки классных руководителей.
CREATE TABLE IF NOT EXISTS consultations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    class_id BIGINT UNSIGNED NOT NULL,
    subject_type ENUM('student','teacher','parent') NOT NULL,
    student_id BIGINT UNSIGNED NULL,
    subject_name VARCHAR(190) NULL,
    requester_id BIGINT UNSIGNED NOT NULL,
    provider_id BIGINT UNSIGNED NULL,
    status ENUM('pending','scheduled','completed','cancelled') NOT NULL DEFAULT 'pending',
    desired_datetime DATETIME NULL,
    consultation_date DATETIME NULL,
    request_text TEXT NULL,
    result_text LONGTEXT NULL,
    protocol_path VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_consultations_class_status_date (class_id, status, consultation_date),
    KEY idx_consultations_requester (requester_id, status),
    KEY idx_consultations_provider (provider_id, status),
    KEY idx_consultations_student (student_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
