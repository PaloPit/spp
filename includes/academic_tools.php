<?php
/** Academic Centre: semester catalogue, scoped performance history/reports and notices. */
declare(strict_types=1);

function academic_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_academic_settings (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        active_semester VARCHAR(20) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_academic_semesters (
        code VARCHAR(20) NOT NULL PRIMARY KEY,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_academic_announcements (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(120) NOT NULL,
        message TEXT NOT NULL,
        audience ENUM('all','student','lecturer','advisor','admin') NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        archived_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_academic_audience (audience, archived_at, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS spp_academic_reads (
        user_id BIGINT UNSIGNED NOT NULL,
        notice_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, notice_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function academic_active(): string
{
    return (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? date('Y') . '/1');
}

function academic_valid_semester(string $code): bool
{
    return preg_match('/^20[0-9]{2}\/[1-3]$/D', $code) === 1;
}

/** Never accept a caller-supplied student/lecturer/advisor ID as a scope. */
function academic_scope(array $user): array
{
    return match ($user['role']) {
        'student' => ['sr.matric_no = ?', [strtoupper((string) $user['user_id'])]],
        'lecturer' => ['EXISTS (SELECT 1 FROM course_lecturers cl WHERE cl.course_id = e.course_id AND cl.lecturer_id = ?)', [(int) $user['id']]],
        'advisor' => ['sr.advisor_id = ?', [(int) $user['id']]],
        default => throw new LogicException('Academic records require an academic role.'),
    };
}

function academic_base_sql(): string
{
    return ' FROM enrollments e
        JOIN student_records sr ON sr.id = e.student_record_id
        JOIN courses c ON c.id = e.course_id
        LEFT JOIN predictions p ON p.id = (
            SELECT MAX(p2.id) FROM predictions p2 WHERE p2.enrollment_id = e.id AND p2.is_current = 1
        )';
}

function academic_semesters(PDO $pdo, array $user): array
{
    if ($user['role'] === 'admin') {
        $rows = $pdo->query('SELECT code FROM spp_academic_semesters UNION SELECT DISTINCT semester AS code FROM enrollments')->fetchAll(PDO::FETCH_COLUMN);
    } else {
        [$where, $args] = academic_scope($user);
        $st = $pdo->prepare('SELECT DISTINCT e.semester FROM enrollments e JOIN student_records sr ON sr.id = e.student_record_id WHERE ' . $where);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    $rows[] = academic_active();
    $rows = array_values(array_unique(array_map('strval', $rows)));
    rsort($rows, SORT_NATURAL);
    return $rows;
}

function academic_create_semester(PDO $pdo, array $user, string $code): void
{
    if ($user['role'] !== 'admin') throw new LogicException('Admin access required.');
    if (!academic_valid_semester($code)) throw new InvalidArgumentException('Use a semester code such as 2026/2 (semester 1, 2 or 3).');
    if (in_array($code, academic_semesters($pdo, $user), true)) throw new InvalidArgumentException('That semester already exists.');
    $pdo->prepare('INSERT INTO spp_academic_semesters (code, created_by) VALUES (?, ?)')->execute([$code, $user['id']]);
}

function academic_activate_semester(PDO $pdo, array $user, string $code): void
{
    if ($user['role'] !== 'admin') throw new LogicException('Admin access required.');
    if (!academic_valid_semester($code) || !in_array($code, academic_semesters($pdo, $user), true)) {
        throw new InvalidArgumentException('Choose an existing semester in YYYY/1, YYYY/2 or YYYY/3 format.');
    }
    // Store even the original configured semester before replacing it, so it remains selectable
    // if it has not accumulated any enrollments yet.
    $pdo->beginTransaction();
    try {
        $old = academic_active();
        $st = $pdo->prepare('INSERT IGNORE INTO spp_academic_semesters (code, created_by) VALUES (?, ?)');
        if (academic_valid_semester($old)) $st->execute([$old, $user['id']]);
        $st->execute([$code, $user['id']]);
        $pdo->prepare('INSERT INTO spp_academic_settings (id, active_semester) VALUES (1, ?) ON DUPLICATE KEY UPDATE active_semester = VALUES(active_semester)')->execute([$code]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

function academic_history(PDO $pdo, array $user): array
{
    [$where, $args] = academic_scope($user);
    $st = $pdo->prepare("SELECT e.semester, COUNT(*) AS enrollments, COUNT(p.id) AS scored,
        COUNT(DISTINCT sr.id) AS students, AVG(p.predicted_total) AS average_mark,
        SUM(CASE WHEN p.risk_level = 'High Risk' THEN 1 ELSE 0 END) AS high,
        SUM(CASE WHEN p.risk_level = 'Medium Risk' THEN 1 ELSE 0 END) AS medium,
        SUM(CASE WHEN p.risk_level = 'Low Risk' THEN 1 ELSE 0 END) AS low"
        . academic_base_sql() . " WHERE $where GROUP BY e.semester ORDER BY e.semester DESC");
    $st->execute($args);
    $rows = $st->fetchAll();
    usort($rows, fn($a, $b) => strnatcmp($b['semester'], $a['semester']));
    return $rows;
}

/** Common page size for all academic-centre records. */
const ACADEMIC_PAGE_SIZE = 20;

function academic_page_info(int $total, int $requestedPage = 1): array
{
    $pages = max(1, (int) ceil($total / ACADEMIC_PAGE_SIZE));
    $page = max(1, min($pages, $requestedPage));
    $offset = ($page - 1) * ACADEMIC_PAGE_SIZE;
    return ['total' => $total, 'pages' => $pages, 'page' => $page, 'offset' => $offset,
        'start' => $total ? $offset + 1 : 0, 'end' => min($total, $offset + ACADEMIC_PAGE_SIZE)];
}

/** Count the complete filtered report and retrieve just one page.
 * Full print mode remains bounded to 500 rows, not the current 20-row page.
 */
function academic_report(PDO $pdo, array $user, string $semester, string $risk, string $q, int $requestedPage = 1, bool $printRequested = false): array
{
    [$where, $args] = academic_scope($user);
    $where .= ' AND e.semester = ?';
    $args[] = $semester;
    if (in_array($risk, ['High Risk','Medium Risk','Low Risk'], true)) {
        $where .= ' AND p.risk_level = ?';
        $args[] = $risk;
    } elseif ($risk === 'No prediction') {
        $where .= ' AND p.id IS NULL';
    }
    if ($q !== '') {
        // Treat literal % and _ like the dashboard's substring search.
        $pattern = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where .= $user['role'] === 'student'
            ? " AND (c.code LIKE ? ESCAPE '!' OR c.name LIKE ? ESCAPE '!')"
            : " AND (sr.matric_no LIKE ? ESCAPE '!' OR sr.full_name LIKE ? ESCAPE '!' OR c.code LIKE ? ESCAPE '!' OR c.name LIKE ? ESCAPE '!')";
        array_push($args, ...array_fill(0, $user['role'] === 'student' ? 2 : 4, $pattern));
    }
    $base = academic_base_sql() . " WHERE $where";
    $count = $pdo->prepare('SELECT COUNT(*)' . $base);
    $count->execute($args);
    $info = academic_page_info((int) $count->fetchColumn(), $requestedPage);
    $print = $printRequested && $info['total'] > 0 && $info['total'] <= 500;
    $limit = $print ? 500 : ACADEMIC_PAGE_SIZE;
    $offset = $print ? 0 : $info['offset'];
    $st = $pdo->prepare('SELECT sr.matric_no, sr.full_name, c.code, c.name AS course_name,
        e.semester, e.final_score, p.predicted_total, p.predicted_grade, p.risk_level, p.created_at AS predicted_at'
        . $base . " ORDER BY sr.full_name, sr.matric_no, c.code, e.id LIMIT $limit OFFSET $offset");
    $st->execute($args);
    $info['rows'] = $st->fetchAll();
    $info['print'] = $print;
    return $info;
}

function academic_publish(PDO $pdo, array $user, string $title, string $message, string $audience): void
{
    if ($user['role'] !== 'admin') throw new LogicException('Admin access required.');
    if (!in_array($audience, ['all','student','lecturer','advisor','admin'], true)) throw new InvalidArgumentException('Choose a valid audience.');
    if ($title === '' || $message === '' || !mb_check_encoding($title . $message, 'UTF-8')
        || mb_strlen($title, 'UTF-8') > 120 || mb_strlen($message, 'UTF-8') > 2000) {
        throw new InvalidArgumentException('Enter a title (1–120 characters) and a message (1–2,000 characters).');
    }
    $pdo->prepare('INSERT INTO spp_academic_announcements (title, message, audience, created_by) VALUES (?, ?, ?, ?)')
        ->execute([$title, $message, $audience, $user['id']]);
}

function academic_archive(PDO $pdo, array $user, int $id): void
{
    if ($user['role'] !== 'admin') throw new LogicException('Admin access required.');
    $st = $pdo->prepare('UPDATE spp_academic_announcements SET archived_at = CURRENT_TIMESTAMP WHERE id = ? AND archived_at IS NULL');
    $st->execute([$id]);
    if (!$st->rowCount()) throw new InvalidArgumentException('Active announcement not found.');
}

/** Latest visible notices: recent announcements + latest assessment and high-risk snapshots. */
function academic_notices(PDO $pdo, array $user): array
{
    $st = $pdo->prepare("SELECT id, title, message, created_at FROM spp_academic_announcements
        WHERE archived_at IS NULL AND (audience = 'all' OR audience = ?) ORDER BY id DESC LIMIT 50");
    $st->execute([$user['role']]);
    $notices = [];
    foreach ($st->fetchAll() as $r) {
        $notices[] = ['key' => hash('sha256', 'announcement:' . $r['id']), 'type' => 'Announcement', 'title' => $r['title'],
            'body' => $r['message'], 'date' => $r['created_at']];
    }
    if ($user['role'] !== 'admin') {
        [$where, $args] = academic_scope($user);
        $args[] = academic_active();
        $where .= ' AND e.semester = ?';
        if ($user['role'] !== 'student') $where .= " AND p.risk_level = 'High Risk'";
        else $where .= ' AND (p.id IS NOT NULL OR e.midterm_score IS NOT NULL OR e.final_score IS NOT NULL)';
        $st = $pdo->prepare('SELECT e.id, e.updated_at, e.midterm_score, e.assignments_avg, e.quizzes_avg, e.participation_score,
            e.projects_score, e.final_score, e.attendance_pct, sr.full_name, sr.matric_no, c.code, c.name AS course_name,
            p.id AS prediction_id, p.risk_level, p.created_at AS predicted_at'
            . academic_base_sql() . " WHERE $where ORDER BY GREATEST(e.updated_at, COALESCE(p.created_at,e.updated_at)) DESC, e.id DESC LIMIT 50");
        $st->execute($args);
        foreach ($st->fetchAll() as $r) {
            $course = $r['code'] . ' – ' . $r['course_name'];
            if ($user['role'] === 'student') {
                // The mark fingerprint changes even if two edits occur within a single timestamp second.
                $fingerprint = json_encode([$r['updated_at'], $r['midterm_score'], $r['assignments_avg'], $r['quizzes_avg'],
                    $r['participation_score'], $r['projects_score'], $r['final_score'], $r['attendance_pct']]);
                $notices[] = ['key' => hash('sha256', 'marks:' . $r['id'] . ':' . $fingerprint), 'type' => 'Assessment',
                    'title' => 'Assessment results available', 'body' => 'Your assessment results for ' . $course . ' are available in your dashboard.', 'date' => $r['updated_at']];
            }
            if ($r['risk_level'] === 'High Risk' && $r['prediction_id'] !== null) {
                $who = $user['role'] === 'student' ? 'Your' : $r['full_name'] . ' (' . $r['matric_no'] . ') —';
                $notices[] = ['key' => hash('sha256', 'risk:' . $r['prediction_id']), 'type' => 'High Risk',
                    'title' => 'Academic risk alert', 'body' => $who . ' ' . $course . ' has a saved High Risk prediction. Review the assessments; the prediction is not a final result.',
                    'date' => $r['predicted_at']];
            }
        }
    }
    usort($notices, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($a['key'], $b['key']));
    $notices = array_slice($notices, 0, 100);
    if (!$notices) return [];
    $marks = implode(',', array_fill(0, count($notices), '?'));
    $st = $pdo->prepare("SELECT notice_key FROM spp_academic_reads WHERE user_id = ? AND notice_key IN ($marks)");
    $st->execute(array_merge([(int) $user['id']], array_column($notices, 'key')));
    $read = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    foreach ($notices as &$notice) $notice['read'] = isset($read[$notice['key']]);
    unset($notice);
    return $notices;
}

function academic_mark_read(PDO $pdo, array $user, ?string $key): void
{
    $notices = academic_notices($pdo, $user);
    $st = $pdo->prepare('INSERT IGNORE INTO spp_academic_reads (user_id, notice_key) VALUES (?, ?)');
    foreach ($notices as $n) {
        if (!$n['read'] && ($key === null || hash_equals($n['key'], $key))) $st->execute([$user['id'], $n['key']]);
    }
}
