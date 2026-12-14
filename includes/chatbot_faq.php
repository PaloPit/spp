<?php
/** Answers from includes/faq.json. No AI: it compares the topic words of the two questions. */

function chat_faq_words(string $text): array
{
    $skip = ['a','an','the','is','are','was','what','why','how','does','do','of','in','on','to','for','and','or','vs',
        'between','difference','my','i','you','me','can','please','tell','explain','define','about','this','there'];
    preg_match_all('/[a-z0-9]+/', strtolower($text), $m);
    $words = array_map(fn($w) => strlen($w) > 3 ? rtrim($w, 's') : $w, $m[0]);
    return array_values(array_unique(array_diff($words, $skip)));
}

function chat_faq_answer(string $message): ?string
{
    $user = chat_faq_words($message);
    // questions about the student's own record are left to the existing chatbot rules
    $personal = preg_match('/\b(my|mine|am i|i am)\b/i', $message) && !preg_match('/awaiting marks/i', $message);
    // Short prediction requests are personal even without the word "my".
    // Keep methodology questions (e.g. "How is the predicted final mark calculated?") in the FAQ.
    $request = strtolower(trim($message));
    $request = preg_replace('/^[^a-z0-9]+|[^a-z0-9]+$/u', '', $request) ?? $request;
    $request = preg_replace('/\s+/u', ' ', $request) ?? $request;
    $predictionRequest = preg_match('/^(?:(?:what is|what\'s|show me|tell me) )?(?:the |my )?(?:predicted final mark|predicted mark|predicted final grade|predicted grade|final mark|final grade)$/', $request);
    if (!$user || $personal || $predictionRequest) {
        return null;
    }
    $items = json_decode((string) @file_get_contents(__DIR__ . '/faq.json'), true) ?: [];
    $best = 0;
    $answer = null;
    foreach ($items as $item) {
        $q = $item['question'];
        // different ways to ask it: full, without (NLP), without "in NLP", just NLP, and the "also" list
        $forms = [$q, preg_replace('/\(.*?\)/', '', $q), preg_replace('/\bin (NLP|LLMs|text generation)\b/i', '', $q)];
        preg_match_all('/\((.*?)\)/', $q, $inside);
        foreach (array_merge($forms, $inside[1], $item['also'] ?? []) as $form) {
            $stored = chat_faq_words($form);
            if (!$stored) {
                continue;
            }
            $hits = 0;
            foreach ($user as $u) {
                foreach ($stored as $s) {
                    // allow small spelling differences in long words
                    if ($u === $s || (strlen($u) >= 6 && strlen($s) >= 6 && levenshtein($u, $s) <= 2)) {
                        $hits++;
                        break;
                    }
                }
            }
            $score = 2 * $hits / (count($user) + count($stored));
            if ($score > $best) {
                $best = $score;
                $answer = $item['answer'];
            }
        }
    }
    return $best >= 0.85 ? $answer : null;
}
