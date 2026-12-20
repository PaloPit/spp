<?php
/**
 * Edit profile - available to every role (student, lecturer, advisor, admin).
 * Two forms on one page: profile details, and change password.
 */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';
$user = require_login();

$home = SPP_HOME[$user['role']];
$idLabel = SPP_ID_LABEL[$user['role']];

// ------------------------------------------------------------ POST handling
if (is_post()) {
    $action = post('action');

    $back = function (array $flash) {
        flash_set($flash);
        redirect('profile.php');
    };

    if (!csrf_valid()) {
        $back(['form' => $action, 'type' => 'error', 'msg' => '⚠️ Your session expired. Please try again.']);
    }

    if ($action === 'info') {
        $input = ['full_name' => post('full_name'), 'email' => post('email'), 'phone' => post('phone')];
        [$clean, $errors] = validate_profile($input, (int) $user['id']);
        if ($errors) {
            $back(['form' => 'info', 'type' => 'error', 'errors' => $errors, 'old' => $input]);
        }
        try {
            db()->prepare('UPDATE users SET full_name = ?, email = ?, phone = ? WHERE id = ?')
                ->execute([$clean['full_name'], $clean['email'], $clean['phone'], $user['id']]);
        } catch (PDOException $ex) {
            if ($dup = duplicate_key_error($ex)) {
                $back(['form' => 'info', 'type' => 'error', 'errors' => [$dup[0] => $dup[1]], 'old' => $input]);
            }
            error_log('[SPP] Profile update failed: ' . $ex->getMessage());
            $back(['form' => 'info', 'type' => 'error', 'errors' => ['_' => 'Something went wrong. Please try again.'], 'old' => $input]);
        }
        security_log(db(), (int) $user['id'], 'profile_updated');
        $back(['form' => 'info', 'type' => 'success', 'msg' => '✅ Your profile has been updated.']);
    }

    if ($action === 'recovery') {
        try {
            if (!security_attempt(db(), 'profile-reauth', $user['user_id'], 8, 80)) {
                $back(['form' => 'recovery', 'type' => 'error', 'msg' => 'Too many attempts. Please try again later.']);
            }
            $code = security_generate_recovery(db(), (int) $user['id'], post_raw('recovery_password'));
            if (!$code) $back(['form' => 'recovery', 'type' => 'error', 'msg' => 'Current password is incorrect.']);
            security_clear_attempt(db(), 'profile-reauth', $user['user_id']);
            $back(['form' => 'recovery', 'type' => 'success', 'msg' => 'Recovery code created. Save it privately now; it will not be shown again.', 'recovery_code' => $code]);
        } catch (Throwable $ex) {
            $back(['form' => 'recovery', 'type' => 'error', 'msg' => 'Recovery code could not be created. Please try again.']);
        }
    }

    if ($action === 'password') {
        try {
            if (!security_attempt(db(), 'profile-reauth', $user['user_id'], 8, 80)) {
                $back(['form' => 'password', 'type' => 'error', 'msg' => 'Too many attempts. Please try again later.']);
            }
        } catch (Throwable $ex) {
            $back(['form' => 'password', 'type' => 'error', 'msg' => 'Password change is temporarily unavailable.']);
        }
        $current = post_raw('current_password');
        $new = post_raw('new_password');
        $confirm = post_raw('confirm_password');
        $errors = [];

        $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([$user['id']]);
        $hash = (string) $st->fetchColumn();

        if ($current === '' || strlen($current) > 72 || str_contains($current, "\0") || !password_verify($current, $hash)) {
            $errors['current_password'] = 'Your current password is incorrect.';
        }
        if ($problem = password_problem($new)) {
            $errors['new_password'] = $problem;
        } elseif ($new === $current) {
            $errors['new_password'] = 'Your new password must be different from the current one.';
        } elseif ($new !== $confirm) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }
        if ($errors) {
            $back(['form' => 'password', 'type' => 'error', 'errors' => $errors]);
        }

        $pdo = db();
        try {
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            security_schema($pdo);
            $pdo->beginTransaction();
            $st = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?');
            $st->execute([$newHash, $user['id'], $hash]);
            if ($st->rowCount() !== 1) throw new RuntimeException('Password changed concurrently');
            // A new password revokes old sessions and recovery codes.
            $pdo->prepare('DELETE FROM spp_recovery_codes WHERE user_id = ?')->execute([$user['id']]);
            $pdo->commit();
            $_SESSION['credential_stamp'] = hash('sha256', $newHash);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            security_log($pdo, (int) $user['id'], 'password_changed');
            $back(['form' => 'password', 'type' => 'success', 'msg' => '✅ Password changed. Other sessions and old recovery codes have been revoked.']);
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $back(['form' => 'password', 'type' => 'error', 'msg' => 'Password could not be changed. Please retry.']);
        }
    }

    redirect('profile.php');
}

// ------------------------------------------------------------ render
$flash = flash_get();
$flashForm = $flash['form'] ?? '';
$errors = $flash['errors'] ?? [];
$infoErrors = $flashForm === 'info' ? $errors : [];
$pwErrors = $flashForm === 'password' ? $errors : [];
$val = $flashForm === 'info' && isset($flash['old'])
    ? $flash['old']
    : ['full_name' => $user['full_name'], 'email' => $user['email'], 'phone' => $user['phone']];

function inv(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' class="invalid"' : '';
}
function field_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? '<div class="field-error">' . e($errors[$field]) . '</div>' : '';
}
function flash_alert(array $flash, string $form): string
{
    if (($flash['form'] ?? '') !== $form) {
        return '';
    }
    if (($flash['type'] ?? '') === 'success') {
        return '<div class="alert alert-success">' . e($flash['msg']) . '</div>';
    }
    if (!empty($flash['msg'])) {
        return '<div class="alert alert-error">' . e($flash['msg']) . '</div>';
    }
    if (!empty($flash['errors']['_'])) {
        return '<div class="alert alert-error">⚠️ ' . e($flash['errors']['_']) . '</div>';
    }
    return '<div class="alert alert-error">⚠️ Please fix the highlighted fields.</div>';
}

$idLine = $user['role'] === 'student' ? 'Matric: ' . $user['user_id'] : $user['user_id'];
$memberSince = date('M Y', strtotime((string) $user['created_at']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>Edit Profile · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
</head>
<body>
<div class="mobile-bar">
  <span class="mb-title">🎓 <?= e($user['full_name']) ?></span>
  <span class="mb-nav"><a class="mb-btn" href="<?= e($home) ?>" title="Back to dashboard">🏠</a><a class="mb-btn" href="my_profile.php" title="My Profile" aria-label="My Profile">👤</a></span>
  <form method="post" action="logout.php" style="display:contents"><?= csrf_field() ?><button type="submit" class="mb-btn mb-out" title="Logout">🚪</button></form>
</div>

<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar">
    <div class="sidebar-logo"><span style="font-size:1.6rem">🎓</span><span class="logo-text">Student Performance Prediction</span></div>
    <div class="sidebar-user">
      <div class="user-name"><?= e($user['full_name']) ?></div>
      <div class="user-role"><?= e($idLine) ?></div>
      <span class="user-badge"><?= e(SPP_ROLE_BADGE[$user['role']]) ?></span>
    </div>
    <div class="nav-label">Navigation</div>
    <div id="nav-menu">
      <a class="nav-item" href="<?= e($home) ?>"><span class="nav-icon">🏠</span>Back to Dashboard</a>
    </div>
    <div class="nav-label" style="margin-top:1rem">Account</div>
    <a class="nav-item" href="my_profile.php"><span class="nav-icon">👤</span>My Profile</a>
    <a class="nav-item active" href="profile.php" aria-current="page"><span class="nav-icon">✏️</span>Edit Profile</a>
    <div class="sidebar-stats">
      <div class="stat-pill"><span>Member since</span><span><?= e($memberSince) ?></span></div>
      <form method="post" action="logout.php" style="margin-top:0.75rem"><?= csrf_field() ?>
        <button type="submit" class="btn btn-danger btn-w100 btn-sm">🚪 Logout</button>
      </form>
    </div>
  </nav>

  <main class="main-content">
    <div class="view active">
      <div class="page-header">
        <h1>👤 Edit Profile</h1>
        <p>Keep your contact details up to date and change your password.</p>
      </div>

      <div class="grid-2">
        <!-- PROFILE INFO -->
        <form class="card" method="post" action="profile.php" novalidate>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="info" />
          <div class="card-title">📇 Profile Information</div>
          <?= flash_alert($flash, 'info') ?>

          <div class="form-row">
            <div>
              <label for="p-role">Role</label>
              <input type="text" id="p-role" value="<?= e(SPP_ROLE_BADGE[$user['role']]) ?>" readonly tabindex="-1" />
            </div>
            <div>
              <label for="p-uid"><?= e($idLabel) ?></label>
              <input type="text" id="p-uid" value="<?= e($user['user_id']) ?>" readonly tabindex="-1" />
            </div>
          </div>

          <label for="p-name">Full Name</label>
          <input type="text" id="p-name" name="full_name"<?= inv($infoErrors, 'full_name') ?> value="<?= e($val['full_name']) ?>" maxlength="100" autocomplete="name" required />
          <?= field_error($infoErrors, 'full_name') ?>

          <div class="form-row">
            <div>
              <label for="p-email">Email</label>
              <input type="email" id="p-email" name="email"<?= inv($infoErrors, 'email') ?> value="<?= e($val['email']) ?>" maxlength="254" autocomplete="email" required />
              <?= field_error($infoErrors, 'email') ?>
            </div>
            <div>
              <label for="p-phone">Phone Number</label>
              <input type="tel" id="p-phone" name="phone"<?= inv($infoErrors, 'phone') ?> value="<?= e($val['phone']) ?>" maxlength="20" autocomplete="tel" required />
              <?= field_error($infoErrors, 'phone') ?>
            </div>
          </div>

          <p class="form-hint">Your <?= e($idLabel) ?> and role identify your account and can't be changed here.</p>
          <button type="submit" class="btn btn-primary">💾 Save Changes</button>
        </form>

        <!-- CHANGE PASSWORD -->
        <form class="card" id="change-password" method="post" action="profile.php" novalidate>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="password" />
          <div class="card-title">🔒 Change Password</div>
          <?= flash_alert($flash, 'password') ?>

          <label for="p-cur">Current Password</label>
          <input type="password" id="p-cur" name="current_password"<?= inv($pwErrors, 'current_password') ?> autocomplete="current-password" placeholder="Enter current password" required />
          <?= field_error($pwErrors, 'current_password') ?>

          <label for="p-new">New Password</label>
          <input type="password" id="p-new" name="new_password"<?= inv($pwErrors, 'new_password') ?> autocomplete="new-password" placeholder="At least 12 characters" required />
          <?= field_error($pwErrors, 'new_password') ?>
          <p class="form-hint">At least 12 characters, including one lowercase letter, one capital letter, one number and one special character.</p>

          <label for="p-conf">Confirm New Password</label>
          <input type="password" id="p-conf" name="confirm_password"<?= inv($pwErrors, 'confirm_password') ?> autocomplete="new-password" placeholder="Re-enter new password" required />
          <?= field_error($pwErrors, 'confirm_password') ?>

          <button type="submit" class="btn btn-primary">🔑 Update Password</button>
        </form>
      </div>
      <form class="card" id="recovery-code" method="post" action="profile.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="recovery" />
        <div class="card-title">🔑 Account Recovery Code</div>
        <?= flash_alert($flash, 'recovery') ?>
        <?php if ($flashForm === 'recovery' && !empty($flash['recovery_code'])): ?>
          <label for="saved-recovery">Save this one-time code in a secure place.</label>
          <input id="saved-recovery" type="text" readonly value="<?= e($flash['recovery_code']) ?>" autocomplete="off" />
        <?php endif; ?>
        <p class="form-hint" style="margin:0 0 1rem">Generate a recovery code before you forget your password. It expires after 180 days; a new code replaces the old one. Never share it.</p>
        <label for="p-recovery-pass">Current Password</label>
        <input id="p-recovery-pass" type="password" name="recovery_password" autocomplete="current-password" required />
        <button type="submit" class="btn btn-primary">Generate Recovery Code</button>
      </form>
      <section class="card">
        <div class="card-title">🛡️ Recent Account Activity</div>
        <?php
        $events = null;
        try { $events = security_events(db(), (int) $user['id']); } catch (Throwable $ex) {}
        $eventLabels = [
            'login_success' => 'Signed in', 'login_failed' => 'Unsuccessful sign-in',
            'logout' => 'Signed out', 'password_changed' => 'Password changed',
            'profile_updated' => 'Profile updated', 'recovery_created' => 'Recovery code created',
            'password_recovered' => 'Password recovered', 'account_created' => 'Account created',
            'staff_invitation_created' => 'Staff invitation created', 'staff_invitation_revoked' => 'Staff invitation revoked',
        ];
        ?>
        <?php if ($events === null): ?>
          <p class="form-hint">Activity is temporarily unavailable.</p>
        <?php elseif (!$events): ?>
          <p class="form-hint">No recent account activity.</p>
        <?php else: ?>
          <div class="table-wrap"><table>
            <thead><tr><th>Activity</th><th>Date and time (server)</th></tr></thead>
            <tbody>
            <?php foreach ($events as $ev): ?>
              <tr><td><?= e($eventLabels[$ev['event']] ?? 'Account activity') ?></td><td><?= e($ev['created_at']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </section>
    </div>
  </main>
</div>
</body>
</html>
