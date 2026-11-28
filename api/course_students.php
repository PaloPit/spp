<?php
/**
 * GET ?courseId=N  (lecturer) the students enrolled in one of the lecturer's courses, for the "Add marks" dropdown.
 * Each row carries the marks already entered (if any) so the form can be pre-filled for editing.
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
$courseId = (int) ($_GET['courseId'] ?? 0);
if ($courseId <= 0 || !rec_lecturer_teaches((int) $user['id'], $courseId)) {
    api_error('Choose one of the courses you teach.', 403);
}
$st = db()->prepare(
    "SELECT e.id enrollment_id, e.semester, e.attendance_pct, e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score,
            e.projects_score, e.final_score, sr.matric_no, sr.full_name, sr.study_hours_per_week, sr.stress_level, sr.sleep_hours,
            adv.user_id advisor_user_id, p.risk_level
     FROM enrollments e JOIN student_records sr ON sr.id = e.student_record_id
     LEFT JOIN users adv ON adv.id = sr.advisor_id
     LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
     WHERE e.course_id = ? ORDER BY (e.midterm_score IS NULL) DESC, sr.matric_no LIMIT 2000"
);
$st->execute([$courseId]);
$students = [];
foreach ($st->fetchAll() as $r) {
    $has = $r['midterm_score'] !== null;
    $n = fn($v) => $v !== null ? (float) $v : null;
    $students[] = [
        'enrollmentId' => (int) $r['enrollment_id'], 'matric' => $r['matric_no'], 'name' => $r['full_name'], 'semester' => $r['semester'],
        'hasMarks' => $has, 'risk' => $r['risk_level'], 'advisorId' => $r['advisor_user_id'],
        'attendance' => $n($r['attendance_pct']), 'final' => $n($r['final_score']),
        'studyHours' => $n($r['study_hours_per_week']), 'stress' => $r['stress_level'] !== null ? (int) $r['stress_level'] : null, 'sleep' => $n($r['sleep_hours']),
        'scores' => $has ? ['midterm' => (float) $r['midterm_score'], 'assignments' => (float) $r['assignments_avg'], 'quizzes' => (float) $r['quizzes_avg'],
                            'participation' => (float) $r['participation_score'], 'projects' => (float) $r['projects_score']] : null,
    ];
}
api_out(['ok' => true, 'students' => $students]);
