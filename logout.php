<?php
/** Logout (POST + CSRF token, so another site can't log people out with a link/image). */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/security.php';

if (is_post() && csrf_valid()) {
    $u = current_user();
    if ($u) security_log(db(), (int) $u['id'], 'logout');
    logout_user();
}
redirect('index.php');
