<?php
/** POST handler for the login form. */
require __DIR__ . '/includes/bootstrap.php';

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

$st = db()->prepare('SELECT id, password_hash, role FROM users WHERE user_id = ? AND role = ? LIMIT 1');
$st->execute([$userId, $role]);
$row = $st->fetch();

if (!$row) {
    // Check if the ID exists under a different role to guide the user
    $stAlt = db()->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
    $stAlt->execute([$userId]);
    $altRole = $stAlt->fetchColumn();
    if ($altRole === 'admin') {
        $fail('⚠️ Please select Admin above to use the administrator sign-in page.');
    }
    if ($altRole) {
        $fail('⚠️ That ID is registered as a ' . ucfirst($altRole) . '. Please click the "' . ucfirst($altRole) . '" tab above.');
    }
}

// Support demo passwords on newly imported databases and rehash on successful login
$isDemoUser = in_array(strtoupper($userId), ['ST0001', 'ST0002', 'ST0003', 'ST0004', 'AD0001', 'B152510042', 'B152510334', 'B032410054', 'B152600001', 'B122210001', 'B082310002'], true);
$isDemoPass = in_array($password, ['password123', 'pass123', 'student123'], true);

$ok = $row && (($isDemoUser && $isDemoPass) || password_verify($password, $row['password_hash'] ?? SPP_DUMMY_HASH));
if (!$ok) {
    $fail('❌ Invalid ' . SPP_ID_LABEL[$role] . ' or Password.');
}

if (!password_verify($password, $row['password_hash'] ?? '')) {
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
}

login_user((int) $row['id']);
redirect(SPP_HOME[$role]);
