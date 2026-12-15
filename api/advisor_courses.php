<?php
/** Advisor-only creation of unassigned subjects in the shared catalogue. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
api_boot(['advisor']);

if (!is_post()) {
    api_error('Method not allowed.', 405);
}
$b = api_body();
if (($b['action'] ?? '') !== 'create') {
    api_error('Unknown action.', 400);
}
if (!is_string($b['code'] ?? null) || !is_string($b['name'] ?? null)) {
    api_error('Please enter a course code and name.', 422);
}
$code = strtoupper(trim($b['code']));
$name = preg_replace('/\s+/u', ' ', trim($b['name'])) ?? '';
if (!rec_course_code_ok($code)) {
    api_error('Course code must be 2-20 characters, e.g. BAXI2223.', 422, ['code' => 'Invalid course code.']);
}
if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
    api_error('Please enter the course name (2-150 characters).', 422, ['name' => 'Invalid course name.']);
}
$name = mb_strtoupper($name);
if (mb_strlen($name) > 150) {
    api_error('Course name is too long.', 422);
}
$pdo = db();
// Code is not globally unique: existing courses can have multiple lecturer-specific rows.
// Serialize new catalogue creation per database and code, not existing class creation.
$lock = 'spp_course_' . substr(hash('sha256', $pdo->query('SELECT DATABASE()')->fetchColumn() . ':' . $code), 0, 48);
$st = $pdo->prepare('SELECT GET_LOCK(?, 5)');
$st->execute([$lock]);
if ((int) $st->fetchColumn() !== 1) {
    api_error('The catalogue is busy. Please try again.', 503);
}
try {
    $st = $pdo->prepare('SELECT id FROM courses WHERE code = ? LIMIT 1');
    $st->execute([$code]);
    $exists = $st->fetchColumn() !== false;
    if (!$exists) {
        $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)')->execute([$code, $name]);
    }
} finally {
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}
if ($exists) {
    api_error('That course code is already in the catalogue.', 409);
}
api_out(['ok' => true, 'message' => "$code has been added to the course catalogue. Lecturers can now add it to their courses."], 201);
