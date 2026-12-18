<?php
/** Authorised, role- and identity-bound, single-use staff sign-up invitations. */
declare(strict_types=1);

function staff_invitation_schema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_staff_invitations (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function staff_invitation_valid_format(string $code): bool
{
    return strlen($code) <= 64 && preg_match('/^[0-9a-f]{48}$/iD', str_replace('-', '', $code)) === 1;
}

function staff_invitation_hash(string $code): string
{
    return hash('sha256', strtolower(str_replace('-', '', $code)));
}

function staff_invitation_id(string $id): string
{
    return strtoupper(trim($id));
}

/** Caller is an authenticated admin; the plaintext code is returned once, never stored. */
function staff_invitation_create(PDO $pdo, int $issuer, string $role, string $id, string $email): string
{
    if (!in_array($role, ['lecturer', 'advisor'], true)) throw new InvalidArgumentException('Invalid staff role.');
    staff_invitation_schema($pdo);
    $now = time();
    $raw = bin2hex(random_bytes(24));
    $pdo->prepare('INSERT INTO spp_staff_invitations
        (code_hash, staff_id, email, role, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([staff_invitation_hash($raw), staff_invitation_id($id), strtolower(trim($email)),
            $role, $issuer, $now, $now + 7 * 86400]);
    return implode('-', str_split($raw, 8));
}

/** Consume within the SAME transaction that inserts the account. An unsuccessful registration rolls back consumption. */
function staff_invitation_consume(PDO $pdo, string $code, string $role, string $id, string $email): bool
{
    if (!$pdo->inTransaction()) throw new LogicException('Invitation consumption requires a transaction.');
    if (!in_array($role, ['lecturer', 'advisor'], true) || !staff_invitation_valid_format($code)) return false;
    $now = time();
    $st = $pdo->prepare("UPDATE spp_staff_invitations AS i
        INNER JOIN users AS issuer ON issuer.id = i.created_by AND issuer.role = 'admin'
        SET i.used_at = ?
        WHERE i.code_hash = ? AND i.role = ? AND i.staff_id = ? AND i.email = ?
        AND i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > ?");
    $st->execute([$now, staff_invitation_hash($code), $role, staff_invitation_id($id), strtolower(trim($email)), $now]);
    return $st->rowCount() === 1;
}

/** Admins can inspect all invitations, including the historical advisor-issued codes. */
function staff_invitation_list(PDO $pdo): array
{
    staff_invitation_schema($pdo);
    $st = $pdo->prepare("SELECT i.id, i.staff_id, i.email, i.role, i.created_at, i.expires_at,
        issuer.user_id AS issuer_id,
        CASE WHEN i.used_at IS NOT NULL THEN 'Used'
            WHEN i.revoked_at IS NOT NULL THEN 'Revoked'
            WHEN i.expires_at <= ? THEN 'Expired'
            WHEN issuer.id IS NULL OR issuer.role <> 'admin' THEN 'Revoked'
            ELSE 'Active' END AS status
        FROM spp_staff_invitations i
        LEFT JOIN users issuer ON issuer.id = i.created_by
        ORDER BY i.id DESC LIMIT 100");
    $st->execute([time()]);
    return $st->fetchAll();
}

/** All admins are authorised to revoke any outstanding staff invitation. */
function staff_invitation_revoke(PDO $pdo, int $id): bool
{
    staff_invitation_schema($pdo);
    $now = time();
    $st = $pdo->prepare('UPDATE spp_staff_invitations SET revoked_at = ?
        WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > ?');
    $st->execute([$now, $id, $now]);
    return $st->rowCount() === 1;
}
