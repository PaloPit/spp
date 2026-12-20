<?php
/**
 * Student records, course marks, predictions and notes (MySQL) - used by api/*.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/ml.php';

const REC_RISK_RANK = ['Low Risk' => 1, 'Medium Risk' => 2, 'High Risk' => 3];
const REC_SCORE_FIELDS = ['midterm', 'assignments', 'quizzes', 'participation', 'projects'];
const REC_SCORE_COLUMNS = [
    'midterm' => 'midterm_score', 'assignments' => 'assignments_avg', 'quizzes' => 'quizzes_avg',
    'participation' => 'participation_score', 'projects' => 'projects_score',
];
const REC_SCORE_LABELS = [
    'midterm' => 'Midterm', 'assignments' => 'Assignments', 'quizzes' => 'Quizzes',
    'participation' => 'Participation', 'projects' => 'Projects',
];

// ============================================================ validation
function rec_num($v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    return is_numeric($v) ? (float) $v : null;
}

final class RecException extends RuntimeException
{
}

/**
 * Validate the marks a lecturer enters for one enrollment (Add Marks form, CSV rows).
 * The student and course are NOT part of this payload: they come from the enrollment the lecturer picked.
 * @return array{0:array,1:array} [clean, errors(field => message)]
 */
function rec_validate_marks(array $in): array
{
    $e = [];
    $c = [];

    $c['advisorId'] = trim((string) ($in['advisorId'] ?? ''));
    $c['advisorDbId'] = null;
    if ($c['advisorId'] !== '') {
        $st = db()->prepare("SELECT id FROM users WHERE user_id = ? AND role = 'advisor'");
        $st->execute([$c['advisorId']]);
        $c['advisorDbId'] = $st->fetchColumn() ?: null;
        if (!$c['advisorDbId']) {
            $e['advisorId'] = 'That academic advisor does not exist.';
        }
    }

    // optional student-level context (not used by the model)
    foreach (['studyHours' => [0, 168, 'Study hours'], 'stress' => [1, 10, 'Stress level'], 'sleep' => [0, 24, 'Sleep hours']] as $k => [$lo, $hi, $label]) {
        $v = rec_num($in[$k] ?? null);
        if (($in[$k] ?? '') !== '' && ($in[$k] ?? null) !== null && ($v === null || $v < $lo || $v > $hi)) {
            $e[$k] = "$label must be between $lo and $hi.";
        }
        $c[$k] = $v;
    }
    if ($c['stress'] !== null) {
        $c['stress'] = (int) round($c['stress']);
    }

    $scores = is_array($in['scores'] ?? null) ? $in['scores'] : [];
    $c['scores'] = [];
    foreach (REC_SCORE_FIELDS as $k) {
        $v = rec_num($scores[$k] ?? null);
        if ($v === null || $v < 0 || $v > 100) {
            $e['scores.' . $k] = REC_SCORE_LABELS[$k] . ' must be a number from 0 to 100.';
        }
        $c['scores'][$k] = $v;
    }
    $c['attendance'] = rec_num($in['attendance'] ?? null);
    if ($c['attendance'] !== null && ($c['attendance'] < 0 || $c['attendance'] > 100)) {
        $e['attendance'] = 'Attendance must be between 0 and 100.';
    }
    $c['final'] = rec_num($in['final'] ?? null);
    if ($c['final'] !== null && ($c['final'] < 0 || $c['final'] > 100)) {
        $e['final'] = 'Final exam score must be between 0 and 100.';
    }
    return [$c, $e];
}

// ============================================================ courses & enrollment
function rec_lecturer_teaches(int $lecturerDbId, int $courseId): bool
{
    $st = db()->prepare('SELECT 1 FROM course_lecturers WHERE lecturer_id = ? AND course_id = ?');
    $st->execute([$lecturerDbId, $courseId]);
    return (bool) $st->fetchColumn();
}

/** Course code rule shared by the lecturer "add course" form. */
function rec_course_code_ok(string $code): bool
{
    return (bool) preg_match('/^[A-Z0-9][A-Z0-9 ._-]{1,19}$/', $code);
}

/** A subject code counts once, even if several lecturers offer separate classes. */
const REC_MAX_SUBJECTS_PER_SEMESTER = 6;

function rec_enrolled_subject_count(PDO $pdo, string $matric, string $semester): int
{
    $st = $pdo->prepare(
        'SELECT COUNT(DISTINCT c.code)
         FROM enrollments e
         JOIN student_records sr ON sr.id = e.student_record_id
         JOIN courses c ON c.id = e.course_id
         WHERE sr.matric_no = ? AND e.semester = ?'
    );
    $st->execute([$matric, $semester]);
    return (int) $st->fetchColumn();
}

/**
 * Enroll a student in a course for a semester (marks stay empty = "awaiting marks").
 * Creates the student's record on their first enrollment. Returns [enrollmentId, alreadyEnrolled].
 * The student record lock serializes simultaneous enrollment requests for this student.
 */
function rec_enroll(string $matric, string $fullName, int $courseId, string $semester): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO student_records (matric_no, full_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name)')
            ->execute([$matric, $fullName]);
        $st = $pdo->prepare('SELECT id FROM student_records WHERE matric_no = ? FOR UPDATE');
        $st->execute([$matric]);
        $srId = (int) $st->fetchColumn();

        // An already enrolled class is reported as such, not as an attempted seventh subject.
        $st = $pdo->prepare('SELECT id FROM enrollments WHERE student_record_id = ? AND course_id = ? AND semester = ?');
        $st->execute([$srId, $courseId, $semester]);
        if ($id = $st->fetchColumn()) {
            $pdo->commit();
            return [(int) $id, true];
        }

        // Keep the one-class-per-subject rule inside the same transaction as the limit.
        $st = $pdo->prepare(
            'SELECT c.code, u.full_name
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             JOIN courses target_course ON target_course.id = ? AND target_course.code = c.code
             LEFT JOIN course_lecturers cl ON cl.course_id = c.id
             LEFT JOIN users u ON u.id = cl.lecturer_id
             WHERE e.student_record_id = ? AND e.semester = ? LIMIT 1'
        );
        $st->execute([$courseId, $srId, $semester]);
        if ($other = $st->fetch()) {
            throw new RecException('You are already enrolled in ' . $other['code'] . ' with '
                . ($other['full_name'] ?: 'another lecturer') . ' for ' . $semester
                . '. Leave that class first if you want to switch lecturers.');
        }

        if (rec_enrolled_subject_count($pdo, $matric, $semester) >= REC_MAX_SUBJECTS_PER_SEMESTER) {
            throw new RecException('You have reached the maximum of ' . REC_MAX_SUBJECTS_PER_SEMESTER
                . ' subjects for this semester. Please unenroll from a subject before enrolling in another.');
        }

        $pdo->prepare('INSERT INTO enrollments (student_record_id, course_id, semester) VALUES (?, ?, ?)')
            ->execute([$srId, $courseId, $semester]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        return [$id, false];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

/** The enrollment + its course and student, or null. */
function rec_enrollment(int $enrollmentId): ?array
{
    $st = db()->prepare(
        'SELECT e.id, e.course_id, e.semester, e.student_record_id, e.midterm_score, sr.matric_no, sr.full_name, c.code, c.name course_name
         FROM enrollments e JOIN student_records sr ON sr.id = e.student_record_id JOIN courses c ON c.id = e.course_id WHERE e.id = ?'
    );
    $st->execute([$enrollmentId]);
    return $st->fetch() ?: null;
}

// ============================================================ writing marks
/**
 * Save the marks of one enrollment and predict. Only a lecturer who teaches the course may do this.
 * Returns the student's matric.
 */
function rec_set_marks(array $user, int $enrollmentId, array $c): string
{
    $enr = rec_enrollment($enrollmentId);
    if (!$enr) {
        throw new RecException('That enrollment does not exist.');
    }
    if (!rec_lecturer_teaches((int) $user['id'], (int) $enr['course_id'])) {
        throw new RecException('You do not teach ' . $enr['code'] . '. Add it under "My Courses" first.');
    }
    rec_write_marks((int) $user['id'], $enr, $c);
    return $enr['matric_no'];
}

/** The write itself, without the "does this lecturer teach it" check. */
function rec_write_marks(?int $updatedBy, array $enr, array $c): void
{
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare(
            'UPDATE enrollments SET attendance_pct = ?, midterm_score = ?, assignments_avg = ?, quizzes_avg = ?,
                    participation_score = ?, projects_score = ?, final_score = ?, updated_by = ? WHERE id = ?'
        )->execute([
            $c['attendance'], $c['scores']['midterm'], $c['scores']['assignments'], $c['scores']['quizzes'],
            $c['scores']['participation'], $c['scores']['projects'], $c['final'], $updatedBy, $enr['id'],
        ]);
        $pdo->prepare(
            'UPDATE student_records SET advisor_id = COALESCE(?, advisor_id), study_hours_per_week = COALESCE(?, study_hours_per_week),
                    stress_level = COALESCE(?, stress_level), sleep_hours = COALESCE(?, sleep_hours) WHERE id = ?'
        )->execute([$c['advisorDbId'] ?? null, $c['studyHours'] ?? null, $c['stress'] ?? null, $c['sleep'] ?? null, $enr['student_record_id']]);
        rec_store_prediction((int) $enr['id'], $c['scores']);
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $ex) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/** Take a student's marks back out of one enrollment (it returns to "awaiting marks"). The enrollment itself stays. */
function rec_clear_marks(array $user, int $enrollmentId): void
{
    $enr = rec_enrollment($enrollmentId);
    if (!$enr || !rec_lecturer_teaches((int) $user['id'], (int) $enr['course_id'])) {
        throw new RecException('You can only clear marks in courses you teach.');
    }
    $pdo = db();
    $pdo->prepare('UPDATE enrollments SET attendance_pct = NULL, midterm_score = NULL, assignments_avg = NULL, quizzes_avg = NULL,
                          participation_score = NULL, projects_score = NULL, final_score = NULL, updated_by = ? WHERE id = ?')
        ->execute([$user['id'], $enrollmentId]);
    $pdo->prepare('DELETE FROM predictions WHERE enrollment_id = ?')->execute([$enrollmentId]);
}

/** Run the model and store the result as the enrollment's current prediction (skipped if nothing changed). */
function rec_store_prediction(int $enrollmentId, array $scores): void
{
    $pdo = db();
    $model = RiskModel::active();
    $inputs = [];
    foreach (REC_SCORE_FIELDS as $k) {
        $inputs[$k] = round((float) $scores[$k], 2);
    }
    $json = json_encode($inputs);

    $st = $pdo->prepare('SELECT model_id, inputs FROM predictions WHERE enrollment_id = ? AND is_current = 1 ORDER BY id DESC LIMIT 1');
    $st->execute([$enrollmentId]);
    $cur = $st->fetch();
    if ($cur && (int) $cur['model_id'] === $model->id && json_decode((string) $cur['inputs'], true) == $inputs) {
        return;
    }
    $r = $model->predict($inputs);
    $pdo->prepare('UPDATE predictions SET is_current = 0 WHERE enrollment_id = ? AND is_current = 1')->execute([$enrollmentId]);
    $pdo->prepare(
        'INSERT INTO predictions (enrollment_id, model_id, risk_level, prob_high, prob_medium, prob_low, predicted_total, predicted_grade, inputs, is_current)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
    )->execute([
        $enrollmentId, $model->id, $r['risk'], $r['probs']['High Risk'], $r['probs']['Medium Risk'], $r['probs']['Low Risk'],
        $r['predictedTotal'], $r['predictedGrade'], $json,
    ]);
}

/** Re-run predictions for every scored enrollment that was not scored by the active model. */
function rec_rescore_all(): array
{
    $pdo = db();
    $model = RiskModel::active();
    $st = $pdo->prepare(
        'SELECT e.* FROM enrollments e LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
         WHERE e.midterm_score IS NOT NULL AND (p.id IS NULL OR p.model_id <> ?)'
    );
    $st->execute([$model->id]);
    $n = 0;
    $pdo->beginTransaction();
    foreach ($st->fetchAll() as $e) {
        $scores = [];
        foreach (REC_SCORE_COLUMNS as $k => $col) {
            $scores[$k] = (float) $e[$col];
        }
        rec_store_prediction((int) $e['id'], $scores);
        $n++;
    }
    $pdo->commit();
    return ['rescored' => $n, 'modelVersion' => $model->publicInfo()['version']];
}

// ============================================================ reading
/**
 * Page of student ids visible to the caller, worst risk first.
 * $scope (keys combine with AND): ['advisor_id' => int] advisees | ['lecturer_id' => int] students enrolled in that lecturer's courses
 *        | ['matric' => string] one student
 * @return array{0:int[],1:int} [ids, totalMatching]
 */
function rec_list_ids(array $scope, string $q = '', array $risks = [], int $limit = 50, int $offset = 0): array
{
    $where = ['1=1'];
    $args = [];
    if (isset($scope['advisor_id'])) {
        $where[] = 'sr.advisor_id = ?';
        $args[] = $scope['advisor_id'];
    }
    if (isset($scope['lecturer_id'])) {
        $where[] = 'EXISTS (SELECT 1 FROM enrollments le JOIN course_lecturers lcl ON lcl.course_id = le.course_id
                            WHERE le.student_record_id = sr.id AND lcl.lecturer_id = ?)';
        $args[] = $scope['lecturer_id'];
    }
    if (isset($scope['matric'])) {
        $where[] = 'sr.matric_no = ?';
        $args[] = $scope['matric'];
    }
    $q = trim($q);
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(sr.matric_no LIKE ? OR sr.full_name LIKE ? OR sr.department LIKE ? OR adv.full_name LIKE ?
                     OR EXISTS (SELECT 1 FROM enrollments e2 JOIN courses c2 ON c2.id = e2.course_id
                                WHERE e2.student_record_id = sr.id AND (c2.code LIKE ? OR c2.name LIKE ?)))';
        array_push($args, $like, $like, $like, $like, $like, $like);
    }
    $having = '';
    if ($risks) {
        $codes = [];
        $none = false;
        foreach ($risks as $r) {
            if ($r === 'none') {
                $none = true;
            } elseif (isset(REC_RISK_RANK[$r])) {
                $codes[] = REC_RISK_RANK[$r];
            }
        }
        $parts = [];
        if ($codes) {
            $parts[] = 'worst IN (' . implode(',', $codes) . ')';
        }
        if ($none) {
            $parts[] = 'worst IS NULL';
        }
        $having = $parts ? 'HAVING ' . implode(' OR ', $parts) : '';
    }
    $enrollmentJoin = 'LEFT JOIN enrollments e ON e.student_record_id = sr.id';
    if (isset($scope['lecturer_id'])) {
        $lecturerId = (int) $scope['lecturer_id'];
        $enrollmentJoin .= " AND e.course_id IN (SELECT course_id FROM course_lecturers WHERE lecturer_id = $lecturerId)";
    }
    $base = "SELECT sr.id, sr.matric_no, MAX(FIELD(p.risk_level, 'Low Risk', 'Medium Risk', 'High Risk')) AS worst
             FROM student_records sr
             LEFT JOIN users adv ON adv.id = sr.advisor_id
             $enrollmentJoin
             LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
             WHERE " . implode(' AND ', $where) . " GROUP BY sr.id, sr.matric_no $having";
    $pdo = db();
    $st = $pdo->prepare("SELECT COUNT(*) FROM ($base) t");
    $st->execute($args);
    $total = (int) $st->fetchColumn();
    $limit = max(1, min(1000, $limit));
    $offset = max(0, $offset);
    $st = $pdo->prepare("$base ORDER BY worst DESC, sr.matric_no LIMIT $limit OFFSET $offset");
    $st->execute($args);
    return [array_map('intval', array_column($st->fetchAll(), 'id')), $total];
}

/** Cohort counts for the KPI cards and donut chart. */
function rec_summary(array $scope): array
{
    $where = '1=1';
    $args = [];
    if (isset($scope['advisor_id'])) {
        $where .= ' AND sr.advisor_id = ?';
        $args[] = $scope['advisor_id'];
    }
    if (isset($scope['lecturer_id'])) {
        $where .= ' AND EXISTS (SELECT 1 FROM enrollments le JOIN course_lecturers lcl ON lcl.course_id = le.course_id
                                WHERE le.student_record_id = sr.id AND lcl.lecturer_id = ?)';
        $args[] = $scope['lecturer_id'];
    }
    $enrollmentJoin = 'LEFT JOIN enrollments e ON e.student_record_id = sr.id';
    if (isset($scope['lecturer_id'])) {
        $lecturerId = (int) $scope['lecturer_id'];
        $enrollmentJoin .= " AND e.course_id IN (SELECT course_id FROM course_lecturers WHERE lecturer_id = $lecturerId)";
    }
    $st = db()->prepare(
        "SELECT worst, COUNT(*) n FROM (
            SELECT sr.id, MAX(FIELD(p.risk_level, 'Low Risk', 'Medium Risk', 'High Risk')) AS worst
            FROM student_records sr
            $enrollmentJoin
            LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
            WHERE $where GROUP BY sr.id) t GROUP BY worst"
    );
    $st->execute($args);
    $out = ['total' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'noData' => 0];
    foreach ($st->fetchAll() as $r) {
        $n = (int) $r['n'];
        $out['total'] += $n;
        match ((int) $r['worst']) {
            3 => $out['high'] = $n, 2 => $out['medium'] = $n, 1 => $out['low'] = $n, default => $out['noData'] = $n,
        };
    }
    return $out;
}

/**
 * Full record objects (student + every course with its current prediction) for the given student ids.
 * @param bool $withNotes include advisor notes (never for students)
 */
function rec_build(array $ids, bool $withNotes, ?int $lecturerId = null): array
{
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_map('intval', $ids));
    $enrollmentJoin = 'LEFT JOIN enrollments e ON e.student_record_id = sr.id';
    if ($lecturerId !== null) {
        $enrollmentJoin .= " AND e.course_id IN (SELECT course_id FROM course_lecturers WHERE lecturer_id = " . (int) $lecturerId . ")";
    }
    $rows = db()->query(
        "SELECT sr.id sr_id, sr.matric_no, sr.full_name, sr.department, sr.study_hours_per_week, sr.stress_level, sr.sleep_hours, sr.updated_at,
                adv.user_id advisor_user_id, adv.full_name advisor_name,
                e.id enr_id, e.semester, e.attendance_pct, e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score,
                e.projects_score, e.final_score, c.code course_code, c.name course_name,
                (SELECT GROUP_CONCAT(lu.full_name ORDER BY lu.full_name SEPARATOR ', ') FROM course_lecturers cl JOIN users lu ON lu.id = cl.lecturer_id
                  WHERE cl.course_id = c.id) lecturer_name,
                p.risk_level, p.prob_high, p.prob_medium, p.prob_low, p.predicted_total, p.predicted_grade
         FROM student_records sr
         LEFT JOIN users adv ON adv.id = sr.advisor_id
         $enrollmentJoin
         LEFT JOIN courses c ON c.id = e.course_id
         LEFT JOIN predictions p ON p.enrollment_id = e.id AND p.is_current = 1
         WHERE sr.id IN ($in) ORDER BY sr.matric_no, c.code"
    )->fetchAll();

    $model = RiskModel::active();
    $records = [];
    foreach ($rows as $r) {
        $id = (int) $r['sr_id'];
        if (!isset($records[$id])) {
            $records[$id] = [
                'id' => $id, 'matric' => $r['matric_no'], 'name' => $r['full_name'], 'department' => $r['department'],
                'advisorId' => $r['advisor_user_id'], 'advisorName' => $r['advisor_name'],
                'studyHours' => $r['study_hours_per_week'] !== null ? (float) $r['study_hours_per_week'] : null,
                'stress' => $r['stress_level'] !== null ? (int) $r['stress_level'] : null,
                'sleep' => $r['sleep_hours'] !== null ? (float) $r['sleep_hours'] : null,
                'updatedAt' => $r['updated_at'], 'courses' => [], 'pending' => [],
                'risk' => null, 'probs' => null, 'predictedTotal' => null, 'predictedGrade' => null, 'attendance' => null,
            ];
        }
        if ($r['enr_id'] === null) {
            continue;
        }
        if ($r['midterm_score'] === null) {   // enrolled, marks not entered yet
            $records[$id]['pending'][] = [
                'enrollmentId' => (int) $r['enr_id'], 'code' => $r['course_code'], 'name' => $r['course_name'],
                'semester' => $r['semester'], 'lecturer' => $r['lecturer_name'],
            ];
            continue;
        }
        $scores = [
            'midterm' => (float) $r['midterm_score'], 'assignments' => (float) $r['assignments_avg'], 'quizzes' => (float) $r['quizzes_avg'],
            'participation' => (float) $r['participation_score'], 'projects' => (float) $r['projects_score'],
        ];
        $final = $r['final_score'] !== null ? (float) $r['final_score'] : null;
        $actualTotal = $final !== null ? $model->actualTotal($scores, $final) : null;
        $pred = $r['risk_level'] === null ? $model->predict($scores) : null;   // only needed when nothing was recorded yet
        $records[$id]['courses'][] = [
            'enrollmentId' => (int) $r['enr_id'], 'code' => $r['course_code'], 'name' => $r['course_name'],
            'lecturer' => $r['lecturer_name'], 'semester' => $r['semester'],
            'attendance' => $r['attendance_pct'] !== null ? (float) $r['attendance_pct'] : null,
            'scores' => $scores, 'final' => $final,
            'actualTotal' => $actualTotal, 'actualGrade' => $actualTotal !== null ? $model->gradeFor($actualTotal) : null,
            'risk' => $r['risk_level'] ?? $pred['risk'],
            'probs' => $r['risk_level'] !== null
                ? ['High Risk' => (float) $r['prob_high'], 'Medium Risk' => (float) $r['prob_medium'], 'Low Risk' => (float) $r['prob_low']]
                : $pred['probs'],
            'predictedTotal' => $r['predicted_total'] !== null ? (float) $r['predicted_total'] : $pred['predictedTotal'],
            'predictedGrade' => $r['predicted_grade'] ?? $pred['predictedGrade'],
            'drivers' => $model->drivers($scores),   // cheap: no model run
        ];
    }

    // overall = the worst course (the one that needs attention first)
    foreach ($records as &$rec) {
        $worst = null;
        $attSum = 0.0;
        $attN = 0;
        foreach ($rec['courses'] as $co) {
            if ($co['attendance'] !== null) {
                $attSum += $co['attendance'];
                $attN++;
            }
            if ($worst === null
                || REC_RISK_RANK[$co['risk']] > REC_RISK_RANK[$worst['risk']]
                || (REC_RISK_RANK[$co['risk']] === REC_RISK_RANK[$worst['risk']] && $co['probs']['High Risk'] > $worst['probs']['High Risk'])) {
                $worst = $co;
            }
        }
        if ($worst) {
            $rec['risk'] = $worst['risk'];
            $rec['probs'] = $worst['probs'];
            $rec['predictedTotal'] = $worst['predictedTotal'];
            $rec['predictedGrade'] = $worst['predictedGrade'];
        }
        $rec['attendance'] = $attN ? round($attSum / $attN, 1) : null;
        $rec['notes'] = [];
    }
    unset($rec);

    if ($withNotes) {
        $notes = db()->query(
            "SELECT n.student_record_id, n.note, n.created_at, u.full_name, u.user_id
             FROM advisor_notes n LEFT JOIN users u ON u.id = n.advisor_id
             WHERE n.student_record_id IN ($in) ORDER BY n.id DESC"
        )->fetchAll();
        foreach ($notes as $n) {
            $records[(int) $n['student_record_id']]['notes'][] = [
                'text' => $n['note'], 'when' => $n['created_at'], 'by' => $n['full_name'], 'byId' => $n['user_id'],
            ];
        }
    } else {
        foreach ($records as &$rec) {
            unset($rec['notes']);
        }
        unset($rec);
    }

    // keep the order the caller asked for
    $out = [];
    foreach ($ids as $id) {
        if (isset($records[(int) $id])) {
            $out[] = $records[(int) $id];
        }
    }
    return $out;
}

function rec_add_note(int $studentRecordId, int $advisorDbId, string $note): void
{
    db()->prepare('INSERT INTO advisor_notes (student_record_id, advisor_id, note) VALUES (?, ?, ?)')
        ->execute([$studentRecordId, $advisorDbId, $note]);
}

// ============================================================ CSV import / export
/** Column header -> internal key (case-insensitive). Works with the original Students_Performance_Dataset.csv. */
const REC_CSV_MAP = [
    'student_id' => 'matric', 'matric' => 'matric', 'matric_no' => 'matric', 'matric number' => 'matric',
    'name' => 'name', 'full_name' => 'name', 'student_name' => 'name', 'first_name' => 'first', 'last_name' => 'last',
    'department' => 'department', 'advisor' => 'advisor', 'advisor_id' => 'advisor',
    'attendance (%)' => 'attendance', 'attendance' => 'attendance',
    'midterm_score' => 'midterm', 'midterm' => 'midterm',
    'assignments_avg' => 'assignments', 'assignments' => 'assignments',
    'quizzes_avg' => 'quizzes', 'quizzes' => 'quizzes',
    'participation_score' => 'participation', 'participation' => 'participation',
    'projects_score' => 'projects', 'projects' => 'projects',
    'final_score' => 'final', 'final' => 'final',
    'study_hours_per_week' => 'studyHours', 'study_hours' => 'studyHours',
    'stress_level (1-10)' => 'stress', 'stress_level' => 'stress', 'stress' => 'stress',
    'sleep_hours_per_night' => 'sleep', 'sleep_hours' => 'sleep', 'sleep' => 'sleep',
];

/**
 * Import marks from a CSV for ONE course (a course the lecturer teaches). Only students who have enrolled in that course
 * for the semester are updated; any other row is skipped and reported.
 * $opts: courseId, semester, withFinal (bool), maxRows
 * @return array{imported:int, skipped:int, errors:string[]}
 */
function rec_import_csv(array $user, string $path, array $opts): array
{
    $courseId = (int) ($opts['courseId'] ?? 0);
    if (!rec_lecturer_teaches((int) $user['id'], $courseId)) {
        throw new RecException('You can only import marks for a course you teach.');
    }
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new RecException('Could not read the uploaded file.');
    }
    $header = fgetcsv($fh, 0, ',', '"', '');
    if ($header && isset($header[0])) {
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);   // strip UTF-8 BOM
    }
    $cols = [];
    foreach ((array) $header as $i => $h) {
        $key = REC_CSV_MAP[strtolower(trim((string) $h))] ?? null;
        if ($key) {
            $cols[$key] = $i;
        }
    }
    $missing = array_filter(array_merge(['matric'], REC_SCORE_FIELDS), fn($k) => !isset($cols[$k]));
    if ($missing) {
        fclose($fh);
        throw new RecException('The CSV is missing required columns: ' . implode(', ', $missing)
            . '. Expected headers like Student_ID, Midterm_Score, Assignments_Avg, Quizzes_Avg, Participation_Score, Projects_Score.');
    }

    $pdo = db();
    $semester = trim((string) ($opts['semester'] ?? '')) ?: 'Current';
    $find = $pdo->prepare(
        'SELECT e.id FROM enrollments e JOIN student_records sr ON sr.id = e.student_record_id
         WHERE sr.matric_no = ? AND e.course_id = ? AND e.semester = ?'
    );
    $imported = 0;
    $skipped = 0;
    $errors = [];
    $line = 1;
    $maxRows = (int) ($opts['maxRows'] ?? 10000);
    $pdo->beginTransaction();
    try {
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $line++;
            if ($row === [null] || count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            if ($imported + $skipped >= $maxRows) {
                $errors[] = "Stopped after $maxRows rows.";
                break;
            }
            $get = fn(string $k) => isset($cols[$k]) ? trim((string) ($row[$cols[$k]] ?? '')) : '';
            $matric = strtoupper($get('matric'));
            $find->execute([$matric, $courseId, $semester]);
            $enrId = $find->fetchColumn();
            if (!$enrId) {
                $skipped++;
                if (count($errors) < 20) {
                    $errors[] = "Line $line: $matric has not enrolled in this course for $semester.";
                }
                continue;
            }
            [$clean, $errs] = rec_validate_marks([
                'attendance' => $get('attendance'),
                'final' => !empty($opts['withFinal']) ? $get('final') : '',
                'scores' => array_combine(REC_SCORE_FIELDS, array_map($get, REC_SCORE_FIELDS)),
            ]);
            if ($errs) {
                $skipped++;
                if (count($errors) < 20) {
                    $errors[] = "Line $line ($matric): " . reset($errs);
                }
                continue;
            }
            rec_set_marks($user, (int) $enrId, $clean);
            $imported++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        fclose($fh);
        throw $ex;
    }
    fclose($fh);
    return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
}
