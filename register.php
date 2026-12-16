<?php
/** POST handler for the sign-up form. */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';

if (!is_post()) {
    redirect('index.php');
}

$role = post('role');
// Public sign-up cannot grant staff permissions.
if ($role !== 'student') {
    flash_set(['mode' => 'register', 'role' => 'student', 'errors' => ['_' => 'Staff accounts must be provisioned by the system owner.']]);
    redirect('index.php');
}
$idLabel = SPP_ID_LABEL[$role];

$old = [
    'full_name' => post('full_name'),
    'user_id'   => normalise_user_id($role, post('user_id')),
    'email'     => post('email'),
    'phone'     => post('phone'),
];

$fail = function (array $errors) use ($role, $old): never {
    flash_set(['mode' => 'register', 'role' => $role, 'old' => $old, 'errors' => $errors]);
    redirect('index.php');
};

if (!csrf_valid()) {
    $fail(['_' => '⚠️ Your session expired. Please try again.']);
}

try {
    if (!security_attempt(db(), 'register', $old['user_id'], 5, 30)) {
        $fail(['_' => 'Too many registration attempts. Please try again later.']);
    }
} catch (Throwable $ex) {
    $fail(['_' => 'Registration is temporarily unavailable.']);
}
[$clean, $errors] = validate_profile($old);

$userId = $old['user_id'];
if ($userId === '') {
    $errors['user_id'] = "Please enter a $idLabel.";
} elseif ($role === 'student' && ($idErr = student_id_problem($userId))) {
    $errors['user_id'] = $idErr;
} elseif (strlen($userId) < 3 || strlen($userId) > 50 || !preg_match('/^[A-Za-z0-9._-]+$/', $userId)) {
    $errors['user_id'] = "$idLabel must be 3-50 characters: letters, numbers, dots, dashes or underscores.";
} else {
    $st = db()->prepare('SELECT 1 FROM users WHERE user_id = ? LIMIT 1');
    $st->execute([$userId]);
    if ($st->fetch()) {
        $errors['user_id'] = "Registration could not be completed for this ID.";
    } else {
        // Do not let a stranger claim an existing academic record simply by guessing its matric number.
        $st = db()->prepare('SELECT 1 FROM student_records WHERE matric_no = ? LIMIT 1');
        $st->execute([$userId]);
        if ($st->fetch()) $errors['user_id'] = 'Contact the system owner to activate your existing academic record.';
    }
}

$pw = post_raw('password');
$pw2 = post_raw('password2');
if ($problem = password_problem($pw)) {
    $errors['password'] = $problem;
} elseif ($pw !== $pw2) {
    $errors['password2'] = 'Passwords do not match.';
}

if ($errors) {
    $fail($errors);
}

try {
    db()->prepare(
        'INSERT INTO users (full_name, user_id, email, phone, password_hash, role) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $clean['full_name'], $userId, $clean['email'], $clean['phone'],
        password_hash($pw, PASSWORD_DEFAULT), $role,
    ]);
    security_log(db(), (int) db()->lastInsertId(), 'account_created');
} catch (PDOException $ex) {
    // Two people registering the same value at the same moment: the unique keys catch it.
    if ($dup = duplicate_key_error($ex)) {
        $fail([$dup[0] => $dup[0] === 'user_id' ? "This $idLabel is already taken." : $dup[1]]);
    }
    error_log('[SPP] Register failed: ' . $ex->getMessage());
    $fail(['_' => '⚠️ Something went wrong while creating your account. Please try again.']);
}

flash_set([
    'mode'    => 'login',
    'role'    => $role,
    'old'     => ['user_id' => $userId],
    'success' => '✅ ' . $clean['full_name'] . ' (' . $userId . ') registered! You can now log in.',
]);
redirect('index.php');
