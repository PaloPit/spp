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

// Conversation controls are based on the authenticated student's latest bot reply.
function chat_latest_bot(int $uid, string $sid): array
{
    $st = db()->prepare("SELECT intent, course_code FROM chat_messages WHERE user_id = ? AND session_id = ? AND sender = 'bot' AND (intent IS NULL OR intent <> 'language_rejected') ORDER BY id DESC LIMIT 1");
    $st->execute([$uid, $sid]);
    return $st->fetch() ?: [];
}

function chat_fresh_session(array $user, int $uid): array
{
    $_SESSION['chat_session_id'] = 'sess_' . bin2hex(random_bytes(8));
    $sid = $_SESSION['chat_session_id'];
    $greeting = chat_greeting($user, chat_record($user));
    chat_store($uid, 'bot', $greeting, 'greeting', null, $sid);
    $st = db()->prepare('SELECT id, sender, content, created_at FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id ASC');
    $st->execute([$uid, $sid]);
    return ['ok' => true, 'session_id' => $sid, 'is_current' => true, 'intent' => 'greeting',
        'messages' => array_map(fn($r) => ['id' => (int) $r['id'], 'sender' => $r['sender'], 'content' => $r['content'], 'at' => $r['created_at']], $st->fetchAll())];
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
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id DESC LIMIT 100');
        $st->execute([$uid, $requestedSession]);
        $rows = array_reverse($st->fetchAll());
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
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id DESC LIMIT 100');
        $st->execute([$uid, $currentSessionId]);
        $rows = array_reverse($st->fetchAll());
    } catch (Throwable $e) {
        $rows = [];
    }

    // If new login session, initialize with fresh personalised greeting
    if (!$rows) {
        chat_store($uid, 'bot', chat_greeting($user, chat_record($user)), 'greeting', null, $currentSessionId);
        $st = db()->prepare('SELECT id, sender, content, created_at, session_id FROM chat_messages WHERE user_id = ? AND session_id = ? ORDER BY id DESC LIMIT 100');
        $st->execute([$uid, $currentSessionId]);
        $rows = array_reverse($st->fetchAll());
    }

    $intent = chat_latest_bot($uid, $currentSessionId)['intent'] ?? 'greeting';
    api_out([
        'ok'         => true,
        'session_id' => $currentSessionId,
        'is_current' => true,
        'intent' => $intent,
        'choices' => [],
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
    api_out(chat_fresh_session($user, $uid));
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

// Control replies are scoped to the latest bot message in this active session.
$previous = chat_latest_bot($uid, $currentSessionId);
$last = $previous['course_code'] ?? null;
$previousIntent = $previous['intent'] ?? null;
// Keep the conversation state and prior subject intact when the student needs
// to rephrase a question. Check before Yes/No handling or external model calls.
$catalogue = chat_flow_catalogue();
if ($previousIntent !== 'chat_ended' && !chat_language_is_english($message, $catalogue)) {
    $result = chat_language_decline();
    chat_store($uid, 'user', $message, null, null, $currentSessionId);
    chat_store($uid, 'bot', $result['reply'], $result['intent'], null, $currentSessionId);
    api_out([
        'ok' => true,
        'reply' => $result['reply'],
        'intent' => chat_language_retry_intent($previousIntent),
        'choices' => [],
        'session_id' => $currentSessionId,
    ]);
}
$choice = chat_flow_choice($previousIntent, $message);
if ($choice === 'ended') {
    api_out(['ok' => true, 'reply' => 'This conversation has ended. Select New to start a fresh chat.', 'intent' => 'chat_ended', 'session_id' => $currentSessionId]);
}
// Never interpret a free-text Yes/No, a suggested question, or a stale button
// as a decision. Only the explicit action for the current pending intent is allowed.
$pendingChoice = chat_flow_requires_choice($previousIntent);
if ($pendingChoice && ($action !== 'flow_choice' || ($body['expected_intent'] ?? null) !== $previousIntent || $choice === 'ask_choice')) {
    api_out(['ok' => true, 'reply' => chat_flow_choice_prompt($previousIntent), 'intent' => $previousIntent,
        'choices' => [], 'session_id' => $currentSessionId]);
}
if (!$pendingChoice && $action === 'flow_choice') {
    $retryIntent = in_array($previousIntent, ['model_plan_select', 'risk_subject_select'], true) ? $previousIntent : 'choice_expired';
    api_out(['ok' => true, 'reply' => 'This choice is no longer active. Please continue with the current conversation.',
        'intent' => $retryIntent, 'choices' => [], 'session_id' => $currentSessionId]);
}
if ($choice === 'fresh') {
    chat_store($uid, 'user', $message, null, null, $currentSessionId);
    chat_store($uid, 'bot', 'Starting a fresh conversation. Your previous chat remains in History.', 'chat_ended', null, $currentSessionId);
    api_out(chat_fresh_session($user, $uid));
}
if ($choice === 'end') {
    $result = ['reply' => 'Thank you for using the Student Performance Prediction system. This chat has ended. Good luck with your studies! Select New if you need help again.', 'intent' => 'chat_ended', 'course' => null];
} elseif ($choice === 'enroll' || $choice === 'skip_enroll') {
    $result = ['reply' => $choice === 'enroll' ? 'Open Enroll Course, choose the subject and class, then confirm your enrollment.' : 'No problem. You can ask about another subject or your academic performance.', 'intent' => $choice === 'enroll' ? 'enrollment_open' : 'enrollment_declined', 'course' => $last];
}

// Do not forward stored conversation history to external LLM providers.
// Academic context may be shared automatically only after server-side authorization.
$llmConfig = $GLOBALS['SPP_CONFIG']['chatbot_llm'] ?? [];
$academicAuthorized = ($llmConfig['academic_context_enabled'] ?? false) === true
    && ($llmConfig['academic_context_automatic_authorized'] ?? false) === true;
$result = $result ?? chat_reply($user, $message, chat_record($user), $last, $academicAuthorized, $previousIntent, $catalogue);
chat_store($uid, 'user', $message, null, null, $currentSessionId);
chat_store($uid, 'bot', $result['reply'], $result['intent'], $result['course'], $currentSessionId);

api_out([
    'ok'         => true,
    'reply'      => $result['reply'],
    'intent'     => $result['intent'],
    'choices'    => $result['choices'] ?? [],
    // Diagnostics only; never change the conversation intent used by the UI.
    'llm_routed' => ($result['llm_routed'] ?? false) === true,
    'llm_generated' => ($result['llm_generated'] ?? false) === true
        || (chat_ollama_selected() && in_array($result['intent'], ['faq_llm', 'model_plan_llm'], true)),
    'session_id' => $currentSessionId,
]);
