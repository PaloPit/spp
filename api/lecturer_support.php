<?php
/** Lecturer-only, read-only subject risk overview. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';

$user = api_boot(['lecturer']);
$uid = (int) $user['id'];
$semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? 'Current');
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') api_error('Method not allowed.', 405);
if (isset($_GET['history'])) api_error('This action is no longer available.', 410);

// Allow previous semesters to be viewed for the lecturer's own classes.
$currentSemester = $semester;
$st = $pdo->prepare(
    'SELECT DISTINCT e.semester FROM enrollments e
     JOIN course_lecturers cl ON cl.course_id = e.course_id
     WHERE cl.lecturer_id = ? ORDER BY e.semester DESC'
);
$st->execute([$uid]);
$semesters = array_values(array_unique(array_merge([$currentSemester], $st->fetchAll(PDO::FETCH_COLUMN))));
$requestedSemester = is_string($_GET['semester'] ?? null) ? $_GET['semester'] : '';
if (in_array($requestedSemester, $semesters, true)) $semester = $requestedSemester;
$isCurrentSemester = $semester === $currentSemester;

// Use the current saved prediction for each enrollment.
$st = $pdo->prepare(
    'SELECT e.id enrollment_id, e.student_record_id, e.course_id, sr.matric_no, sr.full_name, sr.department, adv.full_name advisor_name,
            c.code, c.name course_name, e.attendance_pct,
            e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score, e.projects_score,
            prediction.risk_level, prediction.predicted_total, prediction.predicted_grade
     FROM enrollments e
     JOIN course_lecturers cl ON cl.course_id = e.course_id AND cl.lecturer_id = ?
     JOIN student_records sr ON sr.id = e.student_record_id
     LEFT JOIN users adv ON adv.id = sr.advisor_id AND adv.role = \'advisor\'
     JOIN courses c ON c.id = e.course_id
     LEFT JOIN predictions prediction ON prediction.id = (
         SELECT p.id FROM predictions p WHERE p.enrollment_id = e.id AND p.is_current = 1 ORDER BY p.id DESC LIMIT 1
     )
     WHERE e.semester = ?
     ORDER BY sr.full_name, c.code, e.id'
);
$st->execute([$uid, $semester]);
$fields = [
    'midterm_score' => 'Midterm', 'assignments_avg' => 'Assignments',
    'quizzes_avg' => 'Quizzes', 'participation_score' => 'Participation', 'projects_score' => 'Projects',
];
$highStudents = [];
$pendingMarks = 0;
$rows = [];
foreach ($st as $r) {
    $missing = [];
    $lowest = null;
    $lowestName = '';
    foreach ($fields as $key => $label) {
        if ($r[$key] === null) { $missing[] = $label; continue; }
        $value = (float) $r[$key];
        if ($lowest === null || $value < $lowest) { $lowest = $value; $lowestName = $label; }
    }
    $pending = count($missing) > 0;
    if ($pending) $pendingMarks++;
    // Incomplete coursework does not receive an actionable risk label from stale predictions.
    $risk = $pending ? null : $r['risk_level'];
    $predicted = $pending || $r['predicted_total'] === null ? null : (float) $r['predicted_total'];
    $sid = (int) $r['student_record_id'];
    if ($risk === 'High Risk') $highStudents[$sid] = true;
    $issue = $pending ? 'Missing: ' . implode(', ', $missing)
        : ($risk === 'High Risk' || $risk === 'Medium Risk'
            ? ($lowestName ? 'Lowest assessment: ' . $lowestName . ' (' . round($lowest, 1) . '%)' : 'Review coursework')
            : ($predicted === null ? 'Prediction not available yet' : 'On track'));
    $rows[] = [
        'enrollmentId' => (int) $r['enrollment_id'], 'courseId' => (int) $r['course_id'],
        'matric' => $r['matric_no'], 'name' => $r['full_name'],
        'department' => $r['department'], 'advisorName' => $r['advisor_name'],
        'attendance' => $r['attendance_pct'] === null ? null : (float) $r['attendance_pct'],
        'predictedTotal' => $predicted, 'predictedGrade' => $predicted === null ? null : $r['predicted_grade'],
        'code' => $r['code'], 'courseName' => $r['course_name'],
        'canEdit' => $isCurrentSemester,
        'risk' => $risk, 'issue' => $issue, 'pendingMarks' => $pending,
    ];
}

$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'all';
$q = is_string($_GET['q'] ?? null) ? mb_strtolower(mb_substr(trim($_GET['q']), 0, 100)) : '';
$filtered = array_values(array_filter($rows, static function (array $r) use ($filter, $q): bool {
    $match = match ($filter) {
        'high' => $r['risk'] === 'High Risk',
        'medium' => $r['risk'] === 'Medium Risk',
        'low' => $r['risk'] === 'Low Risk',
        'missing' => $r['pendingMarks'],
        'all' => true,
        default => true,
    };
    return $match && ($q === '' || str_contains(mb_strtolower($r['name'] . ' ' . $r['matric'] . ' ' . $r['code'] . ' ' . $r['courseName'] . ' ' . ($r['department'] ?? '') . ' ' . ($r['advisorName'] ?? '')), $q));
}));
$priority = static fn(array $r): int => $r['risk'] === 'High Risk' ? 0
    : ($r['pendingMarks'] ? 1 : ($r['risk'] === 'Medium Risk' ? 2 : 3));
usort($filtered, static fn(array $a, array $b): int => $priority($a) <=> $priority($b)
    ?: strcasecmp($a['name'], $b['name']) ?: strcmp($a['code'], $b['code']));
$limit = 20;
$offset = max(0, (int) (is_scalar($_GET['offset'] ?? null) ? $_GET['offset'] : 0));
$total = count($filtered);
$offset = intdiv($offset, $limit) * $limit;
$offset = min($offset, $total ? intdiv($total - 1, $limit) * $limit : 0);
api_out([
    'ok' => true, 'semester' => $semester, 'currentSemester' => $currentSemester, 'semesters' => $semesters,
    'summary' => [
        'highRiskStudents' => count($highStudents),
        'pendingMarks' => $pendingMarks,
    ],
    'rows' => array_slice($filtered, $offset, $limit), 'total' => $total,
    'offset' => $offset, 'limit' => $limit,
]);
