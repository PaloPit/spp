<?php
/** Logout (POST + CSRF token, so another site can't log people out with a link/image). */
require __DIR__ . '/includes/bootstrap.php';

if (is_post() && csrf_valid()) {
    logout_user();
}
redirect('index.php');
