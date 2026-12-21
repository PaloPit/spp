<?php
/**
 * Shared bootstrap: session, database, CSRF, flash messages, validation, auth guards.
 * Every page starts with: require __DIR__ . '/includes/bootstrap.php';
 */
declare(strict_types=1);

const SPP_ROLES = ['lecturer', 'advisor', 'student', 'admin'];
// Admin accounts are provisioned privately; never through public registration.
const SPP_REGISTRATION_ROLES = ['lecturer', 'advisor', 'student'];
const SPP_HOME = ['lecturer' => 'lecturer.php', 'advisor' => 'advisor.php', 'student' => 'student.php', 'admin' => 'admin.php'];
const SPP_ROLE_BADGE = [
    'lecturer' => '👨‍🏫 Lecturer',
    'advisor'  => '🧑‍💼 Academic Advisor',
    'student'  => '🎓 Student',
    'admin'    => '🛡️ Admin',
];
const SPP_ID_LABEL = [
    'lecturer' => 'Lecturer ID',
    'advisor'  => 'Advisor ID',
    'student'  => 'Matric Number',
    'admin'    => 'Admin ID',
];
// Student ID (matric number): B + faculty code 00-15 + enrolment year (2 digits) + 5-digit running number, e.g. B152510001
const SPP_STUDENT_ID_PATTERN = '/^B(0[0-9]|1[0-5])[0-9]{2}[0-9]{5}$/';
const SPP_STUDENT_ID_EXAMPLE = 'B152510001';
// Valid bcrypt hash of a random string: verified against when the user doesn't exist,
// so "unknown ID" and "wrong password" take the same time.
const SPP_DUMMY_HASH = '$2y$10$MMPJGFA2V8w.6r2G92kyIOqV91DNR343AKCixC9ILvoljFRZYcgDm';

$SPP_CONFIG = require __DIR__ . '/../config.php';

// ---------------------------------------------------------------- session
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('spp_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (isset($_SESSION['uid'], $_SESSION['last_seen'])
    && time() - (int) $_SESSION['last_seen'] > (int) $SPP_CONFIG['session_idle_timeout']) {
    $_SESSION = [];
    session_regenerate_id(true);
}
if (isset($_SESSION['uid'])) {
    $_SESSION['last_seen'] = time();
}

// ---------------------------------------------------------------- helpers
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/** Trimmed string from $_POST ('' when missing or not a string). */
function post(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

/** Raw (untrimmed) string from $_POST - for passwords. */
function post_raw(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? $v : '';
}

// ---------------------------------------------------------------- database
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    global $SPP_CONFIG;
    $c = $SPP_CONFIG['db'];
    try {
        $pdo = new PDO(
            "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4",
            $c['user'],
            $c['pass'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    } catch (PDOException $ex) {
        error_log('[SPP] Database connection failed: ' . $ex->getMessage());
        http_response_code(500);
        echo '<!doctype html><meta charset="utf-8"><title>Database error</title>'
           . '<body style="font-family:sans-serif;max-width:520px;margin:4rem auto;padding:0 1rem">'
           . '<h2>Can\'t reach the database</h2>'
           . '<p>Check that your MySQL database is active, that <code>database/student_performance.sql</code> has been imported, '
           . 'and that the settings in <code>config.php</code> are correct.</p></body>';
        exit;
    }
    // A database made by an older version of this project is upgraded automatically (once per login session).
    if (empty($_SESSION['schema_v2_ok'])) {
        try {
            require_once __DIR__ . '/upgrade.php';
            spp_upgrade_db($pdo);
            $_SESSION['schema_v2_ok'] = true;
        } catch (Throwable $ex) {
            error_log('[SPP] automatic database upgrade failed: ' . $ex->getMessage());
        }
    }
    // Academic Centre may override the configured default semester. Older deployments
    // without the optional settings table retain their existing config value.
    try {
        $activeSemester = $pdo->query('SELECT active_semester FROM spp_academic_settings WHERE id = 1')->fetchColumn();
        if (is_string($activeSemester) && $activeSemester !== '') {
            $SPP_CONFIG['default_semester'] = $activeSemester;
        }
    } catch (PDOException $ex) {
        if ((int) ($ex->errorInfo[1] ?? 0) !== 1146) throw $ex;
    }
    return $pdo;
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $sent = $_POST['csrf'] ?? '';
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}

// ---------------------------------------------------------------- flash messages
function flash_set(array $data): void
{
    $_SESSION['flash'] = $data;
}

function flash_get(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($f) ? $f : [];
}

// ---------------------------------------------------------------- auth
require_once __DIR__ . '/account_access.php';
/** Currently logged-in user (fresh from the database), or null. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (!empty($_SESSION['uid'])) {
        $st = db()->prepare(
            'SELECT id, full_name, user_id, email, phone, role, created_at, password_hash FROM users WHERE id = ?'
        );
        $st->execute([(int) $_SESSION['uid']]);
        $row = $st->fetch();
        $access = $row ? account_access_get(db(), (int) $row['id']) : null;
        if ($row && !$access['suspended']
            && hash_equals($access['stamp'], (string) ($_SESSION['access_stamp'] ?? ''))
            && isset($_SESSION['credential_stamp'])
            && hash_equals(hash('sha256', $row['password_hash']), (string) $_SESSION['credential_stamp'])) {
            unset($row['password_hash']);
            $user = $row;
        } else {
            // Password changes, account access changes or account deletion invalidate old sessions.
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }
    return $user;
}

function no_cache_headers(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

/** Page guard: must be logged in (any role). */
function require_login(): array
{
    no_cache_headers();
    $user = current_user();
    if (!$user) {
        redirect('index.php');
    }
    return $user;
}

/** Page guard: must be logged in as $role, otherwise bounce to the user's own dashboard. */
function require_role(string $role): array
{
    $user = require_login();
    if ($user['role'] !== $role) {
        redirect(SPP_HOME[$user['role']]);
    }
    return $user;
}

function login_user(int $id, string $passwordHash, string $accessStamp = ''): void
{
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['uid'] = $id;
    $_SESSION['credential_stamp'] = hash('sha256', $passwordHash);
    $_SESSION['access_stamp'] = $accessStamp;
    $_SESSION['last_seen'] = time();
    $_SESSION['chat_session_id'] = 'sess_' . bin2hex(random_bytes(8));
    unset($_SESSION['csrf']);
}

function get_current_chat_session_id(): string
{
    if (empty($_SESSION['chat_session_id'])) {
        $_SESSION['chat_session_id'] = 'sess_' . bin2hex(random_bytes(8));
    }
    return (string) $_SESSION['chat_session_id'];
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

// ---------------------------------------------------------------- validation
function normalise_user_id(string $role, string $id): string
{
    $id = trim($id);
    return $role === 'student' ? strtoupper($id) : $id;
}

function normalise_phone(string $phone): string
{
    return preg_replace('/[\s\-().]/', '', trim($phone)) ?? '';
}

/**
 * Validate the personal fields shared by sign-up and edit-profile.
 * Returns [cleanValues, errors] where errors is field => message.
 * Uniqueness is checked here too ($ignoreId = the user's own row when editing).
 */
function validate_profile(array $in, ?int $ignoreId = null): array
{
    $errors = [];

    $name = preg_replace('/\s+/u', ' ', trim((string) ($in['full_name'] ?? ''))) ?? '';
    $nameLen = mb_strlen($name);
    if ($name === '') {
        $errors['full_name'] = 'Please enter your full name.';
    } elseif ($nameLen < 2 || $nameLen > 100) {
        $errors['full_name'] = 'Full name must be between 2 and 100 characters.';
    } elseif (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'’\-\/@()]*$/u', $name)) {
        $errors['full_name'] = 'Full name contains characters that are not allowed.';
    }

    $email = strtolower(trim((string) ($in['email'] ?? '')));
    if ($email === '') {
        $errors['email'] = 'Please enter your email address.';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }

    $phone = normalise_phone((string) ($in['phone'] ?? ''));
    if ($phone === '') {
        $errors['phone'] = 'Please enter your phone number.';
    } elseif (!preg_match('/^\+?[0-9]{8,15}$/', $phone)) {
        $errors['phone'] = 'Phone number must be 8-15 digits (a leading + is allowed), e.g. 012-3456789.';
    }

    $pdo = db();
    foreach (['email' => $email, 'phone' => $phone] as $field => $value) {
        if (isset($errors[$field])) {
            continue;
        }
        $st = $pdo->prepare("SELECT id FROM users WHERE $field = ? AND id <> ? LIMIT 1");
        $st->execute([$value, $ignoreId ?? 0]);
        if ($st->fetch()) {
            $errors[$field] = $field === 'email'
                ? 'This email address is already registered.'
                : 'This phone number is already registered.';
        }
    }

    return [['full_name' => $name, 'email' => $email, 'phone' => $phone], $errors];
}

/**
 * Student ID format: B + faculty (00-15) + enrolment year (2 digits, not in the future) + 5-digit number.
 * Returns an error message or null.
 */
function student_id_problem(string $id): ?string
{
    $hint = 'Student ID must look like ' . SPP_STUDENT_ID_EXAMPLE . ': B + faculty code (00-15) + enrolment year (2 digits) + 5-digit number.';
    if (!preg_match(SPP_STUDENT_ID_PATTERN, $id)) {
        return $hint;
    }
    if ((int) substr($id, 3, 2) > (int) date('y')) {
        return 'The enrolment year in this Student ID (' . substr($id, 3, 2) . ') is in the future. ' . $hint;
    }
    return null;
}

/** New passwords must meet the same requirements on registration, change and recovery. */
function password_problem(string $pw): ?string
{
    if ($pw === '') {
        return 'Please enter a password.';
    }
    if (str_contains($pw, "\0") || !mb_check_encoding($pw, 'UTF-8')) {
        return 'Please enter a valid password.';
    }
    if (strlen($pw) > 72) { // bcrypt only uses the first 72 bytes
        return 'Password is too long. Please use fewer characters (maximum 72 UTF-8 bytes).';
    }
    $missing = [];
    if (mb_strlen($pw, 'UTF-8') < 12) $missing[] = 'at least 12 characters';
    if (!preg_match('/[a-z]/', $pw)) $missing[] = 'one lowercase letter (a-z)';
    if (!preg_match('/[A-Z]/', $pw)) $missing[] = 'one uppercase letter (A-Z)';
    if (!preg_match('/[0-9]/', $pw)) $missing[] = 'one number (0-9)';
    if (!preg_match('/[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]/', $pw)) {
        $missing[] = 'one special character (e.g. !, @, #, $)';
    }
    return $missing ? 'Password must include ' . implode('; ', $missing) . '.' : null;
}

/** Map a duplicate-key PDOException to [field, message], or null if it is something else. */
function duplicate_key_error(PDOException $ex): ?array
{
    if (($ex->errorInfo[1] ?? 0) !== 1062) {
        return null;
    }
    $msg = $ex->getMessage();
    if (str_contains($msg, 'uq_users_email')) {
        return ['email', 'This email address is already registered.'];
    }
    if (str_contains($msg, 'uq_users_phone')) {
        return ['phone', 'This phone number is already registered.'];
    }
    return ['user_id', 'This ID is already taken.'];
}

// ---------------------------------------------------------------- dashboard bridge
/**
 * Emits the <script> that hands the PHP session to the dashboard JavaScript
 * (assets/common.js reads window.SPP_SESSION). Must come before data.js / common.js.
 */
function dashboard_boot_script(array $user): string
{
    $advisors = $user['role'] === 'admin' ? [] : db()->query("SELECT user_id, full_name FROM users WHERE role = 'advisor' ORDER BY full_name")->fetchAll();
    $payload = [
        'loggedIn' => true,
        'role'     => $user['role'],
        'username' => $user['user_id'],
        'name'     => $user['full_name'],
        'csrf'     => csrf_token(),
        'defaultSemester' => (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? date('Y') . '/1'),
        'advisors' => array_map(fn($a) => ['id' => $a['user_id'], 'name' => $a['full_name']], $advisors),
    ];
    return '<script>window.SPP_SESSION = '
        . json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
        . ';</script>' . dashboard_notification_assets();
}

/** Load the bell independently from role-specific dashboard scripts. */
function dashboard_notification_assets(): string
{
    $js = __DIR__ . '/../assets/notifications.js';
    $css = __DIR__ . '/../assets/notifications.css';
    // A missing or incomplete optional asset must not break the dashboard.
    if (!is_file($js) || !is_file($css) || !@filesize($js) || !@filesize($css)) return '';
    return '<link rel="stylesheet" href="assets/notifications.css?v=' . (int) @filemtime($css) . '">'
        . '<script defer src="assets/notifications.js?v=' . (int) @filemtime($js)
        . '" data-csrf="' . e(csrf_token()) . '"></script>';
}
