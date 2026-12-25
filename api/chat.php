<?php
/**
 * AI Academic Assistant endpoint (students only).
 *   GET                      -> {ok, messages:[{id, sender, content, at}]}  the student's own history (last 60)
 *                               An empty history gets the greeting saved first.
 *   POST {message}           -> {ok, reply, intent}  stores the question and the answer
 *   POST {action:"clear"}    -> {ok}                 deletes the student's chat history
 * The history is always the logged-in student's own (user_id comes from the session, never from the request).
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
require __DIR__ . '/../includes/chatbot.php';
$user = api_boot(['student']);
$uid = (int) $user['id'];

function chat_record(array $user): ?array
{
    [$ids] = rec_list_ids(['matric' => strtoupper($user['user_id'])], '', [], 1, 0);
    $recs = rec_build($ids, false);
    return $recs[0] ?? null;
}

function chat_store(int $uid, string $sender, string $content, ?string $intent = null, ?string $course = null): void
{
    db()->prepare('INSERT INTO chat_messages (user_id, sender, content, intent, course_code) VALUES (?, ?, ?, ?, ?)')
        ->execute([$uid, $sender, $content, $intent, $course]);
}

if (!is_post()) {
    $st = db()->prepare('SELECT id, sender, content, created_at FROM chat_messages WHERE user_id = ? ORDER BY id DESC LIMIT 60');
    $st->execute([$uid]);
    $rows = array_reverse($st->fetchAll());
    if (!$rows) {
        chat_store($uid, 'bot', chat_greeting($user, chat_record($user)), 'greeting');
        $st->execute([$uid]);
        $rows = array_reverse($st->fetchAll());
    }
    api_out(['ok' => true, 'messages' => array_map(fn($r) => [
        'id' => (int) $r['id'], 'sender' => $r['sender'], 'content' => $r['content'], 'at' => $r['created_at'],
    ], $rows)]);
}

$body = api_body();
if (($body['action'] ?? '') === 'clear') {
    db()->prepare('DELETE FROM chat_messages WHERE user_id = ?')->execute([$uid]);
    api_out(['ok' => true]);
}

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

// the course the bot talked about last, so follow-ups ("and its attendance?") stay on the same course
$st = db()->prepare("SELECT course_code, intent FROM chat_messages WHERE user_id = ? AND sender = 'bot' AND (intent IS NULL OR intent <> 'language_rejected') ORDER BY id DESC LIMIT 1");
$st->execute([$uid]);
$previous = $st->fetch() ?: [];
$last = $previous['course_code'] ?? null;

// Academic context may be shared automatically only after server-side authorization.
$llmConfig = $GLOBALS['SPP_CONFIG']['chatbot_llm'] ?? [];
$academicAuthorized = ($llmConfig['academic_context_enabled'] ?? false) === true
    && ($llmConfig['academic_context_automatic_authorized'] ?? false) === true;
$result = chat_reply($user, $message, chat_record($user), $last, $academicAuthorized, $previous['intent'] ?? null);
chat_store($uid, 'user', $message);
chat_store($uid, 'bot', $result['reply'], $result['intent'], $result['course']);
api_out(['ok' => true, 'reply' => $result['reply'], 'intent' => $result['intent'], 'choices' => $result['choices'] ?? [],
    'llm_routed' => ($result['llm_routed'] ?? false) === true,
    'llm_generated' => ($result['llm_generated'] ?? false) === true
        || (chat_ollama_selected() && in_array($result['intent'], ['faq_llm', 'model_plan_llm'], true))]);
