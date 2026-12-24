<?php
/** Admin-only creation and safe deletion of shared catalogue subjects. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
api_boot(['admin']);

if (!is_post()) {
    api_error('Method not allowed.', 405);
}
$b = api_body();
$action = $b['action'] ?? '';
if (!in_array($action, ['create', 'delete'], true)) {
    api_error('Unknown action.', 400);
}
if (!is_string($b['code'] ?? null)) {
    api_error('Please select or enter a course code.', 422);
}
$code = strtoupper(trim($b['code']));
if (!rec_course_code_ok($code)) {
    api_error('Course code must be 2-20 characters, e.g. BAXI2223.', 422);
}
$name = '';
if ($action === 'create') {
    if (!is_string($b['name'] ?? null)) {
        api_error('Please enter a course name.', 422);
    }
    $name = preg_replace('/\s+/u', ' ', trim($b['name'])) ?? '';
    if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
        api_error('Please enter the course name (2-150 characters).', 422);
    }
} elseif (($b['confirm'] ?? false) !== true) {
    api_error('Please confirm subject deletion.', 422);
}

$pdo = db();
// All admin catalogue writes use the same lock. A subject code may have several
// separate class rows; do not introduce a uniqueness constraint on courses.code.
$lock = 'spp:catalogue:' . sha1((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
$st = $pdo->prepare('SELECT GET_LOCK(?, 5)');
$st->execute([$lock]);
if ((int) $st->fetchColumn() !== 1) {
    api_error('The catalogue is busy. Please try again.', 503);
}

$error = null;
$status = 409;
$message = '';
try {
    if ($action === 'create') {
        $st = $pdo->prepare('SELECT name FROM courses WHERE code = ? ORDER BY id LIMIT 1');
        $st->execute([$code]);
        if ($st->fetchColumn() !== false) {
            $error = 'That course code already exists in the catalogue.';
        } else {
            $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)')->execute([$code, mb_strtoupper($name)]);
            $message = $code . ' has been added to the course catalogue.';
        }
    } else {
        $pdo->beginTransaction();
        // Lock every class row with this code. The foreign keys on student
        // enrollments and lecturer links prevent a concurrent child insert
        // from silently losing its parent.
        $st = $pdo->prepare('SELECT id FROM courses WHERE code = ? ORDER BY id FOR UPDATE');
        $st->execute([$code]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            $error = 'This subject is no longer in the catalogue. Refresh the list.';
            $status = 404;
        } else {
            // Inspect ALL semesters, including classes with pending marks.
            // Locking reads see current data; never delete enrolled students,
            // predictions, marks, or lecturer assignments through this feature.
            $st = $pdo->prepare('SELECT e.id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE c.code = ? LIMIT 1 FOR UPDATE');
            $st->execute([$code]);
            if ($st->fetchColumn() !== false) {
                $error = 'Cannot delete ' . $code . ': it has student enrollments or academic records. Existing records must be retained.';
            } else {
                $st = $pdo->prepare('SELECT cl.course_id FROM course_lecturers cl JOIN courses c ON c.id = cl.course_id WHERE c.code = ? LIMIT 1 FOR UPDATE');
                $st->execute([$code]);
                if ($st->fetchColumn() !== false) {
                    $error = 'Cannot delete ' . $code . ': it is assigned to a lecturer. Remove the teaching assignment first.';
                }
            }
        }
        if ($error !== null) {
            $pdo->rollBack();
        } else {
            $st = $pdo->prepare('DELETE FROM courses WHERE code = ?');
            $st->execute([$code]);
            $pdo->commit();
            $message = $code . ' has been deleted from the subject catalogue.';
        }
    }
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($action === 'delete' && $ex instanceof PDOException && (string) $ex->getCode() === '23000') {
        $error = 'This subject is linked to an existing record or teaching assignment and cannot be deleted.';
    } else {
        throw $ex;
    }
} finally {
    $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $st->execute([$lock]);
}
if ($error !== null) {
    api_error($error, $status);
}
api_out(['ok' => true, 'message' => $message], $action === 'create' ? 201 : 200);
