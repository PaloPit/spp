<?php
/** The dashboard notification bell; shares the Academic Centre's scoped notices and read state. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['student', 'lecturer', 'advisor', 'admin']);
require_once __DIR__ . '/../includes/academic_tools.php';

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) api_error('Method not allowed.', 405);
    $pdo = db();
    try {
        $notices = academic_notices($pdo, $user);
    } catch (PDOException $ex) {
        // A new installation may not have opened the Academic Centre yet.
        if ((int) ($ex->errorInfo[1] ?? 0) !== 1146) throw $ex;
        academic_schema($pdo);
        $notices = academic_notices($pdo, $user);
    }

    if ($method === 'POST') {
        $b = api_body();
        $action = $b['action'] ?? '';
        if ($action === 'mark_all') {
            academic_mark_read($pdo, $user, null);
        } elseif ($action === 'mark_read') {
            $key = $b['key'] ?? null;
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) api_error('Invalid notification.', 422);
            // Existing helper marks only notices visible to the authenticated account.
            academic_mark_read($pdo, $user, $key);
        } else {
            api_error('Unknown notification action.', 400);
        }
        $notices = academic_notices($pdo, $user);
    }
    api_out([
        'ok' => true,
        'unread' => count(array_filter($notices, fn($n) => !$n['read'])),
        'notices' => array_slice($notices, 0, 6),
    ]);
} catch (Throwable $ex) {
    error_log('[SPP] Notification bell: ' . $ex->getMessage());
    api_error('Notifications are temporarily unavailable. Please try again.', 500);
}
