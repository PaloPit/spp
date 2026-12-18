-- Back up the selected SPP database before applying.
-- Append only the new role; preserve the original three role values.
ALTER TABLE users MODIFY COLUMN role ENUM('lecturer','advisor','student','admin') NOT NULL;

CREATE TABLE IF NOT EXISTS spp_staff_invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  staff_id VARCHAR(50) NOT NULL,
  email VARCHAR(254) NOT NULL,
  role ENUM('lecturer','advisor') NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  used_at BIGINT UNSIGNED NULL DEFAULT NULL,
  revoked_at BIGINT UNSIGNED NULL DEFAULT NULL,
  INDEX idx_spp_inviter (created_by, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Preserve invitation audit history; invalidate outstanding invitations
-- from accounts that no longer have the authority to issue them.
UPDATE spp_staff_invitations i
LEFT JOIN users issuer ON issuer.id = i.created_by
SET i.revoked_at = UNIX_TIMESTAMP()
WHERE i.used_at IS NULL AND i.revoked_at IS NULL
  AND i.expires_at > UNIX_TIMESTAMP()
  AND (issuer.id IS NULL OR issuer.role <> 'admin');
