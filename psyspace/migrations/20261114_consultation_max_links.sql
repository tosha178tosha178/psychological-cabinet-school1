-- PsySpace: формат консультации и ссылка на комнату MAX.
ALTER TABLE consultations
    ADD COLUMN consultation_mode ENUM('in_person','online') NOT NULL DEFAULT 'in_person' AFTER request_text,
    ADD COLUMN meeting_url VARCHAR(1000) NULL AFTER consultation_mode;
