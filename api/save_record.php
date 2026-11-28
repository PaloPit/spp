<?php
/**
 * POST (lecturer) enter or update a student's marks for ONE enrollment; the model predicts straight away.
 * The lecturer must teach the course, and the student must have enrolled in it (see api/course_students.php).
 * JSON: { enrollmentId, advisorId?, studyHours?, stress?, sleep?, attendance?, scores:{midterm,assignments,quizzes,participation,projects}, final? }
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
if (!is_post()) {
    api_error('POST required.', 405);
}
$body = api_body();
$enrollmentId = (int) ($body['enrollmentId'] ?? 0);
if ($enrollmentId <= 0) {
    api_error('Please choose a course and a student first.', 422, ['enrollmentId' => 'Choose a student.']);
}
[$clean, $errors] = rec_validate_marks($body);
if ($errors) {
    api_error('Please fix the highlighted fields.', 422, $errors);
}
$matric = rec_set_marks($user, $enrollmentId, $clean);
$st = db()->prepare('SELECT id FROM student_records WHERE matric_no = ?');
$st->execute([$matric]);
$rows = rec_build([(int) $st->fetchColumn()], true, (int) $user['id']);
api_out(['ok' => true, 'record' => $rows[0] ?? null, 'enrollmentId' => $enrollmentId]);
