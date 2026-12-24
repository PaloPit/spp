<?php
/** Admin-only system overview, account management, subject catalogue and account audit history. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
require __DIR__ . '/../includes/security.php';

$admin = api_boot(['admin']);
$pdo = db();
try {
    account_access_schema($pdo);
    if (is_post()) {
        $b = api_body();
        $action = $b['action'] ?? '';
        if (!in_array($action, ['suspended', 'reactivated'], true)) api_error('Select a valid account action.', 422);
        $id = filter_var($b['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = is_string($b['reason'] ?? null) ? trim($b['reason']) : '';
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';
        if (!$id || $reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') > 200) {
            api_error('Select an account and enter a reason (1–200 characters).', 422);
        }
        if (!security_attempt($pdo, 'admin-account-action', (string) $admin['id'], 10, 80)) {
            api_error('Too many attempts. Please try again later.', 429);
        }
        $st = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? AND role = 'admin'");
        $st->execute([(int) $admin['id']]);
        $hash = $st->fetchColumn();
        if (!$hash || strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $hash)) {
            api_error('Your administrator password is incorrect.', 403);
        }
        // Lock the target account to serialize competing admin actions.
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id, user_id, role FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $target = $st->fetch();
        if (!$target || !in_array($target['role'], ['student', 'lecturer', 'advisor'], true)) {
            $pdo->rollBack();
            api_error('Only student, lecturer and advisor accounts can be managed here.', 403);
        }
        $state = account_access_get($pdo, (int) $id);
        if ($state['suspended'] === ($action === 'suspended')) {
            $pdo->rollBack();
            api_error('The account already has this status. Refresh the list.', 409);
        }
        $pdo->prepare('INSERT INTO spp_admin_account_events
            (target_id, target_user_id, target_role, actor_user_id, action, reason) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $target['user_id'], $target['role'], $admin['user_id'], $action, $reason]);
        $pdo->commit();
        api_out(['ok' => true, 'message' => 'Account ' . $action . '.']);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') api_error('Method not allowed.', 405);
    $view = $_GET['view'] ?? 'overview';
    $stateJoin = ' LEFT JOIN spp_admin_account_events e ON e.id = (
        SELECT MAX(a.id) FROM spp_admin_account_events a WHERE a.target_id = u.id)';
    if ($view === 'overview') {
        $counts = ['student' => 0, 'lecturer' => 0, 'advisor' => 0, 'admin' => 0, 'suspended' => 0, 'subjects' => 0];
        foreach ($pdo->query("SELECT u.role, COUNT(*) AS total,
            SUM(CASE WHEN e.action = 'suspended' THEN 1 ELSE 0 END) AS suspended
            FROM users u $stateJoin GROUP BY u.role")->fetchAll() as $row) {
            if (!in_array($row['role'], ['student', 'lecturer', 'advisor', 'admin'], true)) continue;
            $counts[$row['role']] = (int) $row['total'];
            $counts['suspended'] += (int) $row['suspended'];
        }
        $counts['subjects'] = (int) $pdo->query('SELECT COUNT(DISTINCT code) FROM courses')->fetchColumn();
        api_out(['ok' => true, 'counts' => $counts]);
    }
    if ($view === 'activity') {
        $rows = $pdo->query('SELECT target_user_id, target_role, actor_user_id, action, reason, created_at
            FROM spp_admin_account_events ORDER BY id DESC LIMIT 100')->fetchAll();
        api_out(['ok' => true, 'rows' => $rows]);
    }

    // Shared bounded server-side pagination. Search values are bound parameters, never SQL.
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100, 'UTF-8') : '';
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
    $size = 20;
    $params = [];
    $where = [];
    if ($view === 'users') {
        if ($q !== '') {
            $where[] = '(u.full_name LIKE ? OR u.user_id LIKE ? OR u.email LIKE ?)';
            $params = array_fill(0, 3, '%' . $q . '%');
        }
        $role = $_GET['role'] ?? '';
        if (in_array($role, ['student', 'lecturer', 'advisor', 'admin'], true)) {
            $where[] = 'u.role = ?';
            $params[] = $role;
        }
        $status = $_GET['status'] ?? '';
        if ($status === 'suspended') $where[] = "e.action = 'suspended'";
        if ($status === 'active') $where[] = "(e.action IS NULL OR e.action = 'reactivated')";
        $from = ' FROM users u ' . $stateJoin;
        $filter = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $countSql = 'SELECT COUNT(*)' . $from . $filter;
        $listSql = "SELECT u.id, u.user_id, u.full_name, u.email, u.role, u.created_at,
            CASE WHEN e.action = 'suspended' THEN 'suspended' ELSE 'active' END AS status"
            . $from . $filter . ' ORDER BY u.full_name, u.id';
    } elseif ($view === 'subjects') {
        $filter = '';
        if ($q !== '') {
            // Match any class name for the code, but count all of its offerings.
            $filter = ' WHERE EXISTS (SELECT 1 FROM courses m WHERE m.code = c.code AND (m.code LIKE ? OR m.name LIKE ?))';
            $params = array_fill(0, 2, '%' . $q . '%');
        }
        $countSql = 'SELECT COUNT(DISTINCT c.code) FROM courses c' . $filter;
        $listSql = 'SELECT c.code, MIN(c.name) AS name,
            COUNT(DISTINCT e.id) AS enrollment_count,
            COUNT(DISTINCT cl.course_id) AS assigned_class_count
            FROM courses c
            LEFT JOIN enrollments e ON e.course_id = c.id
            LEFT JOIN course_lecturers cl ON cl.course_id = c.id'
            . $filter . ' GROUP BY c.code ORDER BY c.code';
    } else {
        api_error('Unknown view.', 400);
    }
    $st = $pdo->prepare($countSql);
    $st->execute($params);
    $total = (int) $st->fetchColumn();
    $page = min($page, max(1, (int) ceil($total / $size)));
    $offset = ($page - 1) * $size;
    $st = $pdo->prepare($listSql . " LIMIT $size OFFSET $offset");
    $st->execute($params);
    api_out(['ok' => true, 'rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'size' => $size]);
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[SPP] admin management: ' . $ex->getMessage());
    api_error('Admin management is temporarily unavailable. Please try again.', 500);
}
