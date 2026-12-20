-- Additive migration; optional if the application can create its tables.
CREATE TABLE IF NOT EXISTS spp_lecturer_followups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    lecturer_id BIGINT UNSIGNED NOT NULL,
    action_type VARCHAR(30) NOT NULL,
    status ENUM('pending','in_progress','followed_up') NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_spp_followup_enrollment (enrollment_id, lecturer_id, id),
    CONSTRAINT fk_spp_followup_enrollment FOREIGN KEY (enrollment_id)
        REFERENCES enrollments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
