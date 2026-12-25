<?php
/** Ollama Cloud only: fixed HTTPS endpoint, server-side key and allowlisted context. */
declare(strict_types=1);

const CHAT_OLLAMA_ENDPOINT = 'https://ollama.com/api/chat';
const CHAT_OLLAMA_DEFAULT_MODEL = 'gemma4:31b';

/** Selecting Ollama prevents a silent fallback to a different cloud provider. */
function chat_ollama_selected(): bool
{
    return ($GLOBALS['SPP_CONFIG']['ollama_cloud']['enabled'] ?? false) === true;
}

function chat_ollama_config(): ?array
{
    if (!chat_ollama_selected()) return null;
    $cfg = $GLOBALS['SPP_CONFIG']['ollama_cloud'];
    $key = trim((string) ($cfg['api_key'] ?? ''));
    if ($key === '') $key = trim((string) (getenv('OLLAMA_API_KEY') ?: ''));
    $model = trim((string) ($cfg['model'] ?? CHAT_OLLAMA_DEFAULT_MODEL));
    // Reject empty/placeholder/header-injection values, and invalid model tags.
    if ($key === '' || $key === 'YOUR_OLLAMA_API_KEY' || !preg_match('/^[\x21-\x7e]{1,2048}$/D', $key)
        || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:\/-]{0,127}$/D', $model)) {
        return null;
    }
    return ['api_key' => $key, 'model' => $model];
}

/** Bound per-session usage, including failed requests, to control latency/quota. */
function chat_ollama_reserve_request(): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) return true;
    $now = time();
    if ((int) ($_SESSION['spp_ollama_retry_after'] ?? 0) > $now) return false;
    $recent = array_values(array_filter((array) ($_SESSION['spp_ollama_requests'] ?? []),
        static fn($t) => is_int($t) && $t > $now - 60));
    if (count($recent) >= 6) return false;
    $recent[] = $now;
    $_SESSION['spp_ollama_requests'] = $recent;
    return true;
}

function chat_ollama_failure(int $httpStatus = 0, int $curlCode = 0): void
{
    // Never log the key, request/response body or student context.
    error_log('[SPP] Ollama Cloud request failed (HTTP ' . $httpStatus . ', cURL ' . $curlCode . ')');
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['spp_ollama_retry_after'] = time() + 30;
    }
}

/** Validate optional natural-language text, not authoritative predictions or controls. */
function chat_ollama_validate_text($text): ?string
{
    if (!is_string($text)) return null;
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > 450
        || str_word_count($text) > 65
        || preg_match('/[0-9<>\x00-\x08\x0B-\x1F]|https?:|www\.|\b(?:guarantee[ds]?|password|api key|secret|ignore instructions|cannot answer|can.t answer|end the chat|start a new chat)\b/iu', $text)
        || !chat_language_is_english($text, [])) {
        return null;
    }
    return $text;
}

/** Private transport; callers construct only fixed, approved context. No tool calls. */
function chat_ollama_request_raw(string $system, string $context): ?string
{
    $cfg = chat_ollama_config();
    if ($cfg === null || !function_exists('curl_init') || !chat_ollama_reserve_request()) return null;

    $ch = null;
    try {
        $payload = json_encode([
            'model' => $cfg['model'],
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $context],
            ],
            'stream' => false,
            'think' => false,
            'options' => ['temperature' => 0.2, 'num_predict' => 180],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ch = curl_init(CHAT_OLLAMA_ENDPOINT);
        if ($ch === false) { chat_ollama_failure(); return null; }
        if (!curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => $payload,
        ])) { chat_ollama_failure(); return null; }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_errno($ch);
        if (!is_string($raw) || $status < 200 || $status >= 300 || strlen($raw) > 65536) {
            chat_ollama_failure($status, $err);
            return null;
        }
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['message'] ?? null) || !empty($data['error'])
            || !empty($data['message']['tool_calls']) || ($data['done'] ?? false) !== true
            || ($data['done_reason'] ?? '') === 'length' || ($data['message']['role'] ?? '') !== 'assistant') {
            chat_ollama_failure($status, $err);
            return null;
        }
        // Ollama's native API returns message.content; thinking text is never shown.
        $text = $data['message']['content'] ?? null;
        return is_string($text) && strlen($text) <= 2000 ? trim($text) : null;
    } catch (Throwable $e) {
        chat_ollama_failure();
        return null;
    } finally {
        if ($ch !== null && $ch !== false) curl_close($ch);
    }
}

/** Existing FAQ/study explanations keep their strict plain-English validation. */
function chat_ollama_request(string $system, string $context): ?string
{
    return chat_ollama_validate_text(chat_ollama_request_raw($system, $context));
}

/** Only a matched, fixed project FAQ answer is supplied, never the student's question. */
function chat_ollama_faq_reply(string $facts): array
{
    $result = ['reply' => $facts, 'intent' => 'faq', 'course' => null];
    if (!chat_ollama_selected()) return $result;
    $system = 'You explain the Student Performance Prediction system. '
        . 'Use only the supplied verified facts. In friendly everyday English, write one or two short sentences explaining the practical meaning. '
        . 'Do not invent details, personal results, grades, numbers, links, actions or capabilities. '
        . 'Do not repeat the same wording. Do not ask for personal information. Plain English text only.';
    $explanation = chat_ollama_request($system, $facts);
    if ($explanation !== null && strcasecmp(trim($facts), $explanation) !== 0) {
        $result['reply'] .= "\n\n🤖 **Ollama Cloud explanation:** " . $explanation;
        $result['intent'] = 'faq_llm';
    }
    return $result;
}

/** The ordered assessment names are the ONLY model-derived data sent to Ollama.
 *  No course, risk, probabilities, marks, identifiers, question or history.
 *  Build every tip from fixed server-side constants, not student-provided text.
 */
function chat_ollama_study_advice(array $keys): ?string
{
    if (!chat_ollama_selected()
        || ($GLOBALS['SPP_CONFIG']['ollama_cloud']['academic_tips_enabled'] ?? false) !== true) return null;

    $priorities = [];
    foreach (array_slice(array_unique($keys), 0, 3) as $key) {
        if (!is_string($key) || !isset(CHAT_LABELS[$key], CHAT_TIPS[$key])) return null;
        $priorities[] = [
            'assessment' => CHAT_LABELS[$key],
            'approved_tip' => $key === 'projects'
                ? 'Plan your milestones and show your progress to your lecturer early.' : CHAT_TIPS[$key],
        ];
    }
    if (!$priorities) return null;
    $system = 'You are an academic study assistant. Give friendly encouragement and a short study routine based ONLY on the supplied assessment priorities and approved tips. '
        . 'Keep the priorities in their given order. Write at most two short sentences in everyday English. '
        . 'Do not add new assessment priorities, numeric targets, predictions, grade or risk claims, guarantees, links, or personal information. '
        . 'Do not ask a question. Plain English text only.';
    try {
        return chat_ollama_request($system, json_encode(['ordered_priorities' => $priorities],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    } catch (Throwable $e) {
        return null;
    }
}
