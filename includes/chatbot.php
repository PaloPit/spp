<?php
/**
 * AI Academic Assistant - local academic logic with optional Ollama Cloud routing.
 *
 * Exact academic results come from the logged-in student's record and RiskModel.
 * Optional Ollama Cloud routes restricted academic questions and explains approved facts or study tips.
 *
 *   chat_reply($user, $message, $rec, $lastCourseCode) -> ['reply' => string, 'intent' => string, 'course' => ?string]
 *   chat_greeting($user, $rec)                         -> string
 *
 * Replies use **bold** and *"italic"* markers; the browser turns them into HTML after escaping (assets/student.js).
 */
declare(strict_types=1);

require_once __DIR__ . '/ml.php';
require_once __DIR__ . '/chatbot_general.php';
require_once __DIR__ . '/subject_tips.php';
require_once __DIR__ . '/chatbot_faq.php';
require_once __DIR__ . '/chatbot_context.php';
require_once __DIR__ . '/chatbot_flow.php';
require_once __DIR__ . '/chatbot_language.php';
require_once __DIR__ . '/chatbot_ollama.php';
require_once __DIR__ . '/chatbot_intent_llm.php';

const CHAT_KEYS = ['midterm', 'assignments', 'quizzes', 'participation', 'projects'];
const CHAT_LABELS = ['midterm' => 'Midterm', 'assignments' => 'Assignments', 'quizzes' => 'Quizzes', 'participation' => 'Participation', 'projects' => 'Projects'];
const CHAT_WEIGHTS = ['midterm' => 15, 'assignments' => 15, 'quizzes' => 10, 'participation' => 5, 'projects' => 30];
const CHAT_ICONS = ['midterm' => '📝', 'assignments' => '📑', 'quizzes' => '❓', 'participation' => '🙋', 'projects' => '🛠️'];
const CHAT_RISK_ICON = ['High Risk' => '🔴', 'Medium Risk' => '🟡', 'Low Risk' => '🟢'];
const CHAT_RISK_RANK = ['High Risk' => 0, 'Medium Risk' => 1, 'Low Risk' => 2];
const CHAT_PASS_BAR = 60;
const CHAT_ATT_BAR = 75;
const CHAT_TIPS = [
    'midterm' => 'Go back over the midterm questions you missed and ask your lecturer about the weak topics.',
    'assignments' => 'Catch up on any missing assignments and ask for an extension plan if needed.',
    'quizzes' => 'Practise with short quizzes regularly; revisit the concepts you got wrong.',
    'participation' => 'Join in more during classes and tutorials; even asking one question per class helps.',
    'projects' => 'Your project is worth 30% of the grade. Plan your milestones and show your progress to your lecturer early.',
];
const CHAT_MAX_LEN = 500;

// ---------------------------------------------------------------- small helpers
function chat_fmt(?float $v): string
{
    return $v === null ? '—' : rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
}

function chat_pct(float $p): string
{
    return number_format($p * 100, 1, '.', '') . '%';
}

function chat_label(array $co): string
{
    return $co['code'] . ' - ' . $co['name'];
}

/** Does the (lower-cased) message contain any of these as whole words? */
function chat_word(string $q, string ...$words): bool
{
    foreach ($words as $w) {
        if (preg_match('/\b' . preg_quote($w, '/') . '\b/u', $q)) {
            return true;
        }
    }
    return false;
}

function chat_has(string $q, string ...$phrases): bool
{
    foreach ($phrases as $p) {
        if (str_contains($q, $p)) {
            return true;
        }
    }
    return false;
}

/**
 * Detect advice words that are clearly about an everyday topic, not the
 * student's academic record. This prevents a single word such as "tips" from
 * hijacking the meaning of the whole message.
 */
function chat_is_nonacademic_advice(string $q): bool
{
    $asksForAdvice = chat_word($q, 'tips', 'tip', 'advice', 'recommendation', 'recommendations', 'suggestion', 'suggestions')
        || chat_has($q, 'what should i do', 'how can i deal', 'how do i handle', 'give me ideas');
    if (!$asksForAdvice) {
        return false;
    }

    $academicContext = chat_word($q, 'academic', 'assignment', 'assignments', 'course', 'courses', 'class', 'classes', 'college', 'university',
        'study', 'studying', 'exam', 'exams', 'quiz', 'quizzes', 'grade', 'grades', 'mark', 'marks', 'project', 'projects', 'lecturer',
        'professor', 'subject', 'semester', 'cgpa', 'gpa', 'attendance', 'revision', 'revise', 'homework', 'career', 'internship')
        || chat_has($q, 'my performance', 'my result', 'my results', 'my risk', 'my course', 'my subject');
    if ($academicContext) {
        return false;
    }

    // Common everyday topics make the user's intent explicit. The final
    // fallback also handles completely new topics through the configured LLM.
    return chat_word($q, 'monkey', 'animal', 'animals', 'pet', 'pets', 'dog', 'dogs', 'cat', 'cats', 'food', 'recipe', 'recipes',
        'travel', 'trip', 'holiday', 'weather', 'movie', 'movies', 'music', 'game', 'games', 'relationship', 'friend', 'friends',
        'car', 'house', 'plant', 'plants', 'fashion', 'news', 'joke', 'jokes');
}

function chat_normalise(string $msg): string
{
    $msg = mb_strtolower(trim($msg));
    $msg = str_replace(['’', '‘'], "'", $msg);
    $msg = preg_replace('/\s+/u', ' ', $msg) ?? $msg;

    // Common student shorthand and small spelling mistakes. These conservative
    // replacements improve intent matching without changing factual answers.
    $aliases = [
        '/\bpls\b|\bplz\b/u' => 'please',
        '/\bthx\b|\bty\b/u' => 'thanks',
        '/\bthats\b/u' => "that's",
        '/\bhowz\b/u' => "how's",
        '/\bu\b/u' => 'you',
        '/\bur\b/u' => 'your',
        '/\bim\b/u' => "i'm",
        '/\bcant\b/u' => 'cannot',
        '/\bwhats\b/u' => "what's",
        '/\bwanna\b/u' => 'want to',
        '/\bgonna\b/u' => 'going to',
        '/\btho\b/u' => 'though',
        '/\battendence\b|\battandance\b/u' => 'attendance',
        '/\bassignement\b/u' => 'assignment',
        '/\bquizes\b|\bquizz\b/u' => 'quiz',
        '/\bpredition\b|\bprediciton\b/u' => 'prediction',
        '/\blecturar\b|\blecutrer\b/u' => 'lecturer',
        '/\badvicer\b/u' => 'advisor',
    ];
    foreach ($aliases as $pattern => $replacement) {
        $msg = preg_replace($pattern, $replacement, $msg) ?? $msg;
    }
    return $msg;
}

/** Pick a safe conversational variant without changing factual content. */
function chat_variant(array $options): string
{
    if (!$options) return '';
    try {
        return (string) $options[random_int(0, count($options) - 1)];
    } catch (Throwable) {
        return (string) $options[array_rand($options)];
    }
}

function chat_worst(array $rec): ?array
{
    $c = $rec['courses'];
    usort($c, fn($a, $b) => CHAT_RISK_RANK[$a['risk']] <=> CHAT_RISK_RANK[$b['risk']]
        ?: $b['probs']['High Risk'] <=> $a['probs']['High Risk']);
    return $c[0] ?? null;
}

function chat_issues(array $co): array
{
    $out = [];
    foreach (CHAT_KEYS as $k) {
        if ($co['scores'][$k] < CHAT_PASS_BAR) {
            $out[] = CHAT_LABELS[$k] . ' is ' . chat_fmt($co['scores'][$k]) . '% (below ' . CHAT_PASS_BAR . '%; worth ' . CHAT_WEIGHTS[$k] . '% of the final grade)';
        }
    }
    if ($co['attendance'] !== null && $co['attendance'] < CHAT_ATT_BAR) {
        $out[] = 'Attendance is ' . chat_fmt($co['attendance']) . '% (below the ' . CHAT_ATT_BAR . '% requirement 🚨)';
    }
    return $out;
}

function chat_wellbeing(array $rec): array
{
    $n = [];
    if ($rec['stress'] !== null && $rec['stress'] >= 8) {
        $n[] = 'Reported stress is ' . $rec['stress'] . '/10';
    }
    if ($rec['sleep'] !== null && $rec['sleep'] < 6) {
        $n[] = 'Sleeps only ' . chat_fmt($rec['sleep']) . ' h per night';
    }
    return $n;
}

function chat_recs(array $co, array $rec): array
{
    $a = [];
    if ($co['risk'] === 'High Risk') {
        $a[] = ['🚨', 'Act now', 'The system sees a high chance of ending with a D or F in this course. Talk to your lecturer and your academic advisor this week.'];
    } elseif ($co['risk'] === 'Medium Risk') {
        $a[] = ['⚠️', 'Stay focused', 'You are on track to pass, but narrowly. Use the time before the final exam to lift your weakest areas.'];
    }
    $keys = CHAT_KEYS;
    usort($keys, fn($x, $y) => $co['scores'][$x] <=> $co['scores'][$y]);
    foreach ($keys as $k) {
        if ($co['scores'][$k] < CHAT_PASS_BAR) {
            $a[] = [CHAT_ICONS[$k], 'Improve ' . CHAT_LABELS[$k], CHAT_LABELS[$k] . ' is ' . chat_fmt($co['scores'][$k]) . '% (' . CHAT_WEIGHTS[$k] . '% of your grade). ' . CHAT_TIPS[$k]];
        }
    }
    if ($co['attendance'] !== null && $co['attendance'] < CHAT_ATT_BAR) {
        $a[] = ['📌', 'Attend upcoming sessions', 'Attendance is ' . chat_fmt($co['attendance']) . '%, below ' . CHAT_ATT_BAR . '%. Attend upcoming sessions and ask your lecturer about missed material.'];
    }
    foreach (chat_wellbeing($rec) as $n) {
        $a[] = ['💬', 'Look after yourself', $n . '. Student services and your advisor can help.'];
    }
    if (!$a) {
        $a[] = ['✅', 'Great job!', 'Your assessments look strong and the model predicts a comfortable pass. Keep it up!'];
    }
    return $a;
}

function chat_estimate_note(): string
{
    $mae = RiskModel::active()->publicInfo()['metrics']['score_regression']['mae'] ?? null;
    return "This is an estimate: the final exam (25% of the grade) isn't known yet"
        . ($mae !== null ? ", so the predicted mark is typically off by about ±" . chat_fmt((float) $mae) . ' marks' : '') . '.';
}

/** Return the minimum final-exam mark needed for a target total, using the active model weights. */
function chat_required_final(array $co, RiskModel $model, float $target): array
{
    $coursework = $model->actualTotal($co['scores'], 0.0);
    $needed = round(($target - $coursework) / 0.25, 1);
    return ['coursework' => $coursework, 'needed' => $needed, 'maximum' => round($coursework + 25, 1)];
}

function chat_score_line(array $co, string $k, array $cohort): string
{
    $v = $co['scores'][$k];
    return '**' . CHAT_LABELS[$k] . ':** ' . chat_fmt($v) . '% (' . CHAT_WEIGHTS[$k] . '% of the grade; cohort average '
        . chat_fmt($cohort[$k] ?? null) . '%) ' . ($v >= CHAT_PASS_BAR ? '✓' : '⚠️ below ' . CHAT_PASS_BAR . '%');
}

/** The course the message is about: one named in it, else the one discussed last, else null. */
function chat_named_course(string $q, array $rec): ?array
{
    $squash = fn(string $s) => preg_replace('/[\s\-_]+/', '', $s);
    foreach ($rec['courses'] as $c) {
        $code = mb_strtolower($c['code']);
        $name = mb_strtolower($c['name']);
        if (str_contains($q, $code) || str_contains($squash($q), $squash($code)) || ($name !== '' && str_contains($q, $name))) {
            return $c;
        }
    }
    // Also resolve via subject catalogue aliases (e.g. "ML" -> BAXI2223 Machine Learning)
    if ($sub = spp_find_subject_tip($q)) {
        foreach ($rec['courses'] as $c) {
            if (strcasecmp($c['code'], $sub['code']) === 0) {
                return $c;
            }
        }
    }
    return null;
}

/**
 * Resolves a subject from the query against the subject tips catalogue AND the student's own record.
 */
function chat_resolve_subject(string $q, ?array $rec): ?array
{
    // 1. Try finding via the catalogue
    $sub = spp_find_subject_tip($q);
    if ($sub !== null) {
        return $sub;
    }

    // 2. Try matching against the student's own enrolled/pending courses
    if ($rec) {
        $all = array_merge($rec['courses'] ?? [], $rec['pending'] ?? []);
        $squash = fn(string $s) => preg_replace('/[\s\-_]+/', '', mb_strtolower($s));
        $qSquash = $squash($q);

        foreach ($all as $c) {
            $code = mb_strtolower($c['code'] ?? '');
            $name = mb_strtolower($c['name'] ?? '');
            if ($code !== '' && (str_contains($q, $code) || str_contains($qSquash, $squash($code)))) {
                return spp_find_subject_tip($c['code']) ?? [
                    'code' => $c['code'],
                    'name' => $c['name'],
                    'short' => $c['code'],
                    'icon' => '📘',
                    'summary' => 'Enrolled course: ' . $c['name'],
                    'topics' => [],
                    'study_tips' => ['Review lecture slides regularly and practice assignments.'],
                    'exam_tips' => ['Work through past-year questions.'],
                    'aliases' => [$code, $name],
                ];
            }
            if ($name !== '' && str_contains($q, $name)) {
                return spp_find_subject_tip($c['code']) ?? [
                    'code' => $c['code'],
                    'name' => $c['name'],
                    'short' => $c['code'],
                    'icon' => '📘',
                    'summary' => 'Enrolled course: ' . $c['name'],
                    'topics' => [],
                    'study_tips' => ['Review lecture slides regularly and practice assignments.'],
                    'exam_tips' => ['Work through past-year questions.'],
                    'aliases' => [$code, $name],
                ];
            }
        }
    }

    return null;
}

/**
 * Formats comprehensive academic details of a specific subject for the logged-in student.
 */
function chat_format_subject_details(array $user, array $sub, ?array $enrolled, ?array $pending, ?array $rec): string
{
    $code = $sub['code'];
    $name = $sub['name'];
    $icon = $sub['icon'] ?? '📚';
    $short = $sub['short'] ?? $code;
    $summary = $sub['summary'] ?? '';
    $studyTip = $sub['study_tips'][0] ?? '';
    $examTip = $sub['exam_tips'][0] ?? '';

    // CASE 1: Student is enrolled and coursework marks are recorded!
    if ($enrolled !== null) {
        $lecturer = $enrolled['lecturer'] ?: 'Not assigned yet';
        $sem = $enrolled['semester'] ?: 'Current Semester';
        $risk = $enrolled['risk'];
        $riskIcon = CHAT_RISK_ICON[$risk] ?? '⚪';
        $predTotal = chat_fmt($enrolled['predictedTotal']);
        $predGrade = $enrolled['predictedGrade'];
        $cohort = RiskModel::active()->publicInfo()['cohortMeans'];

        $r = "$icon **Subject Academic Details: $code – $name**\n";
        $r .= "----\n";
        $r .= "👨‍🏫 **Lecturer:** $lecturer\n";
        $r .= "📅 **Semester:** $sem\n";
        $r .= "🎯 **Predicted Risk Status:** $riskIcon **$risk** (Predicted Final: **$predTotal / 100**, Grade **$predGrade**)\n";
        $r .= "• Chance of D/F: **" . chat_pct($enrolled['probs']['High Risk']) . "** · C: **" . chat_pct($enrolled['probs']['Medium Risk']) . "** · A/B: **" . chat_pct($enrolled['probs']['Low Risk']) . "**\n\n";

        $r .= "📊 **Your Assessment Breakdown:**\n";
        foreach (CHAT_KEYS as $k) {
            $score = $enrolled['scores'][$k];
            $ic = CHAT_ICONS[$k];
            $lbl = CHAT_LABELS[$k];
            $wt = CHAT_WEIGHTS[$k];
            $cMean = chat_fmt($cohort[$k] ?? null);
            $status = $score >= CHAT_PASS_BAR ? '✓' : '⚠️ below 60%';
            $r .= "• $ic **$lbl:** " . chat_fmt($score) . "% (Weight: {$wt}% · Cohort avg: {$cMean}%) $status\n";
        }

        if ($enrolled['attendance'] !== null) {
            $att = $enrolled['attendance'];
            $attStatus = $att >= CHAT_ATT_BAR ? '✓ Meets university 75% requirement' : '⚠️ Below university 75% requirement 🚨';
            $r .= "• 📅 **Attendance:** " . chat_fmt($att) . "% ($attStatus)\n";
        }

        if ($enrolled['final'] !== null) {
            $r .= "• 🏁 **Final Exam:** " . chat_fmt($enrolled['final']) . "% → **Actual Total:** " . chat_fmt($enrolled['actualTotal']) . " / 100 (Grade **{$enrolled['actualGrade']}**)\n";
        }

        // Diagnostics / Drivers
        $issues = chat_issues($enrolled);
        $d = $enrolled['drivers'] ?? [];
        $up = array_slice(array_values(array_filter($d, fn($x) => $x['push'] > 0.15)), 0, 2);
        $down = array_reverse(array_slice(array_values(array_filter($d, fn($x) => $x['push'] < -0.15)), -2));

        $r .= "\n🔎 **Diagnostic & Risk Drivers:**\n";
        if ($issues) {
            foreach ($issues as $issue) {
                $r .= "• ⚠️ $issue\n";
            }
        }
        if ($up) {
            foreach ($up as $x) {
                $r .= "• 📉 **{$x['label']}** ({$x['value']}%) is lower than cohort average ({$x['cohortMean']}%), pushing risk up.\n";
            }
        }
        if ($down) {
            foreach ($down as $x) {
                $r .= "• 📈 **{$x['label']}** ({$x['value']}%) is helping keep your risk down.\n";
            }
        }
        if (!$issues && !$up && !$down) {
            $r .= "• All your recorded marks are steady and on track with the cohort average. Keep up the good work!\n";
        }

        $r .= "\n💡 **Subject Strategy & Advice:**\n";
        if ($studyTip) $r .= "• **Strategy:** $studyTip\n";
        if ($examTip) $r .= "• **Exam Advice:** $examTip\n";

        $r .= "\n💬 *Ask \"Tips for $short\" for the full syllabus revision guide, or try \"What if I score 85 in projects?\" to simulate your grade!*";
        return $r;
    }

    // CASE 2: Student is enrolled, but coursework marks are pending!
    if ($pending !== null) {
        $lecturer = $pending['lecturer'] ?: 'Not assigned yet';
        $sem = $pending['semester'] ?: 'Current Semester';

        $r = "$icon **Subject Academic Details: $code – $name**\n";
        $r .= "----\n";
        $r .= "👨‍🏫 **Lecturer:** $lecturer\n";
        $r .= "📅 **Semester:** $sem\n";
        $r .= "⏳ **Enrollment Status:** Registered · Coursework Marks Pending\n\n";

        $r .= "You are officially enrolled in this course for **Semester $sem**. Your lecturer (**$lecturer**) has not submitted coursework marks or attendance yet.\n\n";
        $r .= "As soon as your marks (midterm, assignments, quizzes, participation, projects) are entered, your AI risk prediction, performance radar, and grade projections will appear here.\n\n";

        if ($summary) {
            $r .= "📖 **Course Overview:**\n$summary\n\n";
        }

        if ($studyTip) {
            $r .= "💡 **Preparation Tip:** $studyTip\n";
        }
        if ($examTip) {
            $r .= "📝 **Exam Focus:** $examTip\n";
        }

        $r .= "\n💬 *Ask \"Tips for $short\" to see the full list of syllabus topics and revision strategies while awaiting your marks!*";
        return $r;
    }

    // CASE 3: Student is NOT enrolled in this course!
    $sem = $GLOBALS['SPP_CONFIG']['default_semester'] ?? '2026/1';
    $matric = $user['user_id'] ?? 'Student';

    $r = "$icon **Subject Information: $code – $name**\n";
    $r .= "----\n";
    $r .= "ℹ️ **Enrollment Status:** You are **not enrolled** in this subject for Semester $sem.\n\n";

    if ($summary) {
        $r .= "📖 **Subject Overview:**\n$summary\n\n";
    }

    if (!empty($sub['topics'])) {
        $r .= "📚 **Core Topics Covered:**\n";
        foreach (array_slice($sub['topics'], 0, 4) as $top) {
            $r .= "• $top\n";
        }
        $r .= "\n";
    }

    $r .= "💡 **Taking this subject this semester?**\n";
    $r .= "Would you like to enroll in **$code**? Open **Enroll Course** to choose your class and confirm enrollment. Once your lecturer enters marks, your prediction will be available.\n\n";

    if ($studyTip) {
        $r .= "🎯 **Study Tip:** $studyTip\n";
    }

    $r .= "\n💬 *Ask \"Tips for $short\" if you'd like to read the comprehensive subject study guide!*";
    return $r;
}

// ---------------------------------------------------------------- greeting
function chat_greeting(array $user, ?array $rec): string
{
    $first = explode(' ', trim($user['full_name']))[0] ?: 'there';
    $g = "Hi $first! 👋 I'm your AI Academic Assistant. ";
    if ($rec && $rec['courses']) {
        $n = count(array_filter($rec['courses'], fn($c) => $c['risk'] !== 'Low Risk'));
        $g .= 'Your overall predicted risk is **' . $rec['risk'] . '**';
        $g .= $n > 0
            ? " with **$n course(s)** needing attention. Ask me *\"What is my problematic course?\"*, *\"Tips for each subject\"*, or *\"How can I improve?\"*!"
            : '. All your courses look on track! Ask me about your marks, subject tips, or how the prediction works.';
    } elseif ($rec && !empty($rec['pending'])) {
        $g .= "You're enrolled in " . count($rec['pending']) . " course(s) and your lecturer hasn't entered your marks yet. Meanwhile I can answer questions about your subjects and this system.";
    } else {
        $g .= "You haven't enrolled in a course yet. Use **Enroll Course** in the menu. I can still answer questions about available subjects and this system.";
    }
    return $g . "\n\nPlease ask your questions in English.";
}

// ---------------------------------------------------------------- main entry
/**
 * @param array|null $rec the student's own record from rec_build() (null = no marks yet)
 */
function chat_reply(array $user, string $message, ?array $rec, ?string $lastCourse = null, bool $academicAuthorized = false, ?string $previousIntent = null, ?array $catalogue = null): array
{
    $catalogue ??= chat_flow_catalogue();
    if (!chat_language_is_english($message, $catalogue)) {
        return chat_language_decline();
    }
    $result = chat_flow_reply($user, $message, $rec, $lastCourse, $academicAuthorized, $catalogue, $previousIntent);
    // Add a friendly opening to local predicted-grade answers only.
    // Do not duplicate an accepted LLM introduction or touch risk-only,
    // pending enrollment, unavailable-data, or conversation-control responses.
    if (($result['intent'] ?? '') === 'final'
        && ($result['llm_generated'] ?? false) !== true
        && !chat_word(chat_normalise($message), 'risk', 'risks')
        && str_starts_with($result['reply'], '🎯 **')
        && str_contains($result['reply'], 'predicted final mark')) {
        $intro = empty($result['course'])
            ? 'Here are your predicted final grades based on your current coursework performance.'
            : 'Here is your predicted final grade based on your current coursework performance.';
        $result['reply'] = $intro . "\n\n" . $result['reply'];
    }
    return $result;
}

function chat_reply_local(array $user, string $message, ?array $rec, ?string $lastCourse = null, bool $academicAuthorized = false): array
{
    $q = chat_normalise($message);
    $name = explode(' ', trim($user['full_name']))[0] ?: 'there';
    $hasData = $rec !== null && !empty($rec['courses']);
    $model = RiskModel::active();
    $info = $model->publicInfo();
    $cohort = $info['cohortMeans'];
    $pendingList = $rec['pending'] ?? [];
    $noData = $pendingList
        ? '⏳ You are enrolled in ' . implode(', ', array_map(fn($c) => '**' . chat_label($c) . '**', $pendingList)) . ', but your lecturer has not entered your marks yet. Once they do, I can explain your risk, predicted mark and more.'
        : "📚 You are not enrolled in any course with marks yet (ID: **{$user['user_id']}**). Use **Enroll Course** in the menu to enroll; your lecturer then enters your marks and I can analyse them.";
    $out = fn(string $reply, string $intent, ?array $co = null) => ['reply' => $reply, 'intent' => $intent, 'course' => $co['code'] ?? null];

    // which course is this about?
    $named = $hasData ? chat_named_course($q, $rec) : null;
    $ctx = null;
    if ($hasData && !$named && $lastCourse) {
        foreach ($rec['courses'] as $c) {
            if (strcasecmp($c['code'], $lastCourse) === 0) {
                $ctx = $c;
            }
        }
    }
    $co = $named ?? $ctx ?? ($hasData ? chat_worst($rec) : null);
    $pinned = $named !== null || $ctx !== null;   // the student chose / was already discussing this course
    $words = count(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY));

    // 0. safety first - never route a distress message to a study tip
    if (preg_match('/kill myself|suicid|end my life|want to die|wanna die|self.?harm|hurt myself|don\'?t want to (live|be here)|no reason to live|better off dead|end it all/u', $q)) {
        return $out("💙 I'm really sorry you're feeling this much pain, **$name**. You don't have to carry it alone, and it matters more than any grade.\n\n"
            . "Please reach out to someone right now:\n"
            . "• If you might act on these thoughts or are in danger: call **999**\n"
            . "• **Befrienders Kuala Lumpur:** 03-7627 2929\n"
            . "• **MIASA Crisis Helpline:** 1-800-18-0066 (free)\n"
            . "• **Talian Kasih:** 15999\n\n"
            . "Is there someone near you, a friend, family member, your academic advisor or the campus counselling centre, you can tell or sit with right now? I'm here too, but they can be with you in person.", 'crisis');
    }

    // CGPA is outside this system: it predicts risk and marks per course only
    if (chat_word($q, 'cgpa', 'gpa')) {
        return $out('Sorry, I cannot answer this question. This is a student performance prediction system and it does not have your CGPA. Ask "What is my risk level?" instead.', 'cgpa');
    }

    // 1. the bot can read, never change, the data
    if (preg_match('/\b(change|edit|update|fix|raise|increase|delete|remove|set|modify)\b.{0,25}\b(my )?(marks?|scores?|grades?|attendance|records?|results?)\b/u', $q)
        && !preg_match('/\b(if|what if|suppose)\b/u', $q)) {
        return $out("🔒 I can only **read** your records, never change them. Marks and attendance are entered by your lecturer. If you think something is wrong, please contact **" . ($co['lecturer'] ?? 'your lecturer') . '** or your academic advisor' . ($rec && $rec['advisorName'] ? ' (' . $rec['advisorName'] . ')' : '') . '.', 'readonly');
    }

    // Standalone greetings and polite conversation use the same strict rules.
    if ($social = chat_flow_smalltalk($q, $lastCourse)) return $social;

    // 3. who are you / what can you do
    if (chat_has($q, 'who are you', 'what are you', 'what can you do', 'your name', 'what do you do') || ($words <= 2 && chat_word($q, 'help', 'menu'))) {
        return $out("🤖 I'm the **AI Academic Assistant** for this system. I read **your own** marks and the early-warning model's prediction and explain them in plain language. I can tell you:\n"
            . "• your **problematic course** and **risk level**\n• **why** the model predicted it\n• your **predicted final mark**\n• each assessment: midterm, assignments, quizzes, participation, projects\n• **attendance**, your **advisor** and **lecturer**\n• **what-if** scenarios, e.g. *\"What if I score 80 in projects?\"*\n• **study tips for each subject** (NLP, ML, AI, Algorithms, OOP, OS, Maths, CI, PM, Graphics)\n• **how to improve** and study habits\n\n💬 I can answer questions about this system and its available subjects only.\n\nI can't change any data.", 'about');
    }

    // 4. stress / feeling overwhelmed (before study tips)
    if (chat_has($q, 'overwhelm', 'burnout', 'burnt out', 'burned out', 'anxious', 'anxiety', 'depress', 'give up', 'giving up', "can't cope", 'cannot cope', 'panic', 'hopeless', 'so stressed', 'very stressed', "can't take it", 'feel like failing', 'feel like a failure')
        || (chat_word($q, 'stressed', 'stress') && chat_has($q, 'i am', "i'm", 'i feel', 'so ', 'very ', 'too '))) {
        $r = "💙 That sounds really heavy, **$name**, and it's okay to feel that way. Struggling with a course doesn't define you.\n\n"
            . "A few small steps:\n• Pick **one** thing for today, not everything at once.\n• Take a proper break and aim for 7+ hours of sleep.\n• Talk to your **academic advisor**" . ($rec && $rec['advisorName'] ? ' (' . $rec['advisorName'] . ')' : '') . ' or the campus counselling centre. They deal with this all the time.\n'
            . "• Support lines if you need to talk to someone: **Befrienders KL** 03-7627 2929 · **Talian Kasih** 15999 · **MIASA** 1-800-18-0066\n";
        if ($hasData && $rec['risk'] !== 'Low Risk') {
            $r .= "\nAnd the numbers aren't a verdict: the final exam is still ahead, and I can help you make a small plan. Just ask *\"How can I improve?\"*";
        }
        return $out($r, 'support', $pinned ? $co : null);
    }

    // Deliberately narrow model-plan intent: does not intercept exact grades, CGPA,
    // explicit what-if questions or unrelated sentences. The original question stays local.
    $planQuestion = trim(preg_replace('/^[^\p{L}]+/u', '', $q) ?? $q, " ?!.\t\n");
    $planCourse = null;
    if (preg_match('/^(?:model[- ]based study plan) for ([a-z]{4}[0-9]{4})$/', $planQuestion, $match)) {
        foreach ($rec['courses'] ?? [] as $candidate) {
            if (strcasecmp($candidate['code'], $match[1]) === 0) $planCourse = $candidate;
        }
        if (!$planCourse) return $out('No coursework marks found for that course in your own records.', 'model_plan');
        $planQuestion = 'model-based study plan';
    }
    if (in_array($planQuestion, ['model-based study plan', 'model based study plan', 'create a study plan based on my performance',
        'how can i improve', 'which assessment should i improve first', 'why am i at high risk',
        'why am i at high risk and how can i improve', 'what is my risk and how can i improve',
        'bagaimana saya boleh meningkatkan prestasi akademik saya'], true)) {
        if (!$hasData || !$co) return $out($noData, 'model_plan');
        return chat_model_plan_reply($model, $planCourse ?? $co, $academicAuthorized);
    }

    // Matched static FAQ; Ollama may explain only those fixed facts.
    if (!chat_final_target_request($q) && ($faq = chat_faq_answer($message))) {
        return chat_ollama_faq_reply($faq);
    }

    // Handle common multi-part questions before the single-intent branches.
    // This keeps a question such as "what is my risk and how do I improve?"
    // from returning only the first half of the answer.
    $asksRisk = chat_word($q, 'risk', 'prediction', 'danger')
        || chat_has($q, 'how am i doing', 'my performance', 'am i okay', 'am i ok');
    $asksPlan = chat_word($q, 'improve', 'better', 'advice', 'recommendation', 'plan', 'boost')
        || chat_has($q, 'how can i', 'what should i', 'what can i do');
    if ($hasData && $asksRisk && $asksPlan) {
        $p = $rec['probs'];
        $w = chat_worst($rec);
        $r = CHAT_RISK_ICON[$rec['risk']] . " Your overall predicted risk is **{$rec['risk']}** (mainly driven by "
            . ($w ? chat_label($w) : 'your recorded courses') . ").\n\n"
            . 'â€¢ High Risk: **' . chat_pct($p['High Risk']) . "**\n"
            . 'â€¢ Medium Risk: **' . chat_pct($p['Medium Risk']) . "**\n"
            . 'â€¢ Low Risk: **' . chat_pct($p['Low Risk']) . "**\n\n"
            . chat_variant([
                'Here is a practical next step:',
                'To act on that result, start with this plan:',
                'The most useful response is to pair the prediction with an action plan:',
            ]) . "\n";
        foreach (array_slice(chat_recs($co, $rec), 0, 3) as $i => [$ic, $title, $description]) {
            $r .= ($i + 1) . ". $ic **$title:** $description\n";
        }
        return $out($r . "\n" . chat_estimate_note(), 'risk_improve', $w);
    }

    // 5. required final mark: "what do I need in the final to pass/get a B?"
    // This is deliberately calculated from the same weights used by the model,
    // rather than from the model's predicted mark.
    if (chat_final_target_request($q)) {
        $target = 60.0; // D is the minimum passing cutoff in this system.
        $targetLabel = 'pass (60/100)';
        if (preg_match('/\b(?:get|achieve|reach|target|grade)\s+(?:an?\s+)?([abcdf])\b/u', $q, $m)) {
            $grade = strtoupper($m[1]);
            $cutoffs = ['A' => 90.0, 'B' => 80.0, 'C' => 70.0, 'D' => 60.0, 'F' => 0.0];
            $target = $cutoffs[$grade];
            $targetLabel = "grade $grade ($target/100)";
        }

        // A general target question covers all current enrollments, not the worst
        // course or the last course in chat history. Named-course routing still
        // passes a single-course record here.
        $semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? '2026/1');
        $courses = array_values(array_filter($rec['courses'] ?? [], fn($c) => $c['semester'] === $semester));
        $pending = array_values(array_filter($pendingList, fn($c) => $c['semester'] === $semester));
        $selected = $named ?? (preg_match('/\b(?:this|that|its|it)\b/u', $q) ? $ctx : null);
        if ($selected) {
            $courses = array_values(array_filter($courses, fn($c) => strcasecmp($c['code'], $selected['code']) === 0));
            $pending = [];
        }
        if (!$courses && !$pending) {
            return $out("📚 You are not enrolled in any matching subject for Semester $semester. Use **Enroll Course** to view available subjects.", 'required_final');
        }

        $sections = [];
        foreach ($courses as $course) {
            $need = chat_required_final($course, $model, $target);
            $answer = '📚 **' . chat_label($course) . "**\n";
            $answer .= "📊 Current coursework: **{$need['coursework']} / 75**\n";
            if ($need['needed'] <= 0) {
                $answer .= "✅ Final-exam target: **0%** for $targetLabel. You have already secured enough coursework marks for this target.";
            } elseif ($need['needed'] > 100) {
                $answer .= "⚠️ Even a 100% final would give you about **{$need['maximum']} / 100**, so **$targetLabel** is no longer mathematically reachable from the recorded marks. Please speak with your lecturer or advisor about your options.";
            } else {
                $answer .= "🎯 Final-exam target: **{$need['needed']}%**.";
            }
            if (isset($course['final'])) {
                $answer .= "\n📝 Recorded final-exam score: **" . chat_fmt((float) $course['final']) . "%**.";
            }
            $sections[] = $answer;
        }
        foreach ($pending as $course) {
            $sections[] = '📚 **' . chat_label($course) . "**\n⏳ Your coursework marks are not available yet. I can calculate your final-exam target once your lecturer enters them.";
        }
        $heading = "🎯 **Final-exam targets — Semester $semester**\n\nThe final exam is worth 25% of your grade. Target: **$targetLabel**.";
        $single = count($courses) === 1 && !$pending ? $courses[0] : null;
        return $out($heading . "\n\n" . implode("\n\n", $sections), 'required_final', $single);
    }

    // 5a. what-if: "what if I score 80 in projects?"
    if (chat_has($q, 'what if', 'if i ', 'suppose', 'what would happen', 'what happens if', 'how much do i need', 'how many marks')) {
        $scores = null;
        $set = [];
        if ($hasData && $co) {
            $scores = $co['scores'];
            $alias = ['midterm' => 'mid-?term|mid term', 'assignments' => 'assignments?|coursework', 'quizzes' => 'quizzes|quiz', 'participation' => 'participation', 'projects' => 'projects?'];
            foreach ($alias as $k => $re) {
                if (preg_match('/(?:' . $re . ')\D{0,18}?(\d{1,3}(?:\.\d+)?)/u', $q, $m)
                    || preg_match('/(\d{1,3}(?:\.\d+)?)\s*%?\s*(?:marks?\s*)?(?:in|for|on|to|at)?\s*(?:my |the )?(?:' . $re . ')/u', $q, $m)) {
                    $v = (float) $m[1];
                    if ($v >= 0 && $v <= 100) {
                        $scores[$k] = $v;
                        $set[] = $k;
                    }
                }
            }
        }
        if (!$hasData) {
            return $out($noData, 'whatif');
        }
        if ($set) {
            $p = $model->predict($scores);
            $changes = implode(', ', array_map(fn($k) => CHAT_LABELS[$k] . ' ' . chat_fmt($co['scores'][$k]) . '% → **' . chat_fmt($scores[$k]) . '%**', $set));
            $better = $p['predictedTotal'] - $co['predictedTotal'];
            return $out("🧪 **What-if for " . chat_label($co) . "**\n\n$changes\n\n"
                . '• Predicted final: **' . chat_fmt($p['predictedTotal']) . '** (grade **' . $p['predictedGrade'] . '**) vs now ' . chat_fmt($co['predictedTotal']) . ' (' . $co['predictedGrade'] . ")\n"
                . '• Risk: ' . CHAT_RISK_ICON[$p['risk']] . ' **' . $p['risk'] . '** (now ' . $co['risk'] . ")\n"
                . '• Chance of a D or F: **' . chat_pct($p['probs']['High Risk']) . '** (now ' . chat_pct($co['probs']['High Risk']) . ")\n\n"
                . ($better > 0.5 ? 'That would lift your predicted mark by about ' . chat_fmt($better) . ' marks. ' : ($better < -0.5 ? 'That would lower your predicted mark by about ' . chat_fmt(-$better) . ' marks. ' : 'That would barely change the prediction. '))
                . 'This is a model estimate, not a promise. Your real result depends on the final exam too.', 'whatif', $co);
        }
        return $out("🧪 I can try a scenario for you. Tell me which assessment and what mark, for example *\"What if I score 80 in projects?\"* or *\"What if my midterm was 70 and quizzes 85?\"*", 'whatif');
    }

    // 5a. subject tips: tips for each subject, all subjects, or a specific course
    $isTipsQuery = (bool) preg_match('/\b(tips?|guide|how to (study|pass|score|revise|prepare|master)|study (tips?|guide|plan)|advice|syllabus|revision)\b/u', $q);
    $askingAllSubjects = (bool) preg_match('/\b(each subject|each course|all subjects|all courses|every subject|every course|subject tips|course tips|list subjects|list courses|all tips)\b/u', $q);
    $askingMySubjects = (bool) preg_match('/\b(my (courses|subjects)|enrolled (courses|subjects)|courses i take|subjects i take)\b/u', $q);

    if ($askingAllSubjects || ($isTipsQuery && chat_word($q, 'subject', 'subjects', 'course', 'courses') && !chat_word($q, 'problem', 'problematic', 'weak', 'risk') && !$co)) {
        return $out(spp_all_subjects_summary(), 'subject_tips');
    }

    if ($isTipsQuery && $askingMySubjects && $rec && (!empty($rec['courses']) || !empty($rec['pending']))) {
        $enrolled = array_merge($rec['courses'] ?? [], $rec['pending'] ?? []);
        $r = "📚 **Study Tips for Your Enrolled Courses:**\n\n";
        foreach ($enrolled as $ec) {
            $sub = spp_find_subject_tip($ec['code'] ?? '') ?? spp_find_subject_tip($ec['name'] ?? '');
            if ($sub) {
                $r .= "{$sub['icon']} **{$sub['code']} – {$sub['name']}**\n";
                $r .= "  • **Strategy:** " . ($sub['study_tips'][0] ?? '') . "\n";
                $r .= "  • **Exam Tip:** " . ($sub['exam_tips'][0] ?? '') . "\n\n";
            }
        }
        $r .= "💬 *Ask \"Tips for [course code]\" for the complete in-depth guide on any of these!*";
        return $out($r, 'subject_tips');
    }

    // specific subject named in tips query, e.g. "tips for machine learning", "how to study nlp", "BAXI3413 tips"
    if ($matchedSub = spp_find_subject_tip($q)) {
        if ($isTipsQuery || chat_word($q, 'tips', 'tip', 'study', 'exam', 'pass', 'score', 'prepare', 'master', 'guide', 'learn')) {
            return $out(spp_format_subject_tip($matchedSub), 'subject_tips', ['code' => $matchedSub['code']]);
        }
    }

    // student asked for tips about the currently active course context ("give me tips for this course")
    if ($isTipsQuery && $co && (chat_has($q, 'this course', 'this subject', 'for it', 'for this', 'about it', 'here') || $pinned) && ($subCtx = spp_find_subject_tip($co['code'] ?? ''))) {
        return $out(spp_format_subject_tip($subCtx), 'subject_tips', $co);
    }

    // 5a-2. Subject Academic Details: when user types name/code of the subject or asks for subject details/status
    if ($resolvedSub = chat_resolve_subject($q, $rec)) {
        $subCode = $resolvedSub['code'];
        $enrolled = null;
        $pending = null;
        if ($rec) {
            foreach ($rec['courses'] ?? [] as $c) {
                if (strcasecmp($c['code'], $subCode) === 0) {
                    $enrolled = $c;
                    break;
                }
            }
            if ($enrolled === null) {
                foreach ($rec['pending'] ?? [] as $c) {
                    if (strcasecmp($c['code'], $subCode) === 0) {
                        $pending = $c;
                        break;
                    }
                }
            }
        }
        return $out(chat_format_subject_details($user, $resolvedSub, $enrolled, $pending, $rec), 'subject_detail', ['code' => $subCode]);
    }

    // 5a-3. Listing all enrolled subjects for the student
    if (chat_has($q, 'all my subjects', 'my subjects', 'all my courses', 'my courses', 'enrolled courses', 'enrolled subjects', 'what subjects', 'what courses', 'list my courses', 'list my subjects')
        && !chat_has($q, 'tips', 'guide', 'how to')) {
        if (!$hasData && empty($pendingList)) {
            return $out("📚 You are not currently enrolled in any subjects for this semester (ID: **{$user['user_id']}**). Use **Enroll Course** in the navigation menu to enroll in your subjects.", 'enrolled_subjects');
        }
        $sem = $rec['courses'][0]['semester'] ?? ($pendingList[0]['semester'] ?? 'Current');
        $r = "📚 **Your Enrolled Subjects for Semester $sem:**\n";
        $r .= "----\n";
        if (!empty($rec['courses'])) {
            foreach ($rec['courses'] as $i => $c) {
                $subTip = spp_find_subject_tip($c['code']);
                $ic = $subTip['icon'] ?? '📘';
                $r .= "$ic **" . ($i + 1) . ". {$c['code']} – {$c['name']}**\n";
                $r .= "   • **Lecturer:** " . ($c['lecturer'] ?: 'Not assigned') . "\n";
                $r .= "   • **Risk Level:** " . CHAT_RISK_ICON[$c['risk']] . " **{$c['risk']}** (Predicted: **" . chat_fmt($c['predictedTotal']) . "**, Grade **{$c['predictedGrade']}**)\n";
                if ($c['attendance'] !== null) {
                    $r .= "   • **Attendance:** " . chat_fmt($c['attendance']) . "%\n";
                }
                $r .= "\n";
            }
        }
        if (!empty($pendingList)) {
            $r .= "⏳ **Awaiting Coursework Marks (" . count($pendingList) . "):**\n";
            foreach ($pendingList as $pc) {
                $subTip = spp_find_subject_tip($pc['code']);
                $ic = $subTip['icon'] ?? '📘';
                $r .= "$ic **{$pc['code']} – {$pc['name']}** (Lecturer: " . ($pc['lecturer'] ?: 'Not assigned') . " · Marks pending)\n";
            }
            $r .= "\n";
        }
        $firstCode = $rec['courses'][0]['code'] ?? ($pendingList[0]['code'] ?? 'BAXI2223');
        $r .= "💡 *Type the name or code of any subject (e.g. \"$firstCode\") to see its full assessment breakdown and diagnosis!*";
        return $out($r, 'enrolled_subjects');
    }

    // Do this before the keyword-based academic advice handler. For example,
    // "today I saw a monkey, give me tips" should be answered as an everyday
    // question, not as a study-plan request just because it contains "tips".
    if (chat_is_nonacademic_advice($q)) return chat_flow_decline();

    // General knowledge, dates and arithmetic are outside the project-only route.
    // Retain local academic study guidance, not unrestricted general LLM requests.
    if (($g = chat_general($q)) && in_array($g['intent'], ['kb_study', 'kb_wellbeing'], true)) {
        return $out($g['reply'], $g['intent']);
    }

    // 6. how the model works / accuracy
    if (chat_has($q, 'how does', 'how do you', 'how accurate', 'accuracy', 'trust', 'model work', 'how is the prediction', 'how are you predicting', 'how reliable', 'trained on', 'what data', 'prediction model', 'your model', 'the model', 'this model') || chat_word($q, 'accurate')) {
        $m = $info['metrics']['holdout'] ?? null;
        $mn = stripos($info['algorithm'], 'random forest') !== false ? 'a random forest of ' . ($info['algorithm'] !== '' && preg_match('/\((\d+) trees\)/', $info['algorithm'], $tm) ? $tm[1] . ' decision trees' : 'decision trees')
            : (stripos($info['algorithm'], 'logistic') !== false ? 'logistic regression' : $info['algorithm']);
        return $out("🤖 **How the prediction works:** a machine-learning model ($mn) was trained on {$info['trainedRows']} past students. It looks at five marks you already have (midterm, assignments, quizzes, participation and projects) and estimates the chances of a High, Medium or Low risk (High = ends with a D or F, Medium = C, Low = A or B).\n\n"
            . ($m ? 'On students it had never seen it was right about **' . round($m['accuracy'] * 100) . '%** of the time and caught about **' . round($m['high_risk_recall'] * 100) . '%** of the students who went on to get a D or F. It also raises some false alarms, which is why it is an early warning and not a verdict. ' : '')
            . "It cannot know your final exam, so your effort from now on can change the outcome. Your gender, age and family background are deliberately **not** used.", 'model');
    }

    // 7. why this prediction
    if (chat_has($q, 'why', 'reason', 'explain', 'what affects', 'what is affecting', 'factor', 'driver', 'cause')) {
        if (!$hasData || !$co) {
            return $out($noData, 'why');
        }
        $d = $co['drivers'] ?? [];
        $up = array_slice(array_values(array_filter($d, fn($x) => $x['push'] > 0.15)), 0, 3);
        $down = array_reverse(array_slice(array_values(array_filter($d, fn($x) => $x['push'] < -0.15)), -2));
        $r = "🔎 **Why {$co['risk']} for " . chat_label($co) . "?**\n\n";
        if ($up) {
            $r .= "Pushing your risk **up**:\n" . implode("\n", array_map(fn($x) => '• 📉 **' . $x['label'] . '** ' . chat_fmt($x['value']) . '% vs cohort average ' . chat_fmt($x['cohortMean']) . '%', $up)) . "\n\n";
        }
        if ($down) {
            $r .= "Helping keep it **down**:\n" . implode("\n", array_map(fn($x) => '• 📈 **' . $x['label'] . '** ' . chat_fmt($x['value']) . '% vs cohort average ' . chat_fmt($x['cohortMean']) . '%', $down)) . "\n\n";
        }
        if (!$up && !$down) {
            $r .= "None of your marks stands far from the cohort average.\n\n";
        }
        return $out($r . 'Projects (30%) and the midterm (15%) carry the most weight, so they move the prediction the most.', 'why', $co);
    }

    // 8. predicted final mark / grade
    if (chat_has($q, 'final mark', 'final grade', 'predicted grade', 'predicted mark', 'predicted total', 'final result', 'final exam', 'what grade', 'my grade', 'will i pass', 'pass or fail', 'can i pass', 'am i going to pass', 'gpa') || chat_word($q, 'grade', 'cgpa', 'pass')) {
        if (!$hasData) {
            return $out($noData, 'final');
        }
        $list = $pinned || count($rec['courses']) === 1 ? [$co] : $rec['courses'];
        $r = '';
        foreach ($list as $c) {
            $r .= '🎯 **' . chat_label($c) . ':** predicted final mark about **' . chat_fmt($c['predictedTotal']) . ' / 100** (grade **' . $c['predictedGrade'] . '**). Chance of a D or F: **' . chat_pct($c['probs']['High Risk']) . "**.\n";
            if ($c['final'] !== null) {
                $r .= '🏁 **Actual result:** final exam ' . chat_fmt($c['final']) . '% → total **' . chat_fmt($c['actualTotal']) . ' / 100**, grade **' . $c['actualGrade'] . "**.\n";
            }
            $r .= "\n";
        }
        return $out($r . chat_estimate_note(), 'final', count($list) === 1 ? $list[0] : null);
    }

    // 9. best / strongest course
    if (chat_has($q, 'best course', 'best subject', 'strongest', 'doing well', 'doing best', 'good at', 'highest')) {
        if (!$hasData) {
            return $out($noData, 'best');
        }
        $c = $rec['courses'];
        usort($c, fn($a, $b) => $b['predictedTotal'] <=> $a['predictedTotal']);
        $r = "🌟 **Your strongest course is " . chat_label($c[0]) . '** (predicted ' . chat_fmt($c[0]['predictedTotal']) . ', ' . $c[0]['predictedGrade'] . ').';
        $strong = CHAT_KEYS;
        usort($strong, fn($x, $y) => $c[0]['scores'][$y] <=> $c[0]['scores'][$x]);
        return $out($r . ' Your best assessment there is **' . CHAT_LABELS[$strong[0]] . '** at ' . chat_fmt($c[0]['scores'][$strong[0]]) . '%. Keep that up! 👏', 'best', $c[0]);
    }

    // 10. advisor
    if (chat_word($q, 'advisor', 'adviser', 'advisors', 'counsellor', 'counselor', 'mentor')) {
        if ($rec && $rec['advisorName']) {
            return $out("🧑‍💼 Your academic advisor is **{$rec['advisorName']}** (ID {$rec['advisorId']}). They can help with study plans, course load, and anything that is affecting your studies. " . ($rec['risk'] === 'High Risk' ? 'Given your risk level, I recommend booking a meeting this week.' : 'It never hurts to check in early.'), 'advisor');
        }
        return $out("🧑‍💼 No academic advisor has been assigned to you yet. Please ask your faculty office, or contact your lecturer in the meantime.", 'advisor');
    }

    // 11. lecturer
    if (chat_word($q, 'lecturer', 'lecturers', 'teacher', 'professor', 'prof', 'instructor')) {
        if (!$hasData) {
            return $out($noData, 'lecturer');
        }
        $list = $pinned || count($rec['courses']) === 1 ? [$co] : $rec['courses'];
        return $out("👨‍🏫 **Your lecturer" . (count($list) > 1 ? 's' : '') . ":**\n" . implode("\n", array_map(fn($c) => '• ' . chat_label($c) . ' — **' . ($c['lecturer'] ?: 'not assigned') . '**', $list)), 'lecturer', count($list) === 1 ? $list[0] : null);
    }

    // 12. problematic course
    if (chat_word($q, 'problem', 'problematic', 'weak', 'weakest', 'struggling', 'struggle', 'failing', 'danger', 'worst', 'trouble')
        || (chat_word($q, 'subject', 'course', 'class', 'subjects', 'courses') && (chat_word($q, 'bad', 'risk', 'warning', 'low', 'help', 'which', 'issue', 'issues', 'status', 'tell') || chat_has($q, 'how is', 'what about', 'about my')))
        || chat_has($q, 'my subject', 'my course', 'my status')
        || $named !== null && $words <= 8 && !chat_word($q, 'attendance', 'lecturer', 'improve', 'marks')) {
        if (!$hasData) {
            return $out($noData, 'problem');
        }
        $probs = array_values(array_filter($rec['courses'], fn($c) => $c['risk'] !== 'Low Risk'));
        $list = $named ? [$named] : $probs;
        if (!$list) {
            return $out("🎉 **Great news, $name!** No problematic courses.\n\n" . implode("\n", array_map(fn($c) => '• **' . chat_label($c) . '** — Low Risk ✓, predicted ' . chat_fmt($c['predictedTotal']) . " ({$c['predictedGrade']})", $rec['courses'])) . "\n\nKeep up the steady routine! 🌟", 'problem');
        }
        $r = $named && $named['risk'] === 'Low Risk' ? '🟢 **' . chat_label($named) . "** is **On Track** (Low Risk).\n\n" : '⚠️ **Course' . (count($list) > 1 ? 's' : '') . ' needing attention (' . count($list) . "):**\n\n";
        foreach (array_values($list) as $i => $c) {
            $r .= CHAT_RISK_ICON[$c['risk']] . ' **' . ($i + 1) . '. ' . chat_label($c) . "** — {$c['risk']}\n• **Lecturer:** " . ($c['lecturer'] ?: '—') . "\n• **Predicted final:** " . chat_fmt($c['predictedTotal']) . " ({$c['predictedGrade']})\n";
            foreach (chat_issues($c) as $is) {
                $r .= "  - ⚠️ $is\n";
            }
            $r .= "\n";
        }
        $safe = array_filter($rec['courses'], fn($c) => !in_array($c, $list, true));
        if ($safe) {
            $r .= '🟢 **On track:** ' . implode(', ', array_map('chat_label', $safe)) . "\n\n";
        }
        return $out($r . '💡 Ask *"How can I improve?"* for a plan.', 'problem', count($list) === 1 ? $list[0] : null);
    }

    // 13. risk level
    if (chat_word($q, 'risk', 'level', 'prediction', 'predicted', 'safe') || chat_has($q, 'how am i doing', 'my performance', 'am i in danger', 'am i okay', 'am i ok')) {
        if (!$hasData) {
            return $out($noData, 'risk');
        }
        $p = $rec['probs'];
        $w = chat_worst($rec);
        $r = CHAT_RISK_ICON[$rec['risk']] . " Your overall predicted risk is **{$rec['risk']}** (decided by " . ($w ? chat_label($w) : 'your courses') . ").\n\n"
            . '• High Risk: **' . chat_pct($p['High Risk']) . "**\n• Medium Risk: **" . chat_pct($p['Medium Risk']) . "**\n• Low Risk: **" . chat_pct($p['Low Risk']) . "**\n\n";
        $r .= $rec['risk'] === 'High Risk' ? 'Please speak to your lecturer and advisor this week. ' : ($rec['risk'] === 'Medium Risk' ? 'You are on track to pass narrowly. A good moment to strengthen your weakest areas. ' : 'You are in a comfortable position. Keep it up. ');
        return $out($r . chat_estimate_note(), 'risk', $w);
    }

    // 14. a specific assessment
    $keyWords = ['midterm' => ['midterm', 'mid-term', 'mid term'], 'assignments' => ['assignment', 'coursework'], 'quizzes' => ['quiz'], 'participation' => ['participation', 'participate'], 'projects' => ['project']];
    foreach ($keyWords as $k => $ws) {
        if (chat_has($q, ...$ws)) {
            if (!$hasData || !$co) {
                return $out($noData, 'assessment');
            }
            $v = $co['scores'][$k];
            return $out(CHAT_ICONS[$k] . ' ' . chat_score_line($co, $k, $cohort) . "\n\n" . ($v < CHAT_PASS_BAR ? CHAT_TIPS[$k] : 'Good. Keep this up.') . "\n\n(Course: " . chat_label($co) . ')', 'assessment', $co);
        }
    }
    if (chat_has($q, 'marks', 'scores', 'my results', 'all my', 'overview', 'summary', 'breakdown')) {
        if (!$hasData || !$co) {
            return $out($noData, 'marks');
        }
        $r = '📊 **' . chat_label($co) . ":**\n" . implode("\n", array_map(fn($k) => '• ' . chat_score_line($co, $k, $cohort), CHAT_KEYS));
        if ($co['attendance'] !== null) {
            $r .= "\n• **Attendance:** " . chat_fmt($co['attendance']) . '% ' . ($co['attendance'] >= CHAT_ATT_BAR ? '✓' : '⚠️ below ' . CHAT_ATT_BAR . '%');
        }
        return $out($r, 'marks', $co);
    }

    // 15. attendance
    if (chat_word($q, 'attendance', 'absent', 'absence', 'barred', 'bar') || chat_has($q, 'miss class', 'missed class', 'skip class')) {
        if (!$hasData) {
            return $out('📅 The university requires at least **' . CHAT_ATT_BAR . '%** attendance. Missing too many sessions can lead to an exam bar.', 'attendance');
        }
        $list = $pinned || count($rec['courses']) === 1 ? [$co] : $rec['courses'];
        $lines = [];
        foreach ($list as $c) {
            if ($c['attendance'] === null) {
                $lines[] = '📅 No attendance has been recorded for ' . chat_label($c) . '.';
            } elseif ($c['attendance'] < CHAT_ATT_BAR) {
                $lines[] = '📅 ' . chat_label($c) . ': **' . chat_fmt($c['attendance']) . '%**, below the **' . CHAT_ATT_BAR . '%** requirement ⚠️. Attend all remaining sessions and contact **' . ($c['lecturer'] ?: 'your lecturer') . '** about missed material.';
            } else {
                $lines[] = '📅 ' . chat_label($c) . ': **' . chat_fmt($c['attendance']) . '%**, above the **' . CHAT_ATT_BAR . '%** requirement ✓';
            }
        }
        return $out(implode("\n\n", $lines) . "\n\n(The university requires at least " . CHAT_ATT_BAR . '%. Attendance is not used by the prediction model, because in the training data it made no difference, but it is still required.)', 'attendance', count($list) === 1 ? $list[0] : null);
    }

    // 16. how to improve
    if (chat_word($q, 'improve', 'better', 'tips', 'advice', 'recommend', 'recommendation', 'help', 'plan', 'boost') || chat_has($q, 'how can i', 'what should i', 'what can i do', 'how do i')) {
        if (!$hasData || !$co) {
            return $out("💡 **General tips:** plan a weekly timetable, review lecture notes within 24 hours, practise past questions, start projects early and ask your lecturer when stuck.\n\n📚 *You can also ask for subject study tips! Try: \"Tips for NLP\", \"Tips for Machine Learning\", or \"Tips for each subject\".*", 'improve');
        }
        $r = '💡 **Plan for ' . chat_label($co) . ":**\n\n";
        foreach (chat_recs($co, $rec) as $i => [$ic, $t, $dsc]) {
            $r .= ($i + 1) . ". $ic **$t:** $dsc\n";
        }
        if ($subTip = spp_find_subject_tip($co['code'] ?? '')) {
            $r .= "\n🎯 **Subject Study Strategy for " . $subTip['short'] . ":**\n"
                . "• " . $subTip['study_tips'][0] . "\n"
                . "• " . $subTip['exam_tips'][0] . "\n"
                . "*(Ask \"Tips for " . $subTip['short'] . "\" for the full syllabus guide)*\n";
        }
        if (!$pinned && count($rec['courses']) > 1) {
            $r .= "\n(This is your most at-risk course. Name another course to get its plan.)";
        }
        return $out($r, 'improve', $co);
    }

    // 17. study habits / wellbeing
    if (chat_word($q, 'study', 'revision', 'revise', 'stress', 'stressed', 'sleep', 'tired', 'motivation', 'motivated', 'exam', 'exams', 'focus', 'procrastinate', 'procrastination') || chat_has($q, 'time management')) {
        return $out("📖 **Study & wellbeing tips:**\n• Build a weekly timetable with short, focused sessions (25 min work + 5 min break).\n• Start with the heaviest-weighted work: projects (30%) and the final exam (25%).\n• Sleep 7+ hours and take breaks; if stress is high, talk to your advisor or student services.\n(Study hours, sleep and stress are not used by the prediction model, but they matter for how you feel and cope.)", 'study');
    }

    return chat_flow_decline();
}
