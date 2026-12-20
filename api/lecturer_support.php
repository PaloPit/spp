<?php
/** Lecturer-only academic support and append-only follow-up history. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';

$user = api_boot(['lecturer']);
$uid = (int) $user['id'];
$semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? 'Current');
$pdo = db();

const SUPPORT_ACTIONS = [
    'consultation' => 'Consultation',
    'exercises' => 'Additional exercises',
    'revision' => 'Revision materials',
    'advisor' => 'Refer to academic advisor',
    'other' => 'Other academic support',
];
const SUPPORT_STATUSES = [
    'pending' => 'Pending',
    'in_progress' => 'In progress',
    'followed_up' => 'Followed up',
];

// Database directory is excluded from FTP deployment, so keep this additive DDL here.
// Skip the DDL on normal requests, including databases provisioned by the system owner.
try {
    $pdo->query('SELECT 1 FROM spp_lecturer_followups LIMIT 1');
} catch (PDOException $ex) {
    if ((int) ($ex->errorInfo[1] ?? 0) !== 1146) throw $ex;
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_lecturer_followups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    lecturer_id BIGINT UNSIGNED NOT NULL,
    action_type VARCHAR(30) NOT NULL,
    status ENUM('pending','in_progress','followed_up') NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_spp_followup_enrollment (enrollment_id, lecturer_id, id),
    CONSTRAINT fk_spp_followup_enrollment FOREIGN KEY (enrollment_id)
        REFERENCES enrollments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function support_id($value): int
{
    return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]*$/D', (string) $value)
        ? (int) $value : 0;
}

if (is_post()) {
    $b = api_body();
    if (($b['action'] ?? '') !== 'save') api_error('Unknown action.', 400);
    $id = support_id($b['enrollmentId'] ?? null);
    $action = is_string($b['actionType'] ?? null) ? $b['actionType'] : '';
    $status = is_string($b['status'] ?? null) ? $b['status'] : '';
    $note = is_string($b['note'] ?? null) ? trim($b['note']) : '';
    $errors = [];
    if (!$id) $errors['enrollmentId'] = 'Choose a student and subject.';
    if (!isset(SUPPORT_ACTIONS[$action])) $errors['actionType'] = 'Choose a support action.';
    if (!isset(SUPPORT_STATUSES[$status])) $errors['status'] = 'Choose a follow-up status.';
    if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note, 'UTF-8') > 500) {
        $errors['note'] = 'Keep your academic note to 500 characters or fewer.';
    }
    if ($errors) api_error('Please correct the highlighted fields.', 422, $errors);

    // Authorize the exact enrollment during the INSERT. Never trust a browser-supplied lecturer ID.
    $st = $pdo->prepare(
        'INSERT INTO spp_lecturer_followups (enrollment_id, lecturer_id, action_type, status, note)
         SELECT e.id, cl.lecturer_id, ?, ?, ?
         FROM enrollments e
         JOIN course_lecturers cl ON cl.course_id = e.course_id
         WHERE e.id = ? AND cl.lecturer_id = ? AND e.semester = ?'
    );
    $st->execute([$action, $status, $note, $id, $uid, $semester]);
    if ($st->rowCount() !== 1) api_error('That enrollment is not in your current teaching classes.', 404);
    api_out(['ok' => true, 'message' => 'Academic follow-up saved.'], 201);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') api_error('Method not allowed.', 405);

if (isset($_GET['history'])) {
    $id = support_id($_GET['history']);
    $st = $pdo->prepare(
        'SELECT e.id FROM enrollments e JOIN course_lecturers cl ON cl.course_id = e.course_id
         WHERE e.id = ? AND cl.lecturer_id = ?'
    );
    $st->execute([$id, $uid]);
    if (!$st->fetchColumn()) api_error('That enrollment is not in your teaching classes.', 404);
    $st = $pdo->prepare(
        'SELECT f.action_type, f.status, f.note, f.created_at
         FROM spp_lecturer_followups f
         JOIN enrollments e ON e.id = f.enrollment_id
         JOIN course_lecturers cl ON cl.course_id = e.course_id AND cl.lecturer_id = f.lecturer_id
         WHERE f.enrollment_id = ? AND f.lecturer_id = ?
         ORDER BY f.id DESC LIMIT 30'
    );
    $st->execute([$id, $uid]);
    api_out(['ok' => true, 'history' => $st->fetchAll()]);
}

// Allow previous semesters to be viewed for the lecturer's own classes.
// Saving follow-ups remains restricted to the configured current semester above.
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

// Use saved predictions only, not a fresh model run. Compare the most recent earlier
// prediction for the SAME enrollment and model version; a model replacement is not progress.
$st = $pdo->prepare(
    'SELECT e.id enrollment_id, e.student_record_id, e.course_id, sr.matric_no, sr.full_name, sr.department, adv.full_name advisor_name,
            c.code, c.name course_name, e.attendance_pct,
            e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score, e.projects_score,
            prediction.risk_level, prediction.predicted_total, prediction.predicted_grade,
            previous_prediction.predicted_total previous_total,
            f.action_type, f.status
     FROM enrollments e
     JOIN course_lecturers cl ON cl.course_id = e.course_id AND cl.lecturer_id = ?
     JOIN student_records sr ON sr.id = e.student_record_id
     LEFT JOIN users adv ON adv.id = sr.advisor_id AND adv.role = \'advisor\'
     JOIN courses c ON c.id = e.course_id
     LEFT JOIN predictions prediction ON prediction.id = (
         SELECT p.id FROM predictions p WHERE p.enrollment_id = e.id AND p.is_current = 1 ORDER BY p.id DESC LIMIT 1
     )
     LEFT JOIN predictions previous_prediction ON previous_prediction.id = (
         SELECT p.id FROM predictions p
         WHERE p.enrollment_id = e.id AND p.model_id = prediction.model_id
           AND p.id < prediction.id ORDER BY p.id DESC LIMIT 1
     )
     LEFT JOIN spp_lecturer_followups f ON f.id = (
         SELECT i.id FROM spp_lecturer_followups i
         WHERE i.enrollment_id = e.id AND i.lecturer_id = cl.lecturer_id ORDER BY i.id DESC LIMIT 1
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
$improvingStudents = [];
$comparableStudents = [];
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
    $previous = $r['previous_total'] === null ? null : (float) $r['previous_total'];
    $delta = $predicted !== null && $previous !== null ? round($predicted - $previous, 2) : null;
    $improving = $delta !== null && $delta > 0;
    $sid = (int) $r['student_record_id'];
    if ($risk === 'High Risk') $highStudents[$sid] = true;
    if ($delta !== null) $comparableStudents[$sid] = true;
    if ($improving) $improvingStudents[$sid] = true;
    $status = $r['status'] ?: 'not_started';
    $needsAttention = $pending || $risk === 'High Risk' || $risk === 'Medium Risk' || $predicted === null
        || in_array($status, ['pending', 'in_progress'], true);
    $issue = $pending ? 'Missing: ' . implode(', ', $missing)
        : ($risk === 'High Risk' || $risk === 'Medium Risk'
            ? ($lowestName ? 'Lowest assessment: ' . $lowestName . ' (' . round($lowest, 1) . '%)' : 'Review coursework')
            : ($predicted === null ? 'Prediction not available yet' : ($improving ? 'Predicted mark increased by ' . $delta : 'On track')));
    $rows[] = [
        'enrollmentId' => (int) $r['enrollment_id'], 'courseId' => (int) $r['course_id'],
        'matric' => $r['matric_no'], 'name' => $r['full_name'],
        'department' => $r['department'], 'advisorName' => $r['advisor_name'],
        'attendance' => $r['attendance_pct'] === null ? null : (float) $r['attendance_pct'],
        'predictedTotal' => $predicted, 'predictedGrade' => $predicted === null ? null : $r['predicted_grade'],
        'code' => $r['code'], 'courseName' => $r['course_name'],
        'canEdit' => $isCurrentSemester,
        'risk' => $risk, 'issue' => $issue, 'pendingMarks' => $pending,
        'improving' => $improving, 'predictedChange' => $delta,
        'status' => $status, 'actionType' => $r['action_type'],
        'attention' => $needsAttention,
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
        'improving' => $r['improving'],
        'followups' => $r['status'] !== 'not_started',
        'all' => true,
        default => $r['attention'],
    };
    return $match && ($q === '' || str_contains(mb_strtolower($r['name'] . ' ' . $r['matric'] . ' ' . $r['code'] . ' ' . $r['courseName'] . ' ' . ($r['department'] ?? '') . ' ' . ($r['advisorName'] ?? '')), $q));
}));
$priority = static fn(array $r): int => $r['risk'] === 'High Risk' ? 0
    : ($r['pendingMarks'] ? 1 : ($r['risk'] === 'Medium Risk' ? 2 : 3));
usort($filtered, static fn(array $a, array $b): int => $priority($a) <=> $priority($b)
    ?: strcasecmp($a['name'], $b['name']) ?: strcmp($a['code'], $b['code']));
$limit = 15;
$offset = max(0, (int) (is_scalar($_GET['offset'] ?? null) ? $_GET['offset'] : 0));
$total = count($filtered);
$offset = min($offset, $total ? intdiv($total - 1, $limit) * $limit : 0);
api_out([
    'ok' => true, 'semester' => $semester, 'currentSemester' => $currentSemester, 'semesters' => $semesters,
    'summary' => [
        'highRiskStudents' => count($highStudents),
        'pendingMarks' => $pendingMarks,
        'improvingStudents' => count($improvingStudents),
        'comparableStudents' => count($comparableStudents),
    ],
    'rows' => array_slice($filtered, $offset, $limit), 'total' => $total,
    'offset' => $offset, 'limit' => $limit,
]);
