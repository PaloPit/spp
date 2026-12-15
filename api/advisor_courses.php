<?php
/** Advisor-only creation of shared catalogue subjects, without assigning a lecturer. */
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
    api_error('Course code must be 2-20 characters, e.g. BAXI2223.', 422);
}
if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
    api_error('Please enter the course name (2-150 characters).', 422);
}

$pdo = db();
// Serialize catalogue creation because multiple lecturer-specific rows may share a code.
// A unique constraint on courses.code would break the existing class-offering design.
$lock = 'spp:catalogue:' . sha1((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
$st = $pdo->prepare('SELECT GET_LOCK(?, 5)');
$st->execute([$lock]);
if ((int) $st->fetchColumn() !== 1) {
    api_error('The catalogue is busy. Please try again.', 503);
}
try {
    $st = $pdo->prepare('SELECT name FROM courses WHERE code = ? ORDER BY id LIMIT 1');
    $st->execute([$code]);
    $existing = $st->fetchColumn();
    if ($existing === false) {
        $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)')->execute([$code, mb_strtoupper($name)]);
    }
} finally {
    $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $st->execute([$lock]);
}
if ($existing !== false) {
    api_error('That course code already exists in the catalogue.', 409);
}
api_out(['ok' => true, 'message' => $code . ' has been added to the course catalogue.'], 201);
