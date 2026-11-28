<?php
/**
 * POST (lecturer, multipart) import marks from a CSV for ONE course the lecturer teaches.
 * Fields: file, courseId, semester?, withFinal? ("1" = also store Final_Score)
 * Only students who enrolled in that course for the semester are updated.
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
if (!is_post()) {
    api_error('POST required.', 405);
}
set_time_limit(180);

$f = $_FILES['file'] ?? null;
if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
    api_error('Please choose a CSV file to upload.', 422);
}
if ($f['size'] > 8 * 1024 * 1024) {
    api_error('The file is larger than 8 MB.', 422);
}
$courseId = (int) ($_POST['courseId'] ?? 0);
if ($courseId <= 0 || !rec_lecturer_teaches((int) $user['id'], $courseId)) {
    api_error('Choose one of the courses you teach.', 422);
}
$result = rec_import_csv($user, $f['tmp_name'], [
    'courseId' => $courseId, 'semester' => trim((string) ($_POST['semester'] ?? '')) ?: ($GLOBALS['SPP_CONFIG']['default_semester'] ?? 'Current'),
    'withFinal' => ($_POST['withFinal'] ?? '') === '1', 'maxRows' => 10000,
]);
api_out(['ok' => true] + $result);
