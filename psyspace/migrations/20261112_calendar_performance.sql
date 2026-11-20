-- PsySpace: indexes for fast calendar month queries.
-- Safe to execute more than once: each index is created only when absent.

SET @psyspace_calendar_consultation_index_sql = IF(
    EXISTS(
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'consultations'
          AND index_name = 'idx_consultations_calendar_date'
    ),
    'SELECT 1',
    'ALTER TABLE consultations ADD INDEX idx_consultations_calendar_date (consultation_date)'
);
PREPARE psyspace_calendar_consultation_index_stmt FROM @psyspace_calendar_consultation_index_sql;
EXECUTE psyspace_calendar_consultation_index_stmt;
DEALLOCATE PREPARE psyspace_calendar_consultation_index_stmt;

SET @psyspace_calendar_desired_index_sql = IF(
    EXISTS(
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'consultations'
          AND index_name = 'idx_consultations_calendar_desired'
    ),
    'SELECT 1',
    'ALTER TABLE consultations ADD INDEX idx_consultations_calendar_desired (desired_datetime)'
);
PREPARE psyspace_calendar_desired_index_stmt FROM @psyspace_calendar_desired_index_sql;
EXECUTE psyspace_calendar_desired_index_stmt;
DEALLOCATE PREPARE psyspace_calendar_desired_index_stmt;
