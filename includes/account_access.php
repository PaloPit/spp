<?php
/** Append-only admin account status history. No deletion of users or academic records. */
declare(strict_types=1);

function account_access_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_admin_account_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        target_id BIGINT UNSIGNED NOT NULL,
        target_user_id VARCHAR(50) NOT NULL,
        target_role VARCHAR(20) NOT NULL,
        actor_user_id VARCHAR(50) NOT NULL,
        action ENUM('suspended','reactivated') NOT NULL,
        reason VARCHAR(200) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_spp_access_target (target_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** The last event ID is also the session revision. Re-activation never restores old sessions. */
function account_access_get(PDO $pdo, int $id): array
{
    try {
        $st = $pdo->prepare('SELECT id, action FROM spp_admin_account_events WHERE target_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch();
    } catch (PDOException $ex) {
        // Older installations have no table until the administrator opens the new dashboard.
        // Only a missing table means there have been no account status actions yet.
        if ((int) ($ex->errorInfo[1] ?? 0) !== 1146) throw $ex;
        $row = false;
    }
    return ['suspended' => $row && $row['action'] === 'suspended', 'stamp' => $row ? (string) $row['id'] : ''];
}
