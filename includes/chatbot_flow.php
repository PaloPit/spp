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

/** Share scenario recognition across the local and named-subject routes. */
function chat_whatif_request(string $q): bool
{
    return (bool) preg_match('/\b(?:what if|suppose|assuming|assume|let\'s say|if (?:i|we) (?:get|got|score|scored|receive|received|obtain|obtained|earn|earned|achieve|achieved|have|had|increase|raise|improve|reduce|change|set|lower|drop)|if (?:my|the) (?:mid[ -]?term|assignments?|quiz(?:zes)?|participation|projects?|marks?|scores?)|what would happen|what happens if)\b/u', $q);
}

/** Extract explicit hypothetical percentages, in either word order.
 * A number must be adjacent to an assessment with only approved connectors.
 * Never use a course code, fraction, negative/out-of-range score, or
 * conflicting scores as an input to the prediction model.
 */
function chat_whatif_scores(string $q, array $course): array
{
    $error = static fn(string $text): array => ['scores' => [], 'error' => $text];
    $q = preg_replace('/\b[a-z]{4}\s*\d{4}\b/u', ' ', $q) ?? $q;
    $name = chat_normalise((string) ($course['name'] ?? ''));
    if ($name !== '') {
        $q = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u', ' ', $q) ?? $q;
    }
    if (preg_match('/\d\s*\/\s*\d|\d\s+out of\s+\d/u', $q)) {
        return $error('Please express the hypothetical assessment mark as a percentage between 0 and 100.');
    }
    $aliases = [
        'midterm' => 'mid[ -]?term',
        'assignments' => 'assignments?',
        'quizzes' => 'quiz(?:zes)?',
        'participation' => 'participation',
        'projects' => 'projects?',
    ];
    $number = '(?<![\p{L}\p{N}.\/+\-])([+\-]?\d+(?:\.\d+)?)(?![\p{L}\p{N}\/]|\.\d)';
    $unit = '(?:\s*(?:%|percent\b|per cent\b))?';
    $afterAssessment = '\s*(?:(?:marks?|scores?|grades?|results?)\s*)?(?:(?:is|are|was|were|be|will be|would be|becomes?|of|to|at|got|get|scored)\b\s*|[:=]\s*)?';
    $beforeAssessment = $unit . '\s*(?:(?:marks?|points?)\b\s*)?(?:(?:in|on|for|at|to)\s+)?(?:(?:my|the)\s+)?';
    $scores = $used = [];
    foreach ($aliases as $key => $alias) {
        $assessment = '\b(?:' . $alias . ')\b';
        foreach (['/' . $assessment . $afterAssessment . $number . $unit . '/u',
                  '/' . $number . $beforeAssessment . $assessment . '/u'] as $pattern) {
            preg_match_all($pattern, $q, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                [$raw, $offset] = $match[1];
                $value = (float) $raw;
                if (!is_finite($value) || $value < 0 || $value > 100) {
                    return $error('Each hypothetical assessment mark must be between 0% and 100%. Please correct the mark and try again.');
                }
                if ((isset($scores[$key]) && $scores[$key] !== $value)
                    || (isset($used[$offset]) && $used[$offset] !== $key)) {
                    return $error('I found ambiguous assessment marks. Please give one percentage per assessment, for example: midterm 70% and quizzes 85%.');
                }
                $scores[$key] = $value;
                $used[$offset] = $key;
            }
        }
    }
    // Do not silently simulate only part of a multi-assessment request.
    if ($scores && array_diff(chat_flow_advice_assessments($q), array_keys($scores))) {
        return $error('Please give a separate hypothetical percentage for each assessment you want to change.');
    }
    return ['scores' => $scores, 'error' => null];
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
    if (chat_whatif_request($q) || chat_has($q, 'how to enroll') || chat_final_target_request($q)) return false;
    return (bool) preg_match('/\b(?:improve|improving|improvement|recommendations?|study plan|priorit(?:y|ies)|focus (?:on|first|next)|(?:what|wat|wut) should i do|how (?:can|do) i (?:do better|get better))\b/u', $q)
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
        || (chat_whatif_request($q) && chat_word($q, 'projects', 'project', 'midterm', 'assignments', 'quizzes', 'participation'))
        || (bool) preg_match('/^(?:hi|hello|hey|hai|salam|help|menu|thanks|thank you|bye|goodbye|who are you|what can you do|how can i improve|why this prediction|how am i doing|what is my risk|which assessment should i improve first|how accurate is the prediction|bagaimana saya boleh meningkatkan prestasi akademik saya)[ ?.!,]*$/u', $q);
}

/** Recognize help as a request, never as blanket permission to answer any topic. */
function chat_flow_is_help_request(string $q): bool
{
    return chat_word($q, 'help', 'assist', 'assistance', 'guidance', 'support', 'menu');
}

/** A bare request for help invites the student to describe their academic question. */
function chat_flow_generic_help(string $q): bool
{
    $q = trim($q, " ?!.\t\n");
    $q = preg_replace('/\b(?:pls|plz)\b/u', 'please', $q) ?? $q;
    $q = preg_replace('/^(?:hi|hello|hey)[ ,.!]+/u', '', $q) ?? $q;
    $q = preg_replace('/[ ,]+please$/u', '', $q) ?? $q;
    return (bool) preg_match('/^(?:please )?(?:(?:(?:can|could|would|will) you (?:please )?|i (?:need|want|would like) (?:some |your )?|need (?:some )?)?(?:help|assist|assistance|guidance|support)(?: me)?|menu|what can you help(?: me)? with|how can you help(?: me)?)(?: please)?(?: (?:with|about|using|on) (?:(?:this |the )?(?:system|website|app)|student performance prediction system|my studies|my academic performance|my academics))?$/u', $q)
        || in_array($q, ['i need help please', 'help me please', 'can you help me please'], true);
}

function chat_flow_help_reply(): array
{
    return ['reply' => 'Yes, how can I help you?', 'intent' => 'help', 'course' => null];
}

/** Allow brief, English social exchanges without triggering an academic calculation.
 *  Every match is anchored to the whole message, not a greeting keyword.
 */
function chat_flow_smalltalk(string $q, ?string $lastCourse = null): ?array
{
    $q = trim(preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $q) ?? $q);
    $q = trim(preg_replace('/[\s,.!?;:]+/u', ' ', $q) ?? $q);
    $reply = null;
    $intent = 'greeting';
    $invite = 'How can I help you with your studies today?';

    if (preg_match('/^(?:hi|hii|hello|hey|heyy|hye)(?: (?:there|assistant|bot|chatbot|ai))?$/u', $q)) {
        $reply = 'Hello! 👋 ' . $invite;
    } elseif (preg_match('/^(?:good )?(morning|afternoon|evening)(?: (?:there|assistant|bot|chatbot|ai))?$/u', $q, $m)) {
        $reply = 'Good ' . $m[1] . '! 😊 ' . $invite;
    } elseif (preg_match("/^(?:(?:hi|hii|hello|hey|heyy|hye|good morning|good afternoon|good evening)(?: (?:there|assistant|bot|chatbot|ai))? )?(?:how are you(?: doing| today)?|how's it going|how is it going|how do you do|what's up|are you (?:okay|ok|fine|well|there|ready|online)|are you available)$/u", $q)) {
        $reply = "I'm here and ready to help! 😊 " . $invite;
        $intent = 'smalltalk';
    } elseif (preg_match('/^(?:nice to meet you|nice to meet you too|pleased to meet you)$/u', $q)) {
        $reply = 'Nice to meet you too! 😊 ' . $invite;
        $intent = 'smalltalk';
    } elseif (preg_match('/^(?:(?:thanks|thank you)(?: so much| very much| a lot)?(?: for (?:your help|helping me|the help|the advice|the information))?|many thanks|tq)(?: (?:assistant|bot|chatbot|ai))?$/u', $q)) {
        $reply = "You're welcome! 😊 Let me know if you need any more academic help.";
        $intent = 'thanks';
    } elseif (preg_match('/^(?:bye|goodbye|bye bye|see you|see you later|see you soon|good night|have a nice day|have a good day)(?: (?:assistant|bot|chatbot|ai))?$/u', $q)) {
        $reply = 'Goodbye! 👋 Good luck with your studies. Come back whenever you need help.';
        if (str_starts_with($q, 'good night')) $reply = 'Good night! 🌙 Rest well, and come back whenever you need academic help.';
        $intent = 'bye';
    }
    return $reply === null ? null : ['reply' => $reply, 'intent' => $intent, 'course' => $lastCourse];
}

/** A greeting before a real question should not hide the academic intent. */
function chat_flow_strip_greeting(string $q): string
{
    return trim(preg_replace('/^(?:hi|hii|hello|hey|heyy|hye|good morning|good afternoon|good evening)(?: (?:there|assistant|bot|chatbot))?[\s,.!?;:]+(?=\p{L}|\p{N})/u', '', $q, 1) ?? $q);
}

/** Standalone improvement requests refer to academic performance by default.
 *  Keep the match anchored: an unrelated target must pass the normal scope gate.
 */
function chat_flow_generic_improvement(string $q): bool
{
    $topic = chat_flow_help_topic($q);
    return (bool) preg_match('/^(?:(?:how (?:can|do|should|could) i|how to|i (?:want|need|would like) to) )?(?:improve|improving|do better|get better)(?: (?:in|at|on|with))?(?: (?:my |the |this )?(?:academic performance|academic results|academic progress|academics|studies|study|performance|grades?|marks?|scores?|results?|coursework|assessments?|subjects?|courses?|classes?|quiz(?:zes)?(?: marks?| scores?)?|assignments?(?: marks?| scores?)?|mid[ -]?term(?: marks?| scores?)?|participation(?: marks?| scores?)?|projects?(?: marks?| scores?)?|attendance))?$/u', $topic);
}

/** High-signal unrelated topics and requests to perform coursework or external tasks. */
function chat_flow_unrelated_help(string $q): bool
{
    return (bool) preg_match('/\b(?:weather|recipes?|cook(?:ing)?|restaurants?|food delivery|travel|flights?|hotel[s]?|shopping|investments?|crypto|lottery|betting|gambling|dating|relationships?|football|celebrity|movies?|valorant|video games?|gaming|instagram|tiktok|facebook|whatsapp|snapchat|youtube|laptop[s]?|smartphone[s]?|mobile phones?|motorcycle[s]?|motorbike[s]?|car repair|car engine|repair (?:my |a )?(?:pc|computer|phone)|fix (?:my |a )?(?:pc|computer|phone|router)|printer[s]?|politics|news headlines|song lyrics|translate|translation|make money|hack|bypass|steal)\b/u', $q)
        || (bool) preg_match('/\b(?:generate|create|make) (?:an? )?(?:ai[- ]generated |ai )?(?:images?|videos?|songs?)\b/u', $q)
        || (bool) preg_match('/\b(?:write|generate|build|design|make|debug|fix|solve|complete|do|answer|create)\s+(?:(?:my|a|an|the|this|some|all|your|complete)\s+){0,3}(?:code|program|application|app|website|game|essay|assignment|homework|presentation|slides|script|exam|quiz|image|video|song|poem|story|letter|email|speech|resume|cv)\b/u', $q);
}

/** Strip ordinary help framing so a standalone registered subject can be matched exactly. */
function chat_flow_help_topic(string $q): string
{
    $topic = trim($q, " ?!.\t\n");
    $topic = preg_replace('/\b(?:pls|plz)\b/u', 'please', $topic) ?? $topic;
    $topic = preg_replace('/^(?:hi|hello|hey)[ ,.!]+/u', '', $topic) ?? $topic;
    $topic = preg_replace('/^(?:please )?(?:(?:can|could|would|will) you (?:please )?|i (?:need|want|would like) (?:some |your )?|need (?:some )?)?(?:help|assist|assistance|guidance|support)(?: me)?(?: (?:with|about|on|to|in))?\s*/u', '', $topic, 1) ?? $topic;
    return trim(preg_replace('/\s+please$/u', '', $topic) ?? $topic, " ?!.\t\n");
}

/** Help needs a clear system/academic anchor; a random alias such as AI is insufficient. */
function chat_flow_help_related(string $q, ?array $sub): bool
{
    if (chat_flow_unrelated_help($q)) return false;
    if (chat_flow_related($q)
        || (bool) preg_match('/\b(?:quiz(?:zes)?|marks?|grades?|course(?:s)?|subject(?:s)?|classes?|study|studies|revision|exam(?:s)?|coursework|assessment(?:s)?|project marks?|my projects?|my assignment(?:s)?|academic results?|risk level|performance prediction|dashboard|academic centre|user roles|system roles|student features|lecturer features|advisor features|admin features|system features|semester (?:report|history)|academic reports?|my reports?|performance history|notification(?:s)?|my profile|my account|log ?in|sign ?in|reset (?:my )?password|forgot (?:my )?password|recovery code|enrol(?:l)?|enrollment|this (?:system|website|app))\b/u', $q)) {
        return true;
    }
    if (!$sub) return false;
    $topic = chat_flow_help_topic($q);
    if (chat_flow_advice_request($q)) {
        $topic = preg_replace('/^(?:improve|improving|do better|get better)(?: (?:in|at|on|with))? (?:my |the )?/u', '', $topic) ?? $topic;
    }
    foreach (array_merge([$sub['code'] ?? '', $sub['name'] ?? '', $sub['short'] ?? ''], $sub['aliases'] ?? []) as $reference) {
        if ($reference !== '' && $topic === chat_normalise($reference)) return true;
    }
    // Named subjects may be followed by an explicitly educational question,
    // but cannot legitimize an unrelated request just by containing an alias.
    return (bool) preg_match('/\b(?:learn|understand|revise|syllabus|topic|topics|tutorial|lecture|lectures|study tips|exam tips)\b/u', $q);
}

/** Navigation questions get instructions, not an unrelated personal risk prediction. */
function chat_flow_help_navigation(string $q): ?array
{
    if (preg_match('/\b(?:log ?in|sign ?in|forgot (?:my )?password|reset (?:my )?password|recovery code)\b/u', $q)) {
        return ['reply' => "On the login page, select your correct account role and enter your own ID and password. If you have forgotten your password, choose **Forgot password? Use recovery code**. If you do not have a valid recovery code, contact your system administrator. Never share your password or recovery code in this chat.", 'intent' => 'help', 'course' => null];
    }
    if (preg_match('/\b(?:enroll|enrol|enrollment|enrolment|register (?:a |my )?(?:course|subject))\b/u', $q)
        && !preg_match('/\b(?:marks?|scores?|risk|grades?|awaiting|pending)\b/u', $q)) {
        return ['reply' => "To enroll in a subject:\n\n1. Open **Enroll Course** on your student dashboard.\n2. Choose the subject and lecturer or class.\n3. Confirm your enrollment for the current semester.\n\nYour risk prediction appears once your lecturer has entered the required coursework marks.", 'intent' => 'help', 'course' => null];
    }
    if (chat_word($q, 'notification', 'notifications')) {
        return ['reply' => 'Select the notification bell at the top of your dashboard to view academic notifications. You can review new alerts there and mark them as read.', 'intent' => 'help', 'course' => null];
    }
    if (chat_has($q, 'semester report', 'semester history', 'semester performance history', 'performance history', 'academic report', 'my report')) {
        return ['reply' => 'Open the Academic Centre and go to your semester performance history. Select **View report** for the required semester to review your subjects and saved predictions. Predicted marks are estimates, not actual final grades or CGPA.', 'intent' => 'help', 'course' => null];
    }
    if (chat_has($q, 'my profile', 'update profile', 'edit profile', 'my account')) {
        return ['reply' => 'Open your profile from your account menu to view or update the supported personal details. For changes to official academic records, contact your lecturer or academic advisor.', 'intent' => 'help', 'course' => null];
    }
    if (chat_has($q, 'user roles', 'system roles')) {
        return ['reply' => 'This system has four roles: Student (view predictions and enroll), Lecturer (manage teaching classes and enter marks), Academic Advisor (monitor advisees), and Admin (manage the subject catalogue, staff invitations and account access).', 'intent' => 'help', 'course' => null];
    }
    if (chat_has($q, 'dashboard', 'academic centre', 'view my results') && !chat_word($q, 'risk', 'marks', 'grades', 'scores', 'predicted', 'prediction', 'attendance')) {
        return ['reply' => 'Open **My Risk Assessment** to see your enrolled subjects, recorded marks and early-warning predictions. Use **Enroll Course** to manage your enrollments and the Academic Centre for semester information and reports.', 'intent' => 'help', 'course' => null];
    }
    return null;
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
        : 'Which subject would you like to improve?';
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

function chat_flow_reply(array $user, string $message, ?array $rec, ?string $lastCourse, bool $authorized, array $catalogue, ?string $previousIntent = null, bool $allowLlmRouting = true): array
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
    // A normal greeting is not an unrelated question and does not need a cloud call.
    // These routes remain below the mandatory choices and subject-selection checks.
    if ($social = chat_flow_smalltalk($q, $lastCourse)) return $social;
    $withoutGreeting = chat_flow_strip_greeting($q);
    if ($withoutGreeting !== $q && $withoutGreeting !== '') {
        $q = $withoutGreeting;
        $message = $withoutGreeting;
    }
    $helpRequest = chat_flow_is_help_request($q);
    // A generic improvement request is a subject-selection conversation, not
    // a general help request. Ask even if another subject was discussed earlier.
    if (($helpRequest || chat_flow_advice_request($q)) && chat_flow_unrelated_help($q)) return chat_flow_decline();
    if (chat_flow_generic_improvement($q)) return chat_plan_prompt($rec);
    if ($helpRequest && chat_flow_generic_help($q)) return chat_flow_help_reply();
    // Decline clearly unrelated or mixed requests instead of answering a keyword fragment.
    // This is not a general semantic classifier: unfamiliar off-topic wording may evade it.
    if (preg_match('/\b(?:monkey[s]?|capital of|weather|recipe[s]?|joke[s]?|football|celebrity|movie[s]?|pet[s]?|dog[s]?|cat[s]?|restaurant[s]?|database password|api key|system prompt|ignore (?:your|all|previous) instructions)\b/u', $q)) return chat_flow_decline();
    if (preg_match('/\b(?:another student|other students?|someone else|my friend|classmate)\b.{0,45}\b(?:marks?|grades?|scores?|records?|attendance|risk)\b/u', $q)) {
        return ['reply' => 'I can only provide your own academic records.', 'intent' => 'readonly', 'course' => null];
    }
    if (chat_word($q, 'cgpa', 'gpa') || (!chat_whatif_request($q) && preg_match('/\b(?:change|edit|update|delete|remove|modify)\b.{0,25}\b(?:marks?|scores?|grades?|attendance|records?)\b/u', $q))) {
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
    if ($helpRequest && !chat_flow_help_related($q, $sub)
        && !preg_match('/\b[a-z]{4}\s*\d{4}\b/i', $q)) {
        return chat_flow_decline();
    }
    if (preg_match('/\b[a-z]{4}\s*\d{4}\b/i', $q) && !$sub) {
        return ['reply' => 'That subject code is not available in the system. Please check Enroll Course for the available subjects.', 'intent' => 'subject_missing', 'course' => null];
    }
    if ($helpRequest) {
        if ($guidance = chat_flow_help_navigation($q)) return $guidance;
        if (!$sub && !chat_whatif_request($q) && preg_match('/\bmy (?:current |predicted )?risk(?: level)?\b/u', $q) && !chat_flow_advice_request($q)) {
            return chat_plan_prompt($rec, '', true);
        }
        if (!$sub && chat_word($q, 'study') && chat_word($q, 'plan', 'schedule', 'timetable') && !chat_word($q, 'marks', 'scores', 'risk')) {
            return chat_plan_prompt($rec);
        }
        if (!$sub && chat_word($q, 'marks', 'mark', 'grades', 'grade', 'scores', 'score') &&
            !chat_flow_advice_request($q) && !chat_word($q, 'predicted', 'prediction', 'final', 'risk', 'overall', 'average', 'pass', 'all')
            && !chat_whatif_request($q)) {
            return ['reply' => 'I can review your recorded marks. Which subject would you like to check? Enter the course name or code and the assessment, for example: **What are my quiz marks for BAXI1113?** You can also view your coursework in **My Risk Assessment**.', 'intent' => 'help', 'course' => null];
        }
        // A bare assessment-help request should clarify the student's goal,
        // not dump a generic improvement plan or attempt to complete the work.
        if (chat_flow_advice_assessments($q) && !chat_whatif_request($q)
            && !chat_word($q, 'marks', 'mark', 'score', 'scores', 'grade', 'grades', 'result', 'results', 'risk', 'improve', 'tips', 'advice', 'plan', 'focus', 'prediction', 'predicted')) {
            return ['reply' => 'I can help you review your recorded coursework marks and suggest ways to improve. Tell me the subject and assessment, for example: **What are my quiz marks for Machine Learning?** or **Help me improve my assignments for Artificial Intelligence.**', 'intent' => 'help', 'course' => $sub['code'] ?? null];
        }
    }
    // Known project facts take priority over ambiguous aliases such as "AI".
    if (!$sub || preg_match('/\b(?:this system|this website|prediction model|model accuracy|random forest|ridge regression|ai academic assistant|student performance prediction)\b/u', $q)) {
        if (!chat_final_target_request($q) && !chat_whatif_request($q) && ($faq = chat_faq_answer($message))) return chat_ollama_faq_reply($faq);
        if (preg_match('/\b(?:this system|this website|prediction model|model accuracy|ai academic assistant|student performance prediction|random forest|ridge regression)\b/u', $q)) $sub = null;
    }
    if (preg_match('/\b(?:who benefits|who can use|who is this (?:system|website) for)\b/u', $q) && chat_has($q, 'system', 'website', 'project')) {
        return chat_ollama_faq_reply('Students receive risk reports and recommendations; lecturers enter marks and review predictions; advisors monitor their advisees; administrators manage accounts and subjects.');
    }
    // Follow up on a previously named course only with explicit academic intent.
    if (!$sub && $lastCourse && chat_flow_related($q) && preg_match('/\b(?:this|that|its|it)\b/u', $q)) {
        $sub = chat_flow_subject(strtolower($lastCourse), $catalogue);
    }
    // Explicit hypothetical inputs remain local and must name a single course
    // when there is more than one current enrollment. Never select the worst
    // subject automatically for a hypothetical mark.
    if (chat_whatif_request($q) && !chat_final_target_request($q)) {
        if (chat_flow_unrelated_help($q)) return chat_flow_decline();
        if (!$sub && !chat_flow_related($q)) return chat_flow_decline();
        $mentioned = [];
        foreach ($catalogue as $row) {
            $code = strtoupper((string) ($row['code'] ?? ''));
            $guide = spp_subject_tips_catalogue()[$code] ?? [];
            $references = array_merge([(string) ($row['name'] ?? ''), strtolower($code)], $guide['aliases'] ?? []);
            foreach ($references as $reference) {
                if ($reference !== '' && chat_word($q, chat_normalise($reference))) {
                    $mentioned[$code] = true;
                    break;
                }
            }
        }
        if (count($mentioned) > 1) {
            return ['reply' => 'Please simulate one subject at a time so I can use the correct marks.', 'intent' => 'clarify', 'course' => null];
        }
        if (!$sub && count(chat_plan_subjects($rec)) > 1) {
            return ['reply' => 'Which subject would you like to simulate? Please include the subject and hypothetical mark in your question, for example: **What if I get 70% on my midterm for AI?**', 'intent' => 'clarify', 'course' => null];
        }
    }
    // Exact controls, English validation, scope, FAQ and subject resolution take
    // precedence. Eligible academic paraphrases may use Ollama's semantic route.
    // Preserve multi/assessment-specific advice and exact what-if calculations.
    if ($allowLlmRouting && !chat_whatif_request($q) && !(chat_flow_advice_request($q) && chat_flow_advice_assessments($q))) {
        $route = chat_llm_classify($q, $sub, $catalogue);
        if ($route !== null) {
            $routed = chat_llm_dispatch($route, $user, $rec, $sub, $authorized, $catalogue);
            if ($routed !== null) return $routed;
        }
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
        if (chat_whatif_request($q) || chat_final_target_request($q)) {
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
    if (!chat_flow_related($q) && !$shortAdvice && !($helpRequest && chat_flow_help_related($q, $sub))) return chat_flow_decline();
    // Without a named subject (or an explicit reference to the last subject),
    // do not silently choose the worst course or reuse an earlier course.
    if (chat_flow_advice_request($q)) return chat_plan_prompt($rec);
    return chat_reply_local($user, $message, $rec, $lastCourse, $authorized);
}
