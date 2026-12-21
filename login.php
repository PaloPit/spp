<?php
/** POST handler for the login form. */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';

if (!is_post()) {
    redirect('index.php');
}

$role = post('role');
if (!in_array($role, SPP_ROLES, true)) {
    $role = 'lecturer';
}
$userId = normalise_user_id($role, post('user_id'));
$password = post_raw('password');

$fail = function (string $msg) use ($role, $userId): never {
    flash_set(['mode' => 'login', 'role' => $role, 'old' => ['user_id' => $userId], 'errors' => ['_' => $msg]]);
    redirect('index.php');
};

if (!csrf_valid()) {
    $fail('⚠️ Your session expired. Please try again.');
}
if ($userId === '' || $password === '') {
    $fail('⚠️ Please enter your ' . SPP_ID_LABEL[$role] . ' and password.');
}

if (!preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $userId)) $fail('Invalid ID, role or password.');

// The same generic response is used for unknown accounts and the wrong role/password.
try {
    $pdo = db();
    if (!security_attempt($pdo, 'login', $userId)) {
        $fail('Too many sign-in attempts. Please try again in 15 minutes.');
    }
    $st = $pdo->prepare('SELECT id, password_hash, role FROM users WHERE user_id = ? AND role = ? LIMIT 1');
    $st->execute([$userId, $role]);
    $row = $st->fetch();
    $hash = (string) ($row['password_hash'] ?? SPP_DUMMY_HASH);
    $valid = strlen($password) <= 72 && !str_contains($password, "\0")
        && password_verify($password, $hash);
    if (!$row || !$valid) {
        if ($row) security_log($pdo, (int) $row['id'], 'login_failed');
        $fail('Invalid ID, role or password.');
    }
    $access = account_access_get($pdo, (int) $row['id']);
    if ($access['suspended']) {
        $fail('Your account has been suspended. Please contact your system administrator.');
    }
    security_clear_attempt($pdo, 'login', $userId);
    security_log($pdo, (int) $row['id'], 'login_success');
    login_user((int) $row['id'], $hash, $access['stamp']);
    redirect(SPP_HOME[$role]);
} catch (Throwable $ex) {
    error_log('[SPP] Sign-in could not be completed.');
    $fail('Sign-in is temporarily unavailable. Please try again later.');
}
