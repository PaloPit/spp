<?php
/** GET download the roster with predictions as CSV (lecturers: students in their courses; advisors: their advisees). */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer', 'advisor']);

$where = '1=1';
$args = [];
if ($user['role'] === 'advisor') {
    $where = 'sr.advisor_id = ?';
    $args[] = $user['id'];
} else {   // lecturers: only the courses they teach
    $where = 'e.course_id IN (SELECT course_id FROM course_lecturers WHERE lecturer_id = ?)';
    $args[] = $user['id'];

    $courseId = (int) ($_GET['courseId'] ?? 0);
    if ($courseId > 0) {
        // Do not allow a lecturer to use the export endpoint to read another lecturer's class.
        $check = db()->prepare('SELECT 1 FROM course_lecturers WHERE course_id = ? AND lecturer_id = ?');
        $check->execute([$courseId, $user['id']]);
        if (!$check->fetchColumn()) {
            http_response_code(403);
            exit('You can only export courses that you teach.');
        }
        $where .= ' AND e.course_id = ?';
        $args[] = $courseId;
    }
}
$semester = trim((string) ($_GET['semester'] ?? ''));
if ($semester !== '' && mb_strlen($semester) <= 20) {
    $where .= ' AND e.semester = ?';
    $args[] = $semester;
}
$st = db()->prepare(
    "SELECT sr.matric_no, sr.full_name, sr.department, adv.full_name advisor, c.code, c.name course, (SELECT GROUP_CONCAT(lu.full_name ORDER BY lu.full_name SEPARATOR '; ') FROM course_lecturers cl JOIN users lu ON lu.id = cl.lecturer_id WHERE cl.course_id = c.id) lecturer, e.semester,
            e.attendance_pct, e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score, e.projects_score, e.final_score,
            sr.study_hours_per_week, sr.stress_level, sr.sleep_hours,
            p.risk_level, p.prob_high, p.prob_medium, p.prob_low, p.predicted_total, p.predicted_grade
     FROM student_records sr
     JOIN enrollments e ON e.student_record_id = sr.id
     JOIN courses c ON c.id = e.course_id
     LEFT JOIN users adv ON adv.id = sr.advisor_id
     LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
     WHERE $where ORDER BY sr.matric_no, c.code"
);
$st->execute($args);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="student_risk_' . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");
$head = ['Matric_No', 'Name', 'Department', 'Advisor', 'Course_Code', 'Course', 'Lecturer', 'Semester', 'Attendance (%)', 'Midterm_Score',
         'Assignments_Avg', 'Quizzes_Avg', 'Participation_Score', 'Projects_Score', 'Final_Score', 'Study_Hours_per_Week',
         'Stress_Level', 'Sleep_Hours', 'Predicted_Risk', 'P_High', 'P_Medium', 'P_Low', 'Predicted_Total', 'Predicted_Grade'];
fputcsv($out, $head, ',', '"', '');
while ($r = $st->fetch(PDO::FETCH_NUM)) {
    // guard against spreadsheet formula injection in text cells
    foreach ($r as $i => $v) {
        if (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
            $r[$i] = "'" . $v;
        }
    }
    fputcsv($out, $r, ',', '"', '');
}
fclose($out);
