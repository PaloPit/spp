<?php
require __DIR__ . '/includes/bootstrap.php';

if ($u = current_user()) {
    redirect(SPP_HOME[$u['role']]);
}
no_cache_headers();

$flash   = flash_get();
$mode    = ($flash['mode'] ?? 'login') === 'register' ? 'register' : 'login';
$role    = in_array($flash['role'] ?? '', SPP_ROLES, true) ? $flash['role'] : 'lecturer';
$old     = $flash['old'] ?? [];
$errors  = $flash['errors'] ?? [];
$success = $flash['success'] ?? '';

$placeholders = [
    'lecturer' => ['id' => 'e.g. ST0001', 'name' => 'e.g. Dr. Ahmad'],
    'advisor'  => ['id' => 'e.g. AD0001',  'name' => 'e.g. Dr. Hassan Omar'],
    'student'  => ['id' => 'e.g. '.SPP_STUDENT_ID_EXAMPLE, 'name' => 'e.g. Ali bin Abu'],
];
$ph = $placeholders[$role];
$idLabel = SPP_ID_LABEL[$role];

/** class attribute for an input: red border when that field has an error */
function inv(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' class="invalid"' : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
  <title>Sign in · Student Performance Prediction 🎓</title>
  <meta name="description" content="Intelligent Student Performance Prediction System for lecturers, students and academic advisors." />
</head>
<body>
<div id="auth-page" class="page">
  <div class="auth-box">
    <div class="auth-logo">
      <span class="logo-icon">🎓</span>
      <h1>Student Performance Prediction</h1>
      <p>Intelligent Academic Analytics &amp; Early Warning System</p>
    </div>
    <div class="toggle-row">
      <button type="button" class="toggle-btn <?= $mode === 'login' ? 'active' : '' ?>" id="btn-show-login" data-mode="login">🔐 Login</button>
      <button type="button" class="toggle-btn <?= $mode === 'register' ? 'active' : '' ?>" id="btn-show-register" data-mode="register">📝 Register</button>
    </div>

    <!-- LOGIN -->
    <form id="login-panel" class="<?= $mode === 'login' ? '' : 'hidden' ?>" method="post" action="login.php" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="role" value="<?= e($mode === 'login' ? $role : 'lecturer') ?>" data-role-input />
      <div class="role-tabs">
        <?php foreach (SPP_ROLES as $r): ?>
          <button type="button" class="role-tab <?= $mode === 'login' && $role === $r ? 'active' : '' ?>" data-role="<?= $r ?>"
                  data-id-label="<?= e(SPP_ID_LABEL[$r]) ?>" data-id-ph="<?= e($placeholders[$r]['id']) ?>"
                  data-id-max="<?= $r === 'student' ? 10 : 50 ?>">
            <?= e(SPP_ROLE_BADGE[$r] === '🧑‍💼 Academic Advisor' ? '🧑‍💼 Advisor' : SPP_ROLE_BADGE[$r]) ?>
          </button>
        <?php endforeach; ?>
        <a class="role-tab" href="admin.php" style="text-decoration:none;display:flex;align-items:center;justify-content:center">🛡️ Admin</a>
      </div>
      <?php if ($mode === 'login' && !empty($errors['_'])): ?><div class="alert alert-error"><?= e($errors['_']) ?></div><?php endif; ?>
      <?php if ($mode === 'login' && $success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
      <label for="login-id" data-id-label-target><?= e($mode === 'login' ? $idLabel : SPP_ID_LABEL['lecturer']) ?></label>
      <input type="text" id="login-id" name="user_id" data-id-ph-target autocomplete="username" autocapitalize="off" maxlength="<?= ($mode === 'login' && $role === 'student') ? 10 : 50 ?>"
             placeholder="<?= e($mode === 'login' ? $ph['id'] : $placeholders['lecturer']['id']) ?>"
             value="<?= e($mode === 'login' ? ($old['user_id'] ?? '') : '') ?>" required />
      <label for="login-pass">Password</label>
      <input type="password" id="login-pass" name="password" autocomplete="current-password" placeholder="Enter password" required />
      <button type="submit" class="btn btn-primary btn-w100" data-submit-label="🔐 Sign In as ">🔐 Sign In as <?= e(['lecturer' => 'Lecturer', 'advisor' => 'Advisor', 'student' => 'Student'][$mode === 'login' ? $role : 'lecturer']) ?></button>
      <p class="demo-hint mt-2">Students log in with their Matric Number. New here? Use the Register tab.</p>
    </form>

    <!-- REGISTER -->
    <form id="register-panel" class="<?= $mode === 'register' ? '' : 'hidden' ?>" method="post" action="register.php" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="role" value="<?= e($mode === 'register' ? $role : 'lecturer') ?>" data-role-input />
      <div class="role-tabs">
        <?php foreach (SPP_ROLES as $r): ?>
          <button type="button" class="role-tab <?= $mode === 'register' && $role === $r ? 'active' : '' ?>" data-role="<?= $r ?>"
                  data-id-label="<?= e($r === 'student' ? 'Matric Number' : 'Choose ' . SPP_ID_LABEL[$r]) ?>"
                  data-id-ph="<?= e($placeholders[$r]['id']) ?>" data-name-ph="<?= e($placeholders[$r]['name']) ?>"
                  data-id-max="<?= $r === 'student' ? 10 : 50 ?>" data-id-hint="<?= $r === 'student' ? e('Format: B + faculty code (00-15) + enrolment year (2 digits) + 5-digit number, e.g. ' . SPP_STUDENT_ID_EXAMPLE) : '' ?>">
            <?= e(SPP_ROLE_BADGE[$r] === '🧑‍💼 Academic Advisor' ? '🧑‍💼 Advisor' : SPP_ROLE_BADGE[$r]) ?>
          </button>
        <?php endforeach; ?>
      </div>
      <?php if ($mode === 'register'): foreach ($errors as $msg): ?>
        <div class="alert alert-error">⚠️ <?= e($msg) ?></div>
      <?php endforeach; endif; ?>

      <label for="reg-name">Full Name</label>
      <input type="text" id="reg-name" name="full_name"<?= inv($errors, 'full_name') ?> autocomplete="name" maxlength="100"
             placeholder="<?= e($mode === 'register' ? $ph['name'] : $placeholders['lecturer']['name']) ?>" data-name-ph-target
             value="<?= e($mode === 'register' ? ($old['full_name'] ?? '') : '') ?>" required />

      <label for="reg-id" data-id-label-target><?= e($mode === 'register' ? ($role === 'student' ? 'Matric Number' : 'Choose ' . $idLabel) : 'Choose Lecturer ID') ?></label>
      <input type="text" id="reg-id" name="user_id"<?= inv($errors, 'user_id') ?> autocomplete="off" autocapitalize="off" maxlength="<?= ($mode === 'register' && $role === 'student') ? 10 : 50 ?>" data-id-ph-target
             placeholder="<?= e($mode === 'register' ? $ph['id'] : $placeholders['lecturer']['id']) ?>"
             value="<?= e($mode === 'register' ? ($old['user_id'] ?? '') : '') ?>" required />
      <p class="form-hint" data-id-hint-target style="margin:-0.5rem 0 0.9rem<?= ($mode === 'register' && $role === 'student') ? '' : ';display:none' ?>">Format: B + faculty code (00-15) + enrolment year (2 digits) + 5-digit number, e.g. <?= e(SPP_STUDENT_ID_EXAMPLE) ?></p>

      <label for="reg-email">Email</label>
      <input type="email" id="reg-email" name="email"<?= inv($errors, 'email') ?> autocomplete="email" maxlength="254" placeholder="e.g. ali@example.com"
             value="<?= e($mode === 'register' ? ($old['email'] ?? '') : '') ?>" required />

      <label for="reg-phone">Phone Number</label>
      <input type="tel" id="reg-phone" name="phone"<?= inv($errors, 'phone') ?> autocomplete="tel" maxlength="20" placeholder="e.g. 012-3456789"
             value="<?= e($mode === 'register' ? ($old['phone'] ?? '') : '') ?>" required />

      <label for="reg-pass">Create Password</label>
      <input type="password" id="reg-pass" name="password"<?= inv($errors, 'password') ?> autocomplete="new-password" placeholder="Min 6 characters" required />
      <label for="reg-pass2">Confirm Password</label>
      <input type="password" id="reg-pass2" name="password2"<?= inv($errors, 'password2') ?> autocomplete="new-password" placeholder="Re-enter password" required />

      <button type="submit" class="btn btn-primary btn-w100" data-submit-label="✅ Register as ">✅ Register as <?= e(['lecturer' => 'Lecturer', 'advisor' => 'Advisor', 'student' => 'Student'][$mode === 'register' ? $role : 'lecturer']) ?></button>
    </form>
    <p style="text-align:center;margin-top:1rem"><a href="admin.php">Administrator login</a></p>
  </div>
</div>
<script src="assets/auth.js?v=<?= (int) @filemtime(__DIR__ . '/assets/auth.js') ?>"></script>
</body>
</html>
