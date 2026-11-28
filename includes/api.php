<?php
/** Helpers for the JSON endpoints in api/. */
declare(strict_types=1);

require_once __DIR__ . '/records.php';

function api_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function api_error(string $message, int $code = 400, array $fields = []): never
{
    api_out(['ok' => false, 'error' => $message, 'fields' => (object) $fields], $code);
}

/** Start an endpoint: JSON headers, login + role check, CSRF check on POST. Returns the user. */
function api_boot(array $roles): array
{
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Accept');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    no_cache_headers();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
    set_exception_handler(function (Throwable $ex) {
        if ($ex instanceof RecException) {
            api_error($ex->getMessage(), 422);
        }
        error_log('[SPP] API error: ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
        api_error('Something went wrong on the server: ' . $ex->getMessage(), 500);
    });
    $user = current_user();
    if (!$user) {
        api_error('Your session has expired. Please log in again.', 401);
    }
    if (!in_array($user['role'], $roles, true)) {
        api_error('You are not allowed to do that.', 403);
    }
    if (is_post()) {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_SERVER['X_CSRF_TOKEN'] ?? '';
        if ($sent === '') {
            $b = api_body_safe();
            $sent = $b['csrf'] ?? ($_POST['csrf'] ?? '');
        }
        if (!is_string($sent) || $sent === '' || !hash_equals(csrf_token(), $sent)) {
            api_error('Your session expired. Please reload the page.', 403);
        }
    }
    return $user;
}

function api_body_safe(): array
{
    static $parsed = null;
    if ($parsed !== null) return $parsed;
    $raw = file_get_contents('php://input');
    $data = json_decode((string) $raw, true);
    $parsed = is_array($data) ? $data : [];
    return $parsed;
}

function api_body(): array
{
    $data = api_body_safe();
    if (empty($data) && empty($_POST)) {
        $raw = file_get_contents('php://input');
        if (trim((string) $raw) !== '') {
            api_error('Invalid request.', 400);
        }
    }
    return $data;
}

/** Where is this user allowed to read student records? (rec_list_ids / rec_summary scope) */
function api_scope(array $user): array
{
    return match ($user['role']) {
        'advisor' => ['advisor_id' => (int) $user['id']],
        'student' => ['matric' => strtoupper($user['user_id'])],
        'lecturer' => ['lecturer_id' => (int) $user['id']],   // students enrolled in the lecturer's courses
        default   => [],
    };
}
