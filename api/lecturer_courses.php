<?php
/**
 * Lecturer-specific class offerings.
 * The same subject may have multiple rows in courses (same code/name), one per lecturer.
 * GET -> {ok, mine:[class offerings], catalog:[distinct subjects]}
 * POST add -> claim an unassigned subject row or create a lecturer-specific copy.
 * POST create -> create a new subject offering for this lecturer (or a copy if code exists).
 * POST remove -> stop teaching only this lecturer's offering.
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
$uid = (int) $user['id'];
$pdo = db();
const MAX_LECTURER_COURSES = 5;

if (is_post()) {
    $b = api_body();
    $action = (string) ($b['action'] ?? '');

    if ($action === 'add') {
        $sourceId = (int) ($b['courseId'] ?? 0);
        $st = $pdo->prepare('SELECT id, code, name FROM courses WHERE id = ?');
        $st->execute([$sourceId]);
        $source = $st->fetch();
        if (!$source) {
            api_error('That subject does not exist.', 404);
        }

        // A lecturer can have only one offering for a subject code.
        $st = $pdo->prepare(
            'SELECT c.id FROM courses c JOIN course_lecturers cl ON cl.course_id = c.id
             WHERE c.code = ? AND cl.lecturer_id = ? LIMIT 1'
        );
        $st->execute([$source['code'], $uid]);
        if ($existingId = $st->fetchColumn()) {
            api_out(['ok' => true, 'message' => 'You already teach ' . $source['code'] . '.']);
        }

        $st = $pdo->prepare('SELECT COUNT(*) FROM course_lecturers WHERE lecturer_id = ?');
        $st->execute([$uid]);
        if ((int) $st->fetchColumn() >= MAX_LECTURER_COURSES) {
            api_error('You may teach a maximum of ' . MAX_LECTURER_COURSES . ' subjects.', 409);
        }

        $st = $pdo->prepare('SELECT lecturer_id FROM course_lecturers WHERE course_id = ?');
        $st->execute([$sourceId]);
        $assigned = $st->fetchColumn();

        if ($assigned === false || $assigned === null) {
            $pdo->prepare('INSERT INTO course_lecturers (course_id, lecturer_id) VALUES (?, ?)')->execute([$sourceId, $uid]);
            $classId = $sourceId;
        } else {
            // Another lecturer already owns this class. Make a separate class row for this lecturer.
            $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)')->execute([$source['code'], $source['name']]);
            $classId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO course_lecturers (course_id, lecturer_id) VALUES (?, ?)')->execute([$classId, $uid]);
        }
        api_out(['ok' => true, 'classId' => $classId, 'message' => 'A separate ' . $source['code'] . ' class has been added to your courses.']);
    }

    if ($action === 'create') {
        $code = strtoupper(trim((string) ($b['code'] ?? '')));
        $name = preg_replace('/\s+/u', ' ', trim((string) ($b['name'] ?? ''))) ?? '';
        if (!rec_course_code_ok($code)) {
            api_error('Course code must be 2-20 characters, e.g. BAXI2223.', 422, ['code' => 'Invalid course code.']);
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            api_error('Please enter the course name (2-150 characters).', 422, ['name' => 'Invalid course name.']);
        }

        $st = $pdo->prepare(
            'SELECT c.id FROM courses c JOIN course_lecturers cl ON cl.course_id = c.id
             WHERE c.code = ? AND cl.lecturer_id = ? LIMIT 1'
        );
        $st->execute([$code, $uid]);
        if ($st->fetchColumn()) {
            api_error('You already have a class for ' . $code . '.', 409);
        }

        $st = $pdo->prepare('SELECT COUNT(*) FROM course_lecturers WHERE lecturer_id = ?');
        $st->execute([$uid]);
        if ((int) $st->fetchColumn() >= MAX_LECTURER_COURSES) {
            api_error('You may teach a maximum of ' . MAX_LECTURER_COURSES . ' subjects.', 409);
        }

        // Reuse the established subject name when the code already exists, but create a new class row.
        $st = $pdo->prepare('SELECT name FROM courses WHERE code = ? ORDER BY id LIMIT 1');
        $st->execute([$code]);
        $existingName = $st->fetchColumn();
        if ($existingName !== false) {
            if (mb_strtolower((string) $existingName) !== mb_strtolower($name)) {
                api_error('That course code already exists with the name "' . $existingName . '". Please use that exact course name.', 409);
            }
        }

        $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)')->execute([$code, $existingName !== false ? $existingName : mb_strtoupper($name)]);
        $classId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO course_lecturers (course_id, lecturer_id) VALUES (?, ?)')->execute([$classId, $uid]);
        api_out(['ok' => true, 'classId' => $classId, 'message' => "Created a separate $code class for you."]);
    }

    if ($action === 'remove') {
        $courseId = (int) ($b['courseId'] ?? 0);
        $st = $pdo->prepare('SELECT COUNT(*) FROM enrollments e JOIN course_lecturers cl ON cl.course_id = e.course_id WHERE e.course_id = ? AND cl.lecturer_id = ?');
        $st->execute([$courseId, $uid]);
        if (($n = (int) $st->fetchColumn()) > 0) {
            api_error("$n student(s) are enrolled in this class, so you cannot stop teaching it. Ask the students to leave it, or keep it.", 409);
        }
        $st = $pdo->prepare('DELETE FROM course_lecturers WHERE course_id = ? AND lecturer_id = ?');
        $st->execute([$courseId, $uid]);
        api_out(['ok' => true, 'message' => $st->rowCount()
            ? 'You are no longer assigned to this class. Existing student enrolments and marks are preserved.'
            : 'You were not assigned to that class.']);
    }
    api_error('Unknown action.', 400);
}

// Lecturer's own class offerings and their own student counts.
$st = $pdo->prepare(
    'SELECT c.id, c.code, c.name FROM courses c
     JOIN course_lecturers cl ON cl.course_id = c.id
     WHERE cl.lecturer_id = ? ORDER BY c.code, c.id'
);
$st->execute([$uid]);
$mineRows = $st->fetchAll();

$counts = [];
foreach ($pdo->query('SELECT course_id, COUNT(*) n, SUM(midterm_score IS NULL) pending FROM enrollments GROUP BY course_id')->fetchAll() as $r) {
    $counts[(int) $r['course_id']] = [(int) $r['n'], (int) $r['pending']];
}
$mine = [];
foreach ($mineRows as $c) {
    $id = (int) $c['id'];
    $mine[] = [
        'id' => $id, 'code' => $c['code'], 'name' => $c['name'],
        'lecturers' => [$user['full_name']], 'mine' => true,
        'enrolled' => $counts[$id][0] ?? 0, 'pending' => $counts[$id][1] ?? 0,
    ];
}

// Catalogue is one row per subject, not one row per lecturer's class.
// The Add action makes a new separate class if another lecturer already owns it.
$all = $pdo->query(
    'SELECT c.id, c.code, c.name, u.full_name lecturer_name, cl.lecturer_id
     FROM courses c
     LEFT JOIN course_lecturers cl ON cl.course_id = c.id
     LEFT JOIN users u ON u.id = cl.lecturer_id
     ORDER BY c.code, c.id'
)->fetchAll();
$groups = [];
foreach ($all as $r) {
    $key = $r['code'] . "\0" . $r['name'];
    if (!isset($groups[$key])) {
        $groups[$key] = ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'lecturers' => [], 'mine' => false];
    }
    if ($r['lecturer_name'] !== null && !in_array($r['lecturer_name'], $groups[$key]['lecturers'], true)) {
        $groups[$key]['lecturers'][] = $r['lecturer_name'];
    }
    if ((int) ($r['lecturer_id'] ?? 0) === $uid) {
        $groups[$key]['mine'] = true;
    }
}
$catalog = array_values(array_filter(array_values($groups), fn($c) => !$c['mine']));
api_out(['ok' => true, 'mine' => $mine, 'catalog' => $catalog]);
