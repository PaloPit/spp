-- Optional additive migration if automatic creation is unavailable.
CREATE TABLE IF NOT EXISTS spp_auth_limits (
  bucket CHAR(64) CHARACTER SET ascii PRIMARY KEY,
  started_at BIGINT UNSIGNED NOT NULL,
  attempts INT UNSIGNED NOT NULL,
  INDEX idx_spp_limit_age (started_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS spp_security_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  event VARCHAR(40) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_spp_event_user (user_id, id),
  INDEX idx_spp_event_age (created_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS spp_recovery_codes (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  code_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;
