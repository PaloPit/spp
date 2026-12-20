<?php
/** Pre-generated, single-use recovery code; no email service or public reset tokens. */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';
no_cache_headers();
header('Referrer-Policy: no-referrer');
if (current_user()) redirect('profile.php#recovery-code');
$error = '';
if (is_post()) {
    $id = post('user_id');
    $code = post('code');
    $pw = post_raw('password');
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($problem = password_problem($pw)) {
        $error = $problem;
    } elseif ($pw !== post_raw('confirm_password')) {
        $error = 'Passwords do not match.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $id) || !preg_match('/^[a-fA-F0-9 -]{48,64}$/D', $code)) {
        $error = 'Invalid or expired recovery code.';
    } else {
        try {
            if (!security_attempt(db(), 'recovery', $id, 5, 30)) {
                $error = 'Too many recovery attempts. Please try again later.';
            } elseif (security_recover(db(), $id, $code, $pw)) {
                security_clear_attempt(db(), 'login', $id);
                flash_set(['mode' => 'login', 'success' => 'Password reset successfully. Please sign in with your new password.']);
                redirect('index.php');
            } else {
                $error = 'Invalid or expired recovery code.';
            }
        } catch (Throwable $ex) {
            $error = 'Account recovery is temporarily unavailable.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="referrer" content="no-referrer">
  <title>Recover Account · Student Performance Prediction</title>
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>">
</head>
<body>
<div id="auth-page" class="page">
  <div class="auth-box">
    <div class="auth-logo"><span class="logo-icon">🔑</span><h1>Recover Account</h1><p>Use the recovery code saved in your profile.</p></div>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="recover.php">
      <?= csrf_field() ?>
      <label for="rec-id">Matric / Staff ID</label>
      <input id="rec-id" type="text" name="user_id" autocomplete="username" maxlength="50" required>
      <label for="rec-code">Recovery Code</label>
      <input id="rec-code" type="password" name="code" autocomplete="off" maxlength="64" required>
      <label for="rec-pass">New Password</label>
      <input id="rec-pass" type="password" name="password" autocomplete="new-password" minlength="12" placeholder="At least 12 characters" required>
      <p class="form-hint">At least 12 characters, including one lowercase letter, one capital letter, one number and one special character.</p>
      <label for="rec-confirm">Confirm New Password</label>
      <input id="rec-confirm" type="password" name="confirm_password" autocomplete="new-password" required>
      <button class="btn btn-primary btn-w100" type="submit">Reset Password</button>
    </form>
    <p class="form-hint mt-4">No recovery code? Contact the system owner for identity verification. Do not send your password.</p>
    <a href="index.php" class="btn btn-ghost btn-w100">Back to Sign In</a>
  </div>
</div>
</body>
</html>
