<?php
/** POST handler for the sign-up form. */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';
require __DIR__ . '/includes/staff_invitations.php';

if (!is_post()) {
    redirect('index.php');
}

$role = post('role');
if (!in_array($role, SPP_REGISTRATION_ROLES, true)) {
    flash_set(['mode' => 'register', 'role' => 'student', 'errors' => ['_' => 'Please choose a valid account type.']]);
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

$staff = $role !== 'student';
$invitation = $staff ? post('invitation_code') : '';
if ($staff && !staff_invitation_valid_format($invitation)) {
    $errors['invitation_code'] = 'Enter a valid invitation code from the admin.';
}

$pw = post_raw('password');
$pw2 = post_raw('password2');
if ($problem = password_problem($pw)) {
    $errors['password'] = $problem;
}
if ($pw2 === '') {
    $errors['password2'] = 'Please confirm your password.';
} elseif ($pw !== $pw2) {
    $errors['password2'] = 'Passwords do not match. Please enter the same password.';
}

if ($errors) {
    $fail($errors);
}

$pdo = db();
try {
    // DDL must run before the transaction (MySQL commits DDL implicitly).
    if ($staff) staff_invitation_schema($pdo);
    $passwordHash = password_hash($pw, PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    if ($staff && !staff_invitation_consume($pdo, $invitation, $role, $userId, $clean['email'])) {
        $pdo->rollBack();
        $fail(['invitation_code' => 'The invitation is invalid, expired, already used, revoked, or not issued for these account details.']);
    }
    $pdo->prepare(
        'INSERT INTO users (full_name, user_id, email, phone, password_hash, role) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $clean['full_name'], $userId, $clean['email'], $clean['phone'],
        $passwordHash, $role,
    ]);
    $newUid = (int) $pdo->lastInsertId();
    $pdo->commit();
    security_log($pdo, $newUid, 'account_created');
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    // The unique keys also handle otherwise-valid simultaneous registrations.
    if ($ex instanceof PDOException && ($dup = duplicate_key_error($ex))) {
        $fail([$dup[0] => $dup[0] === 'user_id' ? "This $idLabel is already taken." : $dup[1]]);
    }
    error_log('[SPP] Register failed.');
    $fail(['_' => '⚠️ Something went wrong while creating your account. Please try again.']);
}

flash_set([
    'mode'    => 'login',
    'role'    => $role,
    'old'     => ['user_id' => $userId],
    'success' => '✅ ' . $clean['full_name'] . ' (' . $userId . ') registered! You can now log in.',
]);
redirect('index.php');
