<?php
/** Security controls use only the authenticated account or the supplied login ID, never a client role grant. */
declare(strict_types=1);

function security_schema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_auth_limits (
        bucket CHAR(64) CHARACTER SET ascii PRIMARY KEY,
        started_at BIGINT UNSIGNED NOT NULL, attempts INT UNSIGNED NOT NULL,
        INDEX idx_spp_limit_age (started_at)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_security_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL, event VARCHAR(40) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_spp_event_user (user_id, id), INDEX idx_spp_event_age (created_at)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_recovery_codes (
        user_id BIGINT UNSIGNED PRIMARY KEY,
        code_hash CHAR(64) CHARACTER SET ascii NOT NULL,
        expires_at BIGINT UNSIGNED NOT NULL
    ) ENGINE=InnoDB");
    $ready = true;
}

function security_bucket(string $purpose, string $value): string
{
    return hash('sha256', $purpose . ':' . $value);
}

/** Atomic increment, shared across sessions and devices. Fixed 15-minute window. */
function security_limit(PDO $pdo, string $bucket, int $maximum): bool
{
    security_schema($pdo);
    $now = time();
    $cutoff = $now - 900;
    if (random_int(1, 100) === 1) {
        $pdo->prepare('DELETE FROM spp_auth_limits WHERE started_at < ?')->execute([$now - 86400]);
    }
    $st = $pdo->prepare('INSERT INTO spp_auth_limits (bucket, started_at, attempts) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE attempts = IF(started_at <= ?, 1, LEAST(attempts + 1, 1000000)),
        started_at = IF(started_at <= ?, ?, started_at)');
    $st->execute([$bucket, $now, $cutoff, $cutoff, $now]);
    $st = $pdo->prepare('SELECT attempts FROM spp_auth_limits WHERE bucket = ?');
    $st->execute([$bucket]);
    return (int) $st->fetchColumn() <= $maximum;
}

function security_attempt(PDO $pdo, string $purpose, string $id, int $accountMax = 8, int $ipMax = 80): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    // Do not trust forwarded IP headers supplied by a client.
    if (!security_limit($pdo, security_bucket($purpose . '-ip', $ip), $ipMax)) return false;
    return security_limit($pdo, security_bucket($purpose . '-id', mb_strtoupper(trim($id))), $accountMax);
}

function security_clear_attempt(PDO $pdo, string $purpose, string $id): void
{
    $pdo->prepare('DELETE FROM spp_auth_limits WHERE bucket = ?')
        ->execute([security_bucket($purpose . '-id', mb_strtoupper(trim($id)))]);
}

/** Store only event type, account ID, and timestamp (no passwords, tokens, grades or IPs). */
function security_log(PDO $pdo, int $uid, string $event): void
{
    if (!in_array($event, ['login_success','login_failed','logout','password_changed','profile_updated','recovery_created','password_recovered','account_created','staff_invitation_created','staff_invitation_revoked'], true)) return;
    try {
        security_schema($pdo);
        $pdo->prepare('INSERT INTO spp_security_events (user_id, event) VALUES (?, ?)')->execute([$uid, $event]);
        if (random_int(1, 50) === 1) {
            $pdo->prepare('DELETE FROM spp_auth_limits WHERE started_at < ?')->execute([time() - 86400]);
            $pdo->exec('DELETE FROM spp_security_events WHERE created_at < NOW() - INTERVAL 90 DAY');
            $pdo->prepare('DELETE FROM spp_recovery_codes WHERE expires_at < ?')->execute([time()]);
        }
    } catch (Throwable $ex) {
        error_log('[SPP] Security event could not be stored.');
    }
}

function security_events(PDO $pdo, int $uid): array
{
    security_schema($pdo);
    $st = $pdo->prepare('SELECT event, created_at FROM spp_security_events WHERE user_id = ?
        AND created_at >= NOW() - INTERVAL 90 DAY ORDER BY id DESC LIMIT 15');
    $st->execute([$uid]);
    return $st->fetchAll();
}

function security_code_hash(string $code): string
{
    return hash('sha256', strtolower(str_replace(['-', ' '], '', trim($code))));
}

/** Generate a high-entropy, single-use recovery code after verifying the current password. */
function security_generate_recovery(PDO $pdo, int $uid, string $password): ?string
{
    security_schema($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$uid]);
        $hash = $st->fetchColumn();
        if (!$hash || strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $hash)) {
            $pdo->rollBack();
            return null;
        }
        $code = bin2hex(random_bytes(24));
        $expires = time() + 180 * 86400;
        $pdo->prepare('INSERT INTO spp_recovery_codes (user_id, code_hash, expires_at) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at)')
            ->execute([$uid, security_code_hash($code), $expires]);
        $pdo->commit();
        security_log($pdo, $uid, 'recovery_created');
        return implode('-', str_split($code, 8));
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

/** Lock the account and code, update the password and consume the code atomically. */
function security_recover(PDO $pdo, string $id, string $code, string $password): bool
{
    security_schema($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id FROM users WHERE user_id = ? LIMIT 1 FOR UPDATE');
        $st->execute([$id]);
        $uid = $st->fetchColumn();
        $st = $pdo->prepare('SELECT code_hash, expires_at FROM spp_recovery_codes WHERE user_id = ? FOR UPDATE');
        $st->execute([(int) $uid]);
        $row = $st->fetch();
        $valid = hash_equals((string) ($row['code_hash'] ?? str_repeat('0', 64)), security_code_hash($code));
        if (!$uid || !$row || !$valid || (int) $row['expires_at'] < time()) {
            $pdo->rollBack();
            return false;
        }
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $uid]);
        $pdo->prepare('DELETE FROM spp_recovery_codes WHERE user_id = ?')->execute([$uid]);
        $pdo->commit();
        security_log($pdo, (int) $uid, 'password_recovered');
        return true;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}
