<?php
/** POST (lecturer) take a student's marks out of one enrollment in a course the lecturer teaches (back to "awaiting marks"). JSON: { enrollmentId } */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
if (!is_post()) {
    api_error('POST required.', 405);
}
$b = api_body();
rec_clear_marks($user, (int) ($b['enrollmentId'] ?? 0));
api_out(['ok' => true]);
