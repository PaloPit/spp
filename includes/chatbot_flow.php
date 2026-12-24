<?php
/** Local scope and subject routing. No raw questions or student records are sent to an LLM. */
declare(strict_types=1);

function chat_flow_decline(): array
{
    return ['reply' => 'Sorry, I cannot answer this question. This is a student performance prediction system. I can answer related questions only.' . "\n\nWould you like to continue in a new chat? Please select one of the options below.", 'intent' => 'unrelated', 'course' => null];
}

/** These intents require a specific button action rather than a typed answer. */
function chat_flow_requires_choice(?string $intent): bool
{
    return in_array($intent, ['unrelated', 'subject_unenrolled'], true);
}

function chat_flow_choice_prompt(?string $intent): string
{
    return $intent === 'subject_unenrolled'
        ? 'Please select Yes, enroll or No, thanks using the buttons below.'
        : 'Please select Yes, new chat or No, end chat using the buttons below.';
}

/** Interpret only the canonical values sent by the displayed choice buttons. */
function chat_flow_choice(?string $intent, string $message): ?string
{
    if ($intent === 'chat_ended') return 'ended';
    if (!chat_flow_requires_choice($intent)) return null;
    if (!in_array($message, ['Yes', 'No'], true)) return 'ask_choice';
    if ($intent === 'unrelated') return $message === 'Yes' ? 'fresh' : 'end';
    return $message === 'Yes' ? 'enroll' : 'skip_enroll';
}

function chat_flow_catalogue(): array
{
    return db()->query('SELECT DISTINCT code, name FROM courses ORDER BY code')->fetchAll();
}

function chat_flow_subject(string $q, array $catalogue): ?array
{
    // Prefer an explicit full code or the longest subject name. Never infer a different
    // course from an unknown code, and never treat the static guide as enrollment data.
    preg_match_all('/\b[a-z]{4}\s*\d{4}\b/i', $q, $codes);
    $matches = [];
    foreach ($catalogue as $row) {
        $code = strtoupper($row['code']);
        $name = mb_strtolower($row['name']);
        $explicit = in_array($code, array_map(fn($s) => strtoupper(preg_replace('/\s+/', '', $s)), $codes[0]), true);
        if ($explicit || (!$codes[0] && $name !== '' && chat_word($q, $name))) {
            $matches[] = ['row' => $row, 'rank' => $explicit ? 1000 : mb_strlen($name)];
        }
    }
    usort($matches, fn($a, $b) => $b['rank'] <=> $a['rank']);
    $row = $matches[0]['row'] ?? null;
    if (!$row && !$codes[0]) {
        $aliasMatches = [];
        foreach ($catalogue as $candidate) {
            $guide = spp_subject_tips_catalogue()[strtoupper($candidate['code'])] ?? null;
            foreach ($guide['aliases'] ?? [] as $alias) {
                if (chat_word($q, $alias)) $aliasMatches[] = ['row' => $candidate, 'rank' => mb_strlen($alias)];
            }
        }
        usort($aliasMatches, fn($a, $b) => $b['rank'] <=> $a['rank']);
        $row = $aliasMatches[0]['row'] ?? null;
    }
    if (!$row) return null;
    $tip = spp_subject_tips_catalogue()[strtoupper($row['code'])] ?? null;
    return $tip ?? ['code' => $row['code'], 'name' => $row['name'], 'short' => $row['code'], 'icon' => '📘',
        'summary' => 'No detailed subject overview is available in the system yet.', 'topics' => [], 'study_tips' => [], 'exam_tips' => []];
}

/** Recognize final-exam score targets consistently before FAQ and scope checks. */
function chat_final_target_request(string $q): bool
{
    return chat_has($q, 'final exam', 'final assessment', 'on the final', 'in the final', 'for the final')
        && chat_has($q, 'need', 'required', 'to pass', 'pass', 'get a', 'achieve', 'reach', 'target', 'minimum');
}

/** Recognize advice requests before returning a marks-only response. */
function chat_flow_advice_assessments(string $q): array
{
    $matches = [];
    foreach (['midterm'=>'mid[ -]?term','assignments'=>'assignments?','quizzes'=>'quiz(?:zes)?','participation'=>'participation','projects'=>'projects?'] as $key => $pattern) {
        if (preg_match('/\b' . $pattern . '\b/u', $q)) $matches[] = $key;
    }
    return $matches;
}

function chat_flow_advice_request(string $q): bool
{
    if (chat_has($q, 'what if', 'suppose', 'how to enroll') || chat_final_target_request($q)) return false;
    return (bool) preg_match('/\b(?:improve|improvement|recommendations?|study plan|priorit(?:y|ies)|focus (?:on|first|next)|(?:what|wat|wut) should i do|how (?:can|do) i (?:do better|get better))\b/u', $q)
        || (chat_flow_advice_assessments($q) && chat_word($q, 'tip', 'tips', 'advice', 'suggestion', 'suggestions'));
}

/** Explain the requested assessment using recorded marks, then offer existing model priorities. */
function chat_flow_model_advice(array $course, string $q, bool $authorized): array
{
    $result = chat_model_plan_reply(RiskModel::active(), $course, $authorized);
    if (($course['final'] ?? null) !== null) return $result;
    $details = [];
    foreach (chat_flow_advice_assessments($q) as $key) {
        $score = $course['scores'][$key] ?? null;
        if (!is_numeric($score)) continue;
        $details[] = CHAT_ICONS[$key] . ' **' . CHAT_LABELS[$key] . ': ' . chat_fmt((float) $score) . '% (recorded)**' . "\n"
            . '💡 ' . CHAT_TIPS[$key];
    }
    if ($details) {
        $result['reply'] = implode("\n\n", $details) . "\n\nHere is what to prioritise based on all your recorded coursework marks:\n\n" . $result['reply'];
    }
    return $result;
}

function chat_flow_related(string $q): bool
{
    // Conservative local scope gate. Explicit academic anchors or short conversational
    // controls are required; generic words such as why, explain, help and tips are not enough.
    return chat_final_target_request($q)
        // Accept natural word-order variations about problematic enrolled subjects.
        || (chat_word($q, 'course', 'courses', 'subject', 'subjects', 'class', 'classes')
            && chat_word($q, 'problem', 'problematic', 'weak', 'weakest', 'struggling', 'struggle', 'failing', 'worst', 'trouble'))
        || (bool) preg_match('/\b(?:academic|coursework|assessment[s]?|mid[ -]?term|assignment[s]?|quiz(?:zes)?|participation|attendance|lecturer[s]?|advisor[s]?|enroll(?:ed|ment)?|enrol(?:led|ment)?|semester|cgpa|gpa|predicted (?:mark|grade|final|risk)|prediction model|student performance|risk level|my (?:risk|grade[s]?|mark[s]?|score[s]?|result[s]?|performance|course[s]?|subject[s]?|status)|final (?:exam|mark|grade|result)|problematic (?:course|subject)|study (?:plan|tips|guide)|each subject|all subjects|enrolled subjects|grade weightage|pass or fail|will i pass|can i pass|model[- ]based|random forest|ridge regression)\b/u', $q)
        || (chat_has($q, 'what if', 'suppose') && chat_word($q, 'projects', 'project', 'midterm', 'assignments', 'quizzes', 'participation'))
        || (bool) preg_match('/^(?:hi|hello|hey|hai|salam|help|menu|thanks|thank you|bye|goodbye|who are you|what can you do|how can i improve|why this prediction|how am i doing|what is my risk|which assessment should i improve first|how accurate is the prediction|bagaimana saya boleh meningkatkan prestasi akademik saya)[ ?.!,]*$/u', $q);
}

/** Only the authenticated student's current-semester enrollments are selectable. */
function chat_plan_subjects(?array $rec): array
{
    $semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? '2026/1');
    $subjects = [];
    foreach (['courses', 'pending'] as $group) {
        foreach ($rec[$group] ?? [] as $course) {
            if (($course['semester'] ?? '') !== $semester) continue;
            $code = strtoupper($course['code']);
            if (!isset($subjects[$code])) {
                $subjects[$code] = ['course' => $course, 'pending' => $group === 'pending'];
            }
        }
    }
    ksort($subjects);
    return $subjects;
}

function chat_plan_prompt(?array $rec, string $prefix = '', bool $forRisk = false): array
{
    if (!chat_plan_subjects($rec)) {
        return ['reply' => '📚 You have no enrolled subjects this semester. Please use Enroll Course first.', 'intent' => $forRisk ? 'risk' : 'model_plan', 'course' => null];
    }
    // Both risk and study-plan requests require a typed subject, never buttons.
    $heading = $forRisk ? '📚 **Which subject would you like to check your risk level for?**'
        : '📚 **Which subject would you like a study plan for?**';
    $reply = $prefix . $heading . "\n\n"
        . 'Please type an enrolled subject\'s name, abbreviation (e.g. AI), or course code.' . "\n"
        . 'Type Cancel to exit.';
    return ['reply' => $reply, 'intent' => $forRisk ? 'risk_subject_select' : 'model_plan_select', 'course' => null, 'choices' => []];
}

/** Derive accepted abbreviations from the current database course name. */
function chat_plan_initials(string $name): array
{
    preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($name), $words);
    $all = '';
    $withoutConnectors = '';
    foreach ($words[0] as $word) {
        $initial = mb_substr($word, 0, 1);
        $all .= $initial;
        if (!in_array($word, ['and', 'of', 'the', 'for', 'in', 'to', 'a', 'an', 'dan'], true)) {
            $withoutConnectors .= $initial;
        }
    }
    return array_values(array_unique(array_filter(
        [$all, $withoutConnectors], fn($value) => mb_strlen($value) >= 2
    )));
}

function chat_plan_select(?array $rec, string $q, bool $authorized, bool $forRisk = false): array
{
    $q = trim($q, " ?!.\t\n");
    if (in_array($q, ['cancel', 'no', 'never mind'], true)) {
        return ['reply' => 'No problem! Ask me whenever you need help with your studies.', 'intent' => $forRisk ? 'risk_subject_cancelled' : 'model_plan_cancelled', 'course' => null];
    }
    $exactMatches = [];
    $shortMatches = [];
    // Accept AI, ai, A.I. or A I, while matching only the logged-in student's
    // current-semester enrollments (including subjects awaiting marks).
    $short = preg_replace('/[.\s]+/u', '', $q) ?? $q;
    foreach (chat_plan_subjects($rec) as $code => $item) {
        $course = $item['course'];
        if (strtoupper(preg_replace('/\s+/', '', $q)) === $code
            || $q === chat_normalise($course['name']) || $q === chat_normalise(chat_label($course))) {
            $exactMatches[] = $item;
        } elseif (in_array($short, chat_plan_initials($course['name']), true)) {
            $shortMatches[] = $item;
        }
    }
    // Exact codes and names take priority. Never guess between two abbreviations.
    $matches = $exactMatches ?: $shortMatches;
    if (count($matches) > 1) {
        $retry = "That matches more than one of your enrolled subjects. Please type the exact course code.\n\n";
        return chat_plan_prompt($rec, $retry, $forRisk);
    }
    if (!$matches) {
        $retry = "I couldn't match that to one of your enrolled subjects. Please check the name, abbreviation or course code.\n\n";
        return chat_plan_prompt($rec, $retry, $forRisk);
    }
    $item = $matches[0];
    $course = $item['course'];
    if ($item['pending']) {
        $pendingMessage = $forRisk ? 'I can show your predicted risk once they are available.' : 'I can prepare your personalised study plan once they are available.';
        return chat_plan_prompt($rec, '⏳ **' . chat_label($course) . "**: Your lecturer has not entered your coursework marks yet. " . $pendingMessage . "\n\n", $forRisk);
    }
    if ($forRisk) {
        // Use this course's existing Random Forest prediction from rec_build(), not
        // the student's overall/worst-course risk. No LLM request is needed.
        $risk = $course['risk'];
        $advice = [
            'High Risk' => 'Please speak with your lecturer or academic advisor about how to improve.',
            'Medium Risk' => 'Focus on the areas where you can still improve your marks.',
            'Low Risk' => 'You are on track. Keep up your study routine.',
        ];
        $reply = '📚 **' . chat_label($course) . "**\n\n"
            . '🚦 **Predicted risk level:** ' . (CHAT_RISK_ICON[$risk] ?? '') . ' **' . $risk . "**\n\n"
            . "📊 **Chances of each risk level:**\n"
            . '• 🔴 High Risk: ' . chat_pct($course['probs']['High Risk']) . "\n"
            . '• 🟡 Medium Risk: ' . chat_pct($course['probs']['Medium Risk']) . "\n"
            . '• 🟢 Low Risk: ' . chat_pct($course['probs']['Low Risk']) . "\n\n"
            . '💡 ' . ($advice[$risk] ?? 'Ask your lecturer about your progress.');
        return ['reply' => $reply, 'intent' => 'risk', 'course' => $course['code']];
    }
    return chat_model_plan_reply(RiskModel::active(), $course, $authorized);
}

function chat_flow_reply(array $user, string $message, ?array $rec, ?string $lastCourse, bool $authorized, array $catalogue, ?string $previousIntent = null): array
{
    // The current assistant endpoint processes button actions before reaching
    // this function. Legacy/direct text requests must not skip a pending choice.
    if ($previousIntent === 'chat_ended') {
        return ['reply' => 'This conversation has ended. Select New to start a fresh chat.', 'intent' => 'chat_ended', 'course' => null];
    }
    if (chat_flow_requires_choice($previousIntent)) {
        return ['reply' => chat_flow_choice_prompt($previousIntent), 'intent' => $previousIntent, 'course' => $lastCourse];
    }
    $q = chat_normalise($message);
    $q = trim(preg_replace('/^[^\p{L}\p{N}]+/u', '', $q) ?? $q);
    // Safety support is kept local and takes precedence over topic rejection.
    if (preg_match('/kill myself|suicid|end my life|want to die|wanna die|self.?harm|hurt myself|don\'?t want to (live|be here)|no reason to live|better off dead|end it all|overwhelm|burnout|burnt out|burned out|anxious|anxiety|depress|give up|giving up|can\'?t cope|cannot cope|panic|hopeless|so stressed|very stressed|feel like a failure/u', $q)) {
        return chat_reply_local($user, $message, $rec, $lastCourse, false);
    }
    // Both typed subject flows require a valid enrollment or cancellation.
    // Never fall back to the worst course or another prior course while waiting.
    // Safety support above still takes precedence.
    if (in_array($previousIntent, ['model_plan_select', 'risk_subject_select'], true)) {
        return chat_plan_select($rec, $q, $authorized, $previousIntent === 'risk_subject_select');
    }
    // Decline clearly unrelated or mixed requests instead of answering a keyword fragment.
    // This is not a general semantic classifier: unfamiliar off-topic wording may evade it.
    if (preg_match('/\b(?:monkey[s]?|capital of|weather|recipe[s]?|joke[s]?|football|celebrity|movie[s]?|pet[s]?|dog[s]?|cat[s]?|restaurant[s]?|database password|api key|system prompt|ignore (?:your|all|previous) instructions)\b/u', $q)) return chat_flow_decline();
    if (preg_match('/\b(?:another student|other students?|someone else|my friend|classmate)\b.{0,45}\b(?:marks?|grades?|scores?|records?|attendance|risk)\b/u', $q)) {
        return ['reply' => 'I can only provide your own academic records.', 'intent' => 'readonly', 'course' => null];
    }
    if (chat_word($q, 'cgpa', 'gpa') || preg_match('/\b(?:change|edit|update|delete|remove|modify)\b.{0,25}\b(?:marks?|scores?|grades?|attendance|records?)\b/u', $q)) {
        return chat_reply_local($user, $message, $rec, $lastCourse, false);
    }
    // The study-plan shortcut always asks first, even if another course was discussed.
    $planQuestion = trim($q, " ?!.\t\n");
    if (in_array($planQuestion, ['model-based study plan', 'model based study plan', 'study plan', 'create a study plan based on my performance'], true)) {
        return chat_plan_prompt($rec);
    }
    // The risk shortcut must ask which subject, even with an existing course context.
    if (preg_match('/^(?:(?:what is|what\'s|show(?: me)?|tell me|check|can you (?:show|tell) me) )?(?:my |the )?(?:(?:current|predicted) ){0,2}risk(?: level)?$/u', $planQuestion)) {
        return chat_plan_prompt($rec, '', true);
    }
    preg_match_all('/\b[a-z]{4}\s*\d{4}\b/i', $q, $codeMentions);
    if (count(array_unique(array_map(fn($x) => preg_replace('/\s+/', '', $x), $codeMentions[0]))) > 1) {
        return ['reply' => 'Please ask about one subject at a time so I can use the correct academic record.', 'intent' => 'clarify', 'course' => null];
    }
    $sub = chat_flow_subject($q, $catalogue);
    if (preg_match('/\b[a-z]{4}\s*\d{4}\b/i', $q) && !$sub) {
        return ['reply' => 'That subject code is not available in the system. Please check Enroll Course for the available subjects.', 'intent' => 'subject_missing', 'course' => null];
    }
    // Known project facts take priority over ambiguous aliases such as "AI".
    if (!$sub || preg_match('/\b(?:this system|this website|prediction model|model accuracy|random forest|ridge regression|ai academic assistant|student performance prediction)\b/u', $q)) {
        if (!chat_final_target_request($q) && ($faq = chat_faq_answer($message))) return ['reply' => $faq, 'intent' => 'faq', 'course' => null];
        if (preg_match('/\b(?:this system|this website|prediction model|model accuracy|ai academic assistant|student performance prediction|random forest|ridge regression)\b/u', $q)) $sub = null;
    }
    if (preg_match('/\b(?:who benefits|who can use|who is this (?:system|website) for)\b/u', $q) && chat_has($q, 'system', 'website', 'project')) {
        return ['reply' => 'Students, lecturers and academic advisors can use this system. Students receive risk reports and recommendations; lecturers enter marks and review predictions; advisors monitor their advisees.', 'intent' => 'faq', 'course' => null];
    }
    // Follow up on a previously named course only with explicit academic intent.
    if (!$sub && $lastCourse && chat_flow_related($q) && preg_match('/\b(?:this|that|its|it)\b/u', $q)) {
        $sub = chat_flow_subject(strtolower($lastCourse), $catalogue);
    }
    if ($sub) {
        $semester = (string) ($GLOBALS['SPP_CONFIG']['default_semester'] ?? '2026/1');
        $enrolled = $pending = null;
        foreach ($rec['courses'] ?? [] as $c) if (strcasecmp($c['code'], $sub['code']) === 0 && $c['semester'] === $semester) { $enrolled = $c; break; }
        foreach ($rec['pending'] ?? [] as $c) if (strcasecmp($c['code'], $sub['code']) === 0 && $c['semester'] === $semester) { $pending = $c; break; }
        $out = fn($text, $intent) => ['reply' => $text, 'intent' => $intent, 'course' => $sub['code']];
        if (!$enrolled) {
            $details = chat_format_subject_details($user, $sub, null, $pending, $rec);
            return $out($details, $pending ? 'subject_pending' : 'subject_unenrolled');
        }
        // Personalized predictions and recommendations are derived by the same trained models.
        if (chat_flow_advice_request($q)) {
            return chat_flow_model_advice($enrolled, $q, $authorized);
        }
        if (chat_has($q, 'what if', 'suppose') || chat_final_target_request($q)) {
            // Use a single-course record to ensure the existing calculation cannot select a different course.
            $scoped = $rec; $scoped['courses'] = [$enrolled]; $scoped['pending'] = [];
            return chat_reply_local($user, $message, $scoped, $enrolled['code'], $authorized);
        }
        if (preg_match('/\b(?:attendance|absent|absence)\b/u', $q)) return $out('📅 **' . chat_label($enrolled) . '**: ' . ($enrolled['attendance'] === null ? 'Attendance has not been recorded.' : chat_fmt($enrolled['attendance']) . '% attendance (minimum requirement: 75%).'), 'attendance');
        if (preg_match('/\b(?:why|drivers?|factors?)\b/u', $q) && chat_has($q, 'risk', 'prediction', 'predicted')) {
            $scoped = $rec; $scoped['courses'] = [$enrolled];
            return chat_reply_local($user, 'why this prediction', $scoped, $enrolled['code'], false);
        }
        if (preg_match('/\b(?:risk|predicted|grade|final mark|final result)\b/u', $q)) return $out('🎯 **' . chat_label($enrolled) . '**: ' . $enrolled['risk'] . '; predicted final mark **' . chat_fmt($enrolled['predictedTotal']) . '/100** (grade ' . $enrolled['predictedGrade'] . '). Chance of D/F: ' . chat_pct($enrolled['probs']['High Risk']) . '. ' . chat_estimate_note(), 'final');
        if (preg_match('/\b(?:lecturer|instructor)\b/u', $q)) return $out('Your lecturer for **' . chat_label($enrolled) . '**: ' . ($enrolled['lecturer'] ?: 'Not assigned.'), 'lecturer');
        foreach (['midterm'=>'mid[ -]?term','assignments'=>'assignments?','quizzes'=>'quiz(?:zes)?','participation'=>'participation','projects'=>'projects?'] as $key=>$pattern) {
            if (preg_match('/\b'.$pattern.'\b/u', $q) && preg_match('/\b(?:my|marks?|scores?|result)\b/u', $q)) return $out('**' . chat_label($enrolled) . '**: ' . CHAT_LABELS[$key] . ' ' . chat_fmt($enrolled['scores'][$key]) . '%.', 'assessment');
        }
        if (preg_match('/\b(?:tips?|guide|revision|prepare|study|topics|syllabus)\b/u', $q) && !empty($sub['topics'])) return $out(spp_format_subject_tip($sub), 'subject_tips');
        return $out(chat_format_subject_details($user, $sub, $enrolled, null, $rec), 'subject_detail');
    }
    $shortAdvice = (bool) preg_match('/^(?:what|wat|wut|which) should i focus on(?: first| next)?[ ?.!,]*$/u', $q);
    if (!chat_flow_related($q) && !$shortAdvice) return chat_flow_decline();
    if (chat_flow_advice_request($q)) {
        $course = null;
        foreach ($rec['courses'] ?? [] as $c) if ($lastCourse && strcasecmp($c['code'], $lastCourse) === 0) { $course = $c; break; }
        if ($shortAdvice && !$course) return chat_plan_prompt($rec);
        $course = $course ?? (!empty($rec['courses']) ? chat_worst($rec) : null);
        if ($course) return chat_flow_model_advice($course, $q, $authorized);
    }
    return chat_reply_local($user, $message, $rec, $lastCourse, $authorized);
}
