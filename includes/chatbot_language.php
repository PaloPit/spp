<?php
/** Local English-only input check; no API, network or student data is sent anywhere. */
declare(strict_types=1);

const CHAT_LANGUAGE_PROMPT = 'Sorry, I can only understand and respond in English. Please rephrase your question in English so I can assist you.';

/** English lexical evidence; generated from SCOWL (see chatbot_english_license.txt). */
function chat_english_words(): string
{
    static $words = null;
    if ($words !== null) {
        return $words;
    }
    // Keep the dictionary as a compact newline-delimited string instead of
    // allocating a large PHP hash table on shared hosting.
    $words = "\n";
    foreach ([1, 2] as $part) {
        $dictionary = @file_get_contents(__DIR__ . '/chatbot_english_words_' . $part . '.txt');
        if (!$dictionary) {
            error_log('[SPP] English chatbot vocabulary part ' . $part . ' is missing.');
            continue;
        }
        $words .= rtrim(str_replace("\r\n", "\n", $dictionary), "\n") . "\n";
    }
    // Common student shorthand, technical vocabulary and contractions.
    $extra = "i a b c d e f y n an and or the is am are was were be been being my me your you it its we our they he she their this that these those what which why how when where who can could should would will do does did not no yes for of to in on from at with about by as if then than have has had get got need want tell show please help hello hi hey hii heyy hye chatbot bot tq thanks thank okay ok yep yeah nope nah uh oh pls plz thx ty idk btw tbh asap lol wdym wat wanna gonna cant dont im ur u whats wheres hows ai ml ci nlp os cpu gpu spp gpa cgpa fyp oop sql mysql php python javascript dbms rdbms dsa apa api csv pdf knn svm rf jwt ui ux midterm coursework quiz quizzes quizz marks grades grade mark result results risk low medium high attendance predicted prediction final exam assignment assignments participation project projects lecturer advisor student academic course courses subject subjects semester sem enrollment enrolment enroll enrol study plan improve focus pass fail model based assessment assessments cancel never mind score scores percentage total average dashboard university weak weakest revision tutorial";
    $words .= str_replace(' ', "\n", $extra) . "\n";
    return $words;
}

/** Match exact course names/initials as identifiers, not as an exemption for whole questions. */
function chat_language_subject_parts(string $text, array $catalogue, bool &$identified): string
{
    $guides = spp_subject_tips_catalogue();
    $compact = preg_replace('/[.\s]+/u', '', trim($text, " ?!.\t\n")) ?? $text;
    foreach ($catalogue as $row) {
        $name = trim(mb_strtolower((string) ($row['name'] ?? '')));
        $code = trim(mb_strtolower((string) ($row['code'] ?? '')));
        if ($name !== '') {
            $initials = chat_plan_initials($name);
            if (in_array($compact, $initials, true)) {
                $identified = true;
                return '';
            }
            // A real course title can be written in a different language. Keep the
            // title neutral, while still checking any surrounding question.
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u';
            $text = preg_replace($pattern, ' ', $text, -1, $count) ?? $text;
            $identified = $identified || $count > 0;
        }
        if ($code !== '') {
            $guide = $guides[strtoupper($code)] ?? null;
            foreach (($guide['aliases'] ?? []) as $alias) {
                if ($compact === (preg_replace('/[.\s]+/u', '', mb_strtolower($alias)) ?? $alias)) {
                    $identified = true;
                    return '';
                }
            }
        }
    }
    // Preserve the system's normal handling of recognized AND unknown course codes.
    $text = preg_replace('/(?<![\p{L}\p{N}])[a-z]{4}\s*\d{4}(?![\p{L}\p{N}])/u', ' ', $text, -1, $count) ?? $text;
    $identified = $identified || $count > 0;
    return $text;
}

/**
 * Conservative lexical check for an English-only academic chat.
 * Distinctive non-English words and non-Latin text are rejected, including
 * code-mixed questions. English spelling mistakes and course identifiers
 * are allowed. No lexical detector can disambiguate all shared short words.
 */
function chat_language_is_english(string $message, array $catalogue = []): bool
{
    $text = mb_strtolower(trim(str_replace(['’', '‘'], "'", $message)));
    $identified = false;
    $text = chat_language_subject_parts($text, $catalogue, $identified);
    $text = chat_normalise($text);
    if (preg_match('/(?!\p{Latin})\p{L}/u', $text)) {
        return false;
    }
    if (!preg_match_all("/\p{L}+(?:'\p{L}+)*/u", $text, $matches)) {
        return $identified || (bool) preg_match('/\d/u', $text);
    }
    $tokens = $matches[0];
    // High-signal foreign words (especially Malay/Indonesian). Keep ambiguous
    // English loanwords such as "final", "class" and "no" neutral.
    static $foreign = null;
    if ($foreign === null) {
        $foreign = array_fill_keys(explode(' ', 'saya awak anda kamu korang kita mereka beliau dirinya aku kau engkau apakah adakah bagaimana macam macammana camne mcm cam mana kenapa mengapa berapa boleh bole blh bolehkah tolong bantu bantuan mahu hendak nak nk tak tidak bukan belum sudah dah telah jangan markah keputusan ramalan prestasi pelajar pensyarah akademik kursus subjek pembelajaran belajar peperiksaan pertengahan tugasan kuiz kehadiran penyertaan projek risiko tinggi rendah sederhana lulus gagal sekarang sangat yang dan dengan untuk dalam kepada daripada tentang punya kena perlu perluan macamne bagaimanakah terbaik tingkatkan meningkat perbaiki memperbaiki nilai kelas jadual apa ni tu ke lah lor sebab kerana terima kasih selamat pagi petang malam hai assalamualaikum haiya apakah gimana berapakah apakahnya banget nggak enggak gimana nilai ujian pelajaran mengerti sebutkan jelaskan rekomendasi terjemahkan bisakah apakahnya hola gracias quiero puedes podrías cuál cómo dónde cuándo necesito ayúdame ayudame buenos buenas días dias asignatura asignaturas calificación calificaciones notas riesgo répondre bonjour merci pourquoi quelle quelles quelqu’un pouvez voudrais besoin résultats risque bonsoir salut hallo guten danke bitte warum welche welcher welch mein meine meinen möchte kannst deutsch risiko oui non nein não sí merhaba teşekkür nasıl yardım obrigado obrigada você qual minha meu pontuação pergunta olá ciao grazie quale vorrei puoi buona buongiorno namaste kaise kya mera meri batao mujhe kitne kitna kaise shukriya salam shukran marhaba kayfa mumkin xin chào điểm của tôi học என்ன'), true);
    }
    // "ya" as a standalone response is Malay/Indonesian yes, not an English choice.
    if (count($tokens) === 1 && $tokens[0] === 'ya') {
        return false;
    }
    // APA (citation style) is a valid English academic acronym. Its lowercase
    // Malay meaning is not accepted as a question word.
    $allowApa = (bool) preg_match('/\bAPA\b/', $message);
    $words = chat_english_words();
    $known = 0;
    foreach ($tokens as $word) {
        if (isset($foreign[$word]) && !($word === 'apa' && $allowApa)) {
            return false;
        }
        if (str_contains($words, "\n" . $word . "\n")) {
            ++$known;
        } elseif (preg_match("/^(.+)'(?:s|re|ve|ll|d|m)$/u", $word, $m) && str_contains($words, "\n" . $m[1] . "\n")) {
            ++$known;
        }
    }
    // Short uncertain inputs are asked to rephrase rather than guessed. Longer
    // questions tolerate occasional unknown technical terms and misspellings.
    $total = count($tokens);
    return $total <= 2 ? $known === $total : $known / $total >= 0.75;
}

function chat_language_decline(): array
{
    return ['reply' => CHAT_LANGUAGE_PROMPT, 'intent' => 'language_rejected', 'course' => null];
}

/** Restore only pending interactive states after a language correction. */
function chat_language_retry_intent(?string $previousIntent): string
{
    return in_array($previousIntent, ['unrelated', 'subject_unenrolled', 'risk_subject_select', 'model_plan_select'], true)
        ? $previousIntent : 'language_rejected';
}
