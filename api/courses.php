<?php
/**
 * Student course enrolment API.
 * Each course ID represents a specific lecturer's class.
 */

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';

$user = api_boot(['student']);

$matric = strtoupper($user['user_id']);
$semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? 'Current');

if (is_post()) {
    $b = api_body();
    $action = (string) ($b['action'] ?? '');

    // ENROL
    if ($action === 'enroll') {
        // Protect against an enrollment button left open while the admin changes semesters.
        if (!is_string($b['semester'] ?? null) || $b['semester'] !== $semester) {
            api_error('The active semester has changed or the page is out of date. Refresh the enrollment page and try again.', 409);
        }
        $courseId = (int) ($b['courseId'] ?? 0);

        $st = db()->prepare(
            'SELECT c.id, c.code, c.name, u.full_name AS lecturer_name
             FROM courses c
             JOIN course_lecturers cl ON cl.course_id = c.id
             JOIN users u ON u.id = cl.lecturer_id
             WHERE c.id = ?'
        );

        $st->execute([$courseId]);
        $course = $st->fetch();

        if (!$course) {
            api_error('That class does not exist or has no lecturer assigned.', 404);
        }

        try {
            [$id, $already] = rec_enroll(
                $matric,
                $user['full_name'],
                $courseId,
                $semester
            );
        } catch (RecException $ex) {
            api_error($ex->getMessage(), 409);
        }

        if ($already) {
            api_error(
                'You are already enrolled in ' . $course['code'] .
                ' with ' . $course['lecturer_name'] .
                ' for ' . $semester . '.',
                409
            );
        }

        api_out([
            'ok' => true,
            'enrollmentId' => $id,
            'message' => 'Successfully enrolled in ' .
                $course['code'] . ' - ' . $course['name'] .
                ' with ' . $course['lecturer_name'] . '.'
        ]);
    }

    // UNENROL
    if ($action === 'drop') {
        $enrollmentId = (int) ($b['enrollmentId'] ?? 0);

        // Verify that this enrolment belongs to the logged-in student.
        $st = db()->prepare(
            'SELECT
                e.id,
                e.semester,
                e.attendance_pct,
                e.midterm_score,
                e.assignments_avg,
                e.quizzes_avg,
                e.participation_score,
                e.projects_score,
                e.final_score,
                c.code,
                c.name,
                u.full_name AS lecturer_name
             FROM enrollments e
             JOIN student_records sr
                ON sr.id = e.student_record_id
             JOIN courses c
                ON c.id = e.course_id
             LEFT JOIN course_lecturers cl
                ON cl.course_id = c.id
             LEFT JOIN users u
                ON u.id = cl.lecturer_id
             WHERE e.id = ?
               AND sr.matric_no = ?'
        );

        $st->execute([$enrollmentId, $matric]);
        $enrollment = $st->fetch();

        if (!$enrollment) {
            api_error('Enrollment not found.', 404);
        }

        // Historical enrollments must remain available for performance history and reports.
        if ($enrollment['semester'] !== $semester) {
            api_error('Previous-semester enrollments are read-only. Contact your academic advisor if a correction is needed.', 409);
        }

        // Prevent unenrolment if assessment marks already exist.
        $assessmentFields = [
            'attendance_pct',
            'midterm_score',
            'assignments_avg',
            'quizzes_avg',
            'participation_score',
            'projects_score',
            'final_score'
        ];

        foreach ($assessmentFields as $field) {
            if ($enrollment[$field] !== null) {
                api_error(
                    'You cannot unenroll because assessment data has already been entered. Please contact your lecturer or academic advisor.',
                    409
                );
            }
        }

        // Delete only this student's enrolment and its predictions.
        $pdo = db();
        $pdo->beginTransaction();

        try {
            $pdo->prepare(
                'DELETE FROM predictions WHERE enrollment_id = ?'
            )->execute([$enrollmentId]);

            $pdo->prepare(
                'DELETE FROM enrollments WHERE id = ?'
            )->execute([$enrollmentId]);

            $pdo->commit();

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $ex;
        }

        api_out([
            'ok' => true,
            'message' => 'Successfully unenrolled from ' .
                $enrollment['code'] . ' - ' .
                $enrollment['name'] .
                ($enrollment['lecturer_name']
                    ? ' with ' . $enrollment['lecturer_name']
                    : '') . '.'
        ]);
    }

    api_error('Unknown action.', 400);
}

// GET: Retrieve lecturer-specific classes.
$lecturerRows = db()->query(
    'SELECT
        c.id,
        c.code,
        c.name,
        u.full_name AS lecturer_name
     FROM courses c
     JOIN course_lecturers cl ON cl.course_id = c.id
     JOIN users u ON u.id = cl.lecturer_id
     ORDER BY c.code, u.full_name'
)->fetchAll();

// Retrieve this student's enrolments.
$st = db()->prepare(
    'SELECT
        e.id,
        e.course_id,
        e.semester,
        e.attendance_pct,
        e.midterm_score,
        e.assignments_avg,
        e.quizzes_avg,
        e.participation_score,
        e.projects_score,
        e.final_score
     FROM enrollments e
     JOIN student_records sr
        ON sr.id = e.student_record_id
     WHERE sr.matric_no = ?'
);

$st->execute([$matric]);

$enr = [];

foreach ($st->fetchAll() as $e) {
    $enr[(int) $e['course_id']][$e['semester']] = $e;
}

// Check whether marks have been entered.
$hasAssessmentData = static function (array $enrollment): bool {
    foreach ([
        'attendance_pct',
        'midterm_score',
        'assignments_avg',
        'quizzes_avg',
        'participation_score',
        'projects_score',
        'final_score'
    ] as $field) {
        if ($enrollment[$field] !== null) {
            return true;
        }
    }

    return false;
};

$catalog = [];
$mine = [];

// Which subject (course code) the student already takes this semester, and with whom.
$taking = [];
foreach ($lecturerRows as $c) {
    if (isset($enr[(int) $c['id']][$semester])) {
        $taking[$c['code']] = $c['lecturer_name'];
    }
}

foreach ($lecturerRows as $c) {
    $courseId = (int) $c['id'];
    $currentEnrollment = $enr[$courseId][$semester] ?? null;
    $catalog[] = [
        'id' => $courseId,
        'code' => $c['code'],
        'name' => $c['name'],
        'lecturers' => [$c['lecturer_name']],
        'lecturer' => $c['lecturer_name'],
        'enrolled' => $currentEnrollment !== null,
        'enrolledWith' => $currentEnrollment === null ? ($taking[$c['code']] ?? null) : null,   // same subject, another lecturer
        'hasMarks' => $currentEnrollment !== null && $hasAssessmentData($currentEnrollment),
    ];
}

// "My enrolled courses" comes straight from the student's enrollments, so a class whose lecturer was removed still shows.
$st = db()->prepare(
    'SELECT e.id, e.semester, e.attendance_pct, e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score,
            e.projects_score, e.final_score, c.code, c.name, u.full_name AS lecturer_name
     FROM enrollments e
     JOIN student_records sr ON sr.id = e.student_record_id
     JOIN courses c ON c.id = e.course_id
     LEFT JOIN course_lecturers cl ON cl.course_id = c.id
     LEFT JOIN users u ON u.id = cl.lecturer_id
     WHERE sr.matric_no = ? ORDER BY e.semester DESC, c.code'
);
$st->execute([$matric]);
foreach ($st->fetchAll() as $e) {
    $mine[] = [
        'enrollmentId' => (int) $e['id'],
        'code' => $e['code'],
        'name' => $e['name'],
        'lecturers' => $e['lecturer_name'] ? [$e['lecturer_name']] : [],
        'lecturer' => $e['lecturer_name'],
        'semester' => $e['semester'],
        'hasMarks' => $hasAssessmentData($e),
    ];
}

api_out([
    'ok' => true,
    'semester' => $semester,
    'subjectCount' => rec_enrolled_subject_count(db(), $matric, $semester),
    'maxSubjects' => REC_MAX_SUBJECTS_PER_SEMESTER,
    'catalog' => $catalog,
    'mine' => $mine
]);
