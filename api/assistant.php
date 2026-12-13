<?php
/**
 * AI Academic Assistant endpoint (students only).
 *   GET                                  -> {ok, session_id, is_current, messages:[...]}  messages in active session
 *   GET ?action=sessions                 -> {ok, current_session, sessions:[...]}          list of past chat sessions
 *   GET ?session_id=sess_...             -> {ok, session_id, is_current, messages:[...]}  messages in a specific past session
 *   POST {message}                       -> {ok, reply, intent, session_id}                stores question & answer in active session
 *   POST {action:"new_chat"}             -> {ok, session_id, is_current, messages:[...]}  starts a brand new session with greeting
 *   POST {action:"switch_session", session_id} -> {ok, session_id}                         makes a past session the active one
 *   POST {action:"clear", session_id}    -> {ok}                                           deletes a session or all
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
require __DIR__ . '/../includes/chatbot.php';
$user = api_boot(['student']);
$uid = (int) $user['id'];
$currentSessionId = get_current_chat_session_id();

// Auto-ensure session_id column exists in chat_messages so existing sessions never fail
try {
    $hasCol = (bool) db()->query("SHOW COLUMNS FROM chat_messages LIKE 'session_id'")->fetch();
    if (!$hasCol) {
        db()->exec("ALTER TABLE chat_messages ADD COLUMN session_id VARCHAR(64) NULL AFTER user_id");
        try {
            db()->exec("ALTER TABLE chat_messages ADD INDEX idx_chat_session (user_id, session_id)");
        } catch (Throwable $e) {}
        db()->exec("UPDATE chat_messages SET session_id = CONCAT('sess_', DATE_FORMAT(created_at, '%Y%m%d')) WHERE session_id IS NULL");
    }
} catch (Throwable $e) {
    error_log('[SPP] session_id auto-ensure: ' . $e->getMessage());
}

function chat_record(array $user): ?array
{
    [$ids] = rec_list_ids(['matric' => strtoupper($user['user_id'])], '', [], 1, 0);
    $recs = rec_build($ids, false);
    return $recs[0] ?? null;
}

function chat_store(int $uid, string $sender, string $content, ?string $intent = null, ?string $course = null, ?string $sessionId = null): void
{
    $sessionId = $sessionId ?? get_current_chat_session_id();
    try {
        db()->prepare('INSERT INTO chat_messages (user_id, session_id, sender, content, intent, course_code) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$uid, $sessionId, $sender, $content, $intent, $course]);
    } catch (Throwable $e) {
        db()->prepare('INSERT INTO chat_messages (user_id, sender, content, intent, course_code) VALUES (?, ?, ?, ?, ?)')
            ->execute([$uid, $sender, $content, $intent, $course]);
    }
}

// ---------------- GET REQUESTS ----------------
if (!is_post()) {
    $action = $_GET['action'] ?? '';

    // Return list of conversation sessions for history drawer
    if ($action === 'sessions') {
        try {
            $st = db()->prepare("
                SELECT 
                    session_id,
                    MIN(created_at) AS started_at,
                    MAX(created_at) AS last_at,
                    COUNT(*) AS msg_count,
                    (SELECT content FROM chat_messages m2 
                     WHERE m2.user_id = m.user_id AND m2.session_id = m.session_id AND m2.sender = 'user' 
                     ORDER BY m2.id ASC LIMIT 1) AS first_question
                FROM chat_messages m
                WHERE user_id = ? AND session_id IS NOT NULL AND session_id != ''
                GROUP BY session_id
                ORDER BY last_at DESC
                LIMIT 40
            ");
            $st->execute([$uid]);
            $rows = $st->fetchAll();
        } catch (Throwable $e) {
            $rows = [];
        }

        $sessions = [];
        foreach ($rows as $r) {
            $sid = (string) $r['session_id'];
            $fq = trim((string) ($r['first_question'] ?? ''));
            if ($fq !== '') {
                $title = mb_strlen($fq) > 40 ? mb_substr($fq, 0, 38) . '…' : $fq;
            } else {
                $title = 'Chat on ' . date('M j, g:i A', strtotime($r['started_at']));
            }
            $sessions[] = [
                'session_id' => $sid,
                'title'      => $title,
                'started_at' => $r['started_at'],
                'last_at'    => $r['last_at'],
                'msg_count'  => (int) $r['msg_count'],
                'is_current' => ($sid === $currentSessionId),
            ];
        }

        api_out([
            'ok'              => true,
            'current_session' => $currentSessionId,
            'sessions'        => $sessions,
        ]);
    }

    // View a specific past session
    $requestedSession = trim((string) ($_GET['session_id'] ?? ''));
    if ($requestedSession !== '') {
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id ASC LIMIT 100');
        $st->execute([$uid, $requestedSession]);
        $rows = $st->fetchAll();
        api_out([
            'ok'         => true,
            'session_id' => $requestedSession,
            'is_current' => ($requestedSession === $currentSessionId),
            'messages'   => array_map(fn($r) => [
                'id'      => (int) $r['id'],
                'sender'  => $r['sender'],
                'content' => $r['content'],
                'at'      => $r['created_at'],
            ], $rows),
        ]);
    }

    // Default: Return messages for the current active login session (starts brand new on login)
    try {
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id ASC LIMIT 100');
        $st->execute([$uid, $currentSessionId]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        $rows = [];
    }

    // If new login session, initialize with fresh personalised greeting
    if (!$rows) {
        chat_store($uid, 'bot', chat_greeting($user, chat_record($user)), 'greeting', null, $currentSessionId);
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id ASC LIMIT 100');
        $st->execute([$uid, $currentSessionId]);
        $rows = $st->fetchAll();
    }

    api_out([
        'ok'         => true,
        'session_id' => $currentSessionId,
        'is_current' => true,
        'messages'   => array_map(fn($r) => [
            'id'      => (int) $r['id'],
            'sender'  => $r['sender'],
            'content' => $r['content'],
            'at'      => $r['created_at'],
        ], $rows),
    ]);
}

// ---------------- POST REQUESTS ----------------
$body = api_body();
$action = $body['action'] ?? '';

// Start a new chat session manually
if ($action === 'new_chat') {
    $_SESSION['chat_session_id'] = 'sess_' . bin2hex(random_bytes(8));
    $currentSessionId = $_SESSION['chat_session_id'];
    chat_store($uid, 'bot', chat_greeting($user, chat_record($user)), 'greeting', null, $currentSessionId);
    $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id ASC LIMIT 100');
    $st->execute([$uid, $currentSessionId]);
    $rows = $st->fetchAll();
    api_out([
        'ok'         => true,
        'session_id' => $currentSessionId,
        'is_current' => true,
        'messages'   => array_map(fn($r) => [
            'id'      => (int) $r['id'],
            'sender'  => $r['sender'],
            'content' => $r['content'],
            'at'      => $r['created_at'],
        ], $rows),
    ]);
}

// Switch active session to a past one
if ($action === 'switch_session') {
    $target = trim((string) ($body['session_id'] ?? ''));
    if ($target !== '') {
        $_SESSION['chat_session_id'] = $target;
    }
    api_out(['ok' => true, 'session_id' => $_SESSION['chat_session_id']]);
}

// Delete chat history
if ($action === 'clear') {
    if (!empty($body['all'])) {
        db()->prepare('DELETE FROM chat_messages WHERE user_id = ?')->execute([$uid]);
    } else {
        $target = trim((string) ($body['session_id'] ?? $currentSessionId));
        db()->prepare('DELETE FROM chat_messages WHERE user_id = ? AND session_id = ?')->execute([$uid, $target]);
    }
    api_out(['ok' => true]);
}

// Post a chat message
$message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
if ($message === '') {
    api_error('Please type a message.', 422);
}
if (mb_strlen($message) > CHAT_MAX_LEN) {
    api_error('Please keep your message under ' . CHAT_MAX_LEN . ' characters.', 422);
}

// simple flood guard: at most 20 questions per minute per student
$st = db()->prepare("SELECT COUNT(*) FROM chat_messages WHERE user_id = ? AND sender = 'user' AND created_at > (NOW() - INTERVAL 1 MINUTE)");
$st->execute([$uid]);
if ((int) $st->fetchColumn() >= 20) {
    api_error('You are sending messages too quickly. Please wait a moment.', 429);
}

// the course the bot talked about last in this session, so follow-ups stay contextual
$st = db()->prepare("SELECT course_code FROM chat_messages WHERE user_id = ? AND session_id = ? AND sender = 'bot' ORDER BY id DESC LIMIT 1");
$st->execute([$uid, $currentSessionId]);
$last = $st->fetchColumn() ?: null;

// Supply only previous general-knowledge turns to the optional LLM. Student-
// specific answers (marks, risk, attendance, lecturers, etc.) never leave the
// server, even when an external provider is enabled.
$generalIntents = ['kb_', 'llm', 'smalltalk', 'calc', 'time'];
$st = db()->prepare("SELECT sender, content, intent FROM chat_messages
    WHERE user_id = ? AND session_id = ?
    ORDER BY id DESC LIMIT 20");
$st->execute([$uid, $currentSessionId]);
$generalHistory = [];
$pendingGeneralQuestion = null;
foreach (array_reverse($st->fetchAll()) as $turn) {
    $intent = (string) ($turn['intent'] ?? '');
    if ($turn['sender'] === 'user') {
        $pendingGeneralQuestion = (string) $turn['content'];
        continue;
    }
    foreach ($generalIntents as $prefix) {
        if ($intent === $prefix || str_starts_with($intent, $prefix)) {
            if ($pendingGeneralQuestion !== null) {
                $generalHistory[] = ['role' => 'user', 'content' => $pendingGeneralQuestion];
            }
            $generalHistory[] = [
                'role' => 'assistant',
                'content' => (string) $turn['content'],
            ];
            break;
        }
    }
    $pendingGeneralQuestion = null;
}
$GLOBALS['SPP_CHAT_GENERAL_HISTORY'] = $generalHistory;

$result = chat_reply($user, $message, chat_record($user), $last);
chat_store($uid, 'user', $message, null, null, $currentSessionId);
chat_store($uid, 'bot', $result['reply'], $result['intent'], $result['course'], $currentSessionId);

api_out([
    'ok'         => true,
    'reply'      => $result['reply'],
    'intent'     => $result['intent'],
    'session_id' => $currentSessionId,
]);
