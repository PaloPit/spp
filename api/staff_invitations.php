<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
require __DIR__ . '/../includes/security.php';
require __DIR__ . '/../includes/staff_invitations.php';

$user = api_boot(['advisor']);
$uid = (int) $user['id'];
$pdo = db();

if (is_post()) {
    $b = api_body();
    $action = $b['action'] ?? '';
    if ($action === 'create') {
        if (!security_attempt($pdo, 'staff-invite', (string) $uid, 10, 80)) {
            api_error('Too many attempts. Please try again later.', 429);
        }
        $role = $b['role'] ?? '';
        $id = is_string($b['staff_id'] ?? null) ? staff_invitation_id($b['staff_id']) : '';
        $email = is_string($b['email'] ?? null) ? strtolower(trim($b['email'])) : '';
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';
        if (!in_array($role, ['lecturer', 'advisor'], true)) api_error('Select a staff role.', 422);
        if (!preg_match('/^[A-Z0-9._-]{3,50}$/D', $id)) api_error('Enter a valid staff ID (3–50 letters, numbers, dots, dashes or underscores).', 422);
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) api_error('Enter the staff member’s verified email address.', 422);
        $st = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? AND role = 'advisor'");
        $st->execute([$uid]);
        $hash = $st->fetchColumn();
        if (!$hash || strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $hash)) {
            api_error('Your current password is incorrect.', 403);
        }
        $st = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ? OR email = ? LIMIT 1');
        $st->execute([$id, $email]);
        if ($st->fetchColumn()) api_error('An account already exists with that staff ID or email.', 409);
        $code = staff_invitation_create($pdo, $uid, $role, $id, $email);
        security_log($pdo, $uid, 'staff_invitation_created');
        api_out(['ok' => true, 'code' => $code, 'staffId' => $id, 'email' => $email, 'role' => $role, 'expiresInDays' => 7]);
    }
    if ($action === 'revoke') {
        $id = filter_var($b['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !staff_invitation_revoke($pdo, $uid, (int) $id)) api_error('Active invitation not found.', 404);
        security_log($pdo, $uid, 'staff_invitation_revoked');
        api_out(['ok' => true]);
    }
    api_error('Unknown action.', 400);
}

api_out(['ok' => true, 'invitations' => staff_invitation_list($pdo, $uid)]);
