<?php
/** Ollama semantic intent router. The cloud never executes a database action.
 *  Only an allowlisted, de-identified academic sentence leaves this module.
 */
declare(strict_types=1);

function chat_llm_routing_enabled(): bool
{
    return chat_ollama_selected()
        && ($GLOBALS['SPP_CONFIG']['ollama_cloud']['intent_routing_enabled'] ?? false) === true;
}

/** Fixed vocabulary, not the broad English dictionary: no arbitrary names,
 *  identifiers, course names, contact details, numbers, or credentials.
 */
function chat_llm_intent_words(): array
{
    static $words = null;
    if ($words !== null) return $words;
    $words = array_fill_keys(explode(' ',
        'i me my mine myself we us our you your yours it its this that these those a an the of in on at to for from about with as by and or '
        . 'what which who how why when where is are am was were be been being do does did have has had can could should would will may might must '
        . 'please help tell show check look see find give get got know understand explain review view clarify want need like let lets here there '
        . 's m re ve ll d t not no any some all each every both one more most less least very really much many just now current currently today '
        . 'still already yet again first next before after so then than better best worse worst good bad strong stronger strongest weak weaker weakest '
        . 'academic academics performance progress standing status student studies study studying learning learn revision revise practice practise prepare preparation '
        . 'course courses coursework subject subjects class classes semester term enrolled enrollment enrolment enroll enrol '
        . 'assessment assessments component components mark marks score scores grade grades result results point points average prediction predicted predict predictions '
        . 'estimate estimated estimating expected expect expecting likely likelihood chance chances probability outlook forecast forecasted '
        . 'risk risks risky high medium low level warning danger concern concerned trouble struggling struggle difficulties difficult struggling failing fail failure pass passing '
        . 'behind falling at jeopardy jeopardise jeopardize track ontrack passing borderline safe worrying worried weaker strength strengths weakness weaknesses problem problematic problems '
        . 'improve improves improvement improving increase boost raise strengthen strengthenings focus priority priorities prioritise prioritize prioritising prioritizing '
        . 'recommend recommendable recommendation recommendations suggest suggestions advice tips guidance plan plans planning work working target targets aim reach achieve '
        . 'midterm midterms mid term terms assignment assignments quiz quizzes test tests participation participate participating project projects examination examinations exam exams final finals '
        . 'attendance attend attended attending presence present absent absence absences missing missed miss skipped skip sessions session lectures lecture lectures '
        . 'lecturer lecturers instructor instructors teacher teachers professor professors advisor advisors adviser advisers mentor mentors '
        . 'record recorded records report reports actual total totals breakdown summary overview overall lowest highest '
        . 'assigned contact responsible taught teaches teaching doing done did doing well enough poorly struggling trouble '
        . 'perform performed performing need needs needing attention attention require requires requiring effort efforts action actions areas area start step steps '
        . 'selected named specific previously discussed subjecttoken '
        . 'consider considered indicates indicate signal signals support assistance assist helpful together ready an overview information details provide '
        . 'take going headed heading toward towards end finish finishing finishing obtain obtain receive received expecting outcome outcomes '
        . 'academically academically focus prioritization prioritisation keep understand understands'
    ), true);
    return $words;
}

/** Map an explicit course to a neutral token before sending text. An unfamiliar
 *  word causes a local fallback rather than erasing potentially important meaning.
 */
function chat_llm_sanitise_question(string $q, ?array $sub, array $catalogue): ?string
{
    if ($sub !== null) {
        $code = strtolower((string) ($sub['code'] ?? ''));
        $refs = array_merge([(string) ($sub['name'] ?? ''), (string) ($sub['short'] ?? ''), $code],
            (array) ($sub['aliases'] ?? []));
        foreach ($catalogue as $row) {
            if (strcasecmp((string) ($row['code'] ?? ''), $code) === 0) $refs[] = (string) ($row['name'] ?? '');
        }
        $refs = array_values(array_filter(array_map(static fn($v) => is_string($v) ? chat_normalise($v) : '', $refs)));
        usort($refs, static fn($a, $b) => strlen($b) <=> strlen($a));
        // Match an optional space in a valid course code as well.
        if (preg_match('/^[a-z]{4}[0-9]{4}$/D', $code)) {
            $pattern = '/\b' . substr($code, 0, 4) . '\s*' . substr($code, 4) . '\b/u';
            $q = preg_replace($pattern, ' subjecttoken ', $q) ?? $q;
        }
        foreach ($refs as $ref) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($ref, '/') . '(?![\p{L}\p{N}])/u';
            $q = preg_replace($pattern, ' subjecttoken ', $q) ?? $q;
        }
    }
    // If another course is explicitly mentioned, prefer the original local
    // path rather than forwarding its title or letting the model pick a course.
    foreach ($catalogue as $row) {
        if ($sub !== null && strcasecmp((string) ($row['code'] ?? ''), (string) ($sub['code'] ?? '')) === 0) continue;
        $name = chat_normalise((string) ($row['name'] ?? ''));
        if ($name !== '' && chat_word($q, $name)) return null;
        $guide = spp_subject_tips_catalogue()[strtoupper((string) ($row['code'] ?? ''))] ?? null;
        foreach ($guide['aliases'] ?? [] as $alias) {
            if (chat_word($q, chat_normalise($alias))) return null;
        }
    }
    // Never send scores, dates, IDs, email/URL text or arbitrary punctuation.
    if (preg_match('/[0-9@#%$=<>\[\]{}\/\\\\]|https?:|www\./iu', $q)) return null;
    // Do not send non-Latin text; language checking also happened upstream.
    if (preg_match('/(?!\p{Latin})\p{L}/u', $q)) return null;
    $clean = strtolower(trim(preg_replace('/[\s.,?!:;\x22\x27()\-]+/u', ' ', $q) ?? $q));
    if (!preg_match('/^[a-z ]+$/D', $clean)) return null;
    $tokens = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens || count($tokens) > 38) return null;
    $approved = chat_llm_intent_words();
    foreach ($tokens as $token) if (!isset($approved[$token])) return null;
    // Reconstruct using only exact vocabulary tokens; course names/codes never leave.
    return implode(' ', $tokens);
}

/** The model can distinguish these candidate intents, but cannot expand scope.
 *  Each offered action requires a local, academic evidence word.
 */
function chat_llm_intent_candidates(string $text, bool $hasSubject): array
{
    $word = static fn(string ...$terms): bool => chat_word($text, ...$terms);
    $academic = $hasSubject || $word('academic','academics','performance','progress','study','studies','course','courses','subject','subjects','class','classes','coursework','assessment','assessments','mark','marks','grade','grades','score','scores','attendance','risk','risks','quiz','quizzes','midterm','assignments','assignment','participation','projects','project','lecturer','lecturers','advisor','advisors','adviser','instructor','teacher','predicted','prediction','final','exam','exams','semester','result','results');
    if (!$academic) return [];
    $c = [];
    if ($word('risk','risks','risky','danger','warning','jeopardy','safe','borderline','fail','failing','failure','pass','passing','standing','status','outlook','progress')) $c[] = 'RISK';
    if ($word('predicted','prediction','predict','estimated','estimate','expected','expect','forecast','forecasted','grade','grades','mark','marks','score','scores','total','final','pass','passing','fail','failing','outcome','outcomes','result','results')) $c[] = 'FINAL';
    if ($word('problem','problematic','problems','weak','weakest','weaker','worst','struggling','struggle','behind','trouble','concern','concerned','difficult','difficulties','attention','lowest','failing','failure','jeopardy')) $c[] = 'PROBLEM';
    if ($word('best','strongest','stronger','highest','strength','strengths')) $c[] = 'BEST';
    if ($word('improve','improving','improvement','better','boost','raise','strengthen','focus','priority','priorities','prioritise','prioritize','prioritising','prioritizing','recommend','recommendation','recommendations','suggest','suggestions','advice','tips','guidance','plan','preparation','steps','efforts','practice','practise','work','working','attention','effort')) $c[] = 'IMPROVE';
    if ($word('attendance','attend','attended','attending','presence','present','absence','absences','absent','miss','missed','skip','skipped')) $c[] = 'ATTENDANCE';
    if ($word('lecturer','lecturers','instructor','instructors','teacher','teachers','professor','professors','teaches','taught','teaching')) $c[] = 'LECTURER';
    if ($word('advisor','advisors','adviser','advisers','mentor','mentors')) $c[] = 'ADVISOR';
    if ($word('mark','marks','score','scores','result','results','assessment','assessments','coursework','breakdown','summary','overview','record','recorded','records','actual')) $c[] = 'MARKS';
    if ($word('why','explain','indicates','indicate','signal','signals') && $word('risk','risks','prediction','predicted','predict','warning','danger','failing','fail')) $c[] = 'WHY_RISK';
    if ($word('midterm','midterms') || chat_has($text, 'mid term')) $c[] = 'MIDTERM';
    if ($word('assignments','assignment')) $c[] = 'ASSIGNMENTS';
    if ($word('quiz','quizzes')) $c[] = 'QUIZZES';
    if ($word('participation','participate','participating')) $c[] = 'PARTICIPATION';
    if ($word('project','projects')) $c[] = 'PROJECTS';
    // A recorded assessment question is not a predicted overall grade query.
    // Narrow obvious assessment lookups without deciding ambiguous intents.
    $single = array_values(array_intersect($c, ['MIDTERM','ASSIGNMENTS','QUIZZES','PARTICIPATION','PROJECTS']));
    if (count($single) === 1 && $word('mark','marks','score','scores','result','results','recorded')
        && !$word('predicted','prediction','predict','final','risk','why','improve','better','boost','raise','focus','tips','advice','plan','expected','estimate','likely')) return $single;
    return array_values(array_unique($c));
}

/** Strict JSON parser. Cloud text is never a command, SQL, subject code or API path. */
function chat_llm_parse_intent(?string $raw, array $candidates): ?array
{
    if ($raw === null || strlen($raw) > 1200) return null;
    $data = json_decode($raw, true);
    if (!is_array($data) || array_diff(array_keys($data), ['intent','intro']) || !is_string($data['intent'] ?? null)) return null;
    $intent = strtoupper(trim($data['intent']));
    if (!in_array($intent, $candidates, true)) return null;
    $intro = chat_ollama_validate_text($data['intro'] ?? null);
    if ($intro !== null) {
        // A neutral introduction, never a claim about results or a new instruction.
        $lead = chat_normalise($intro);
        $introWords = preg_split('/[\s.,!?;:\x22\x27()\-]+/u', $lead, -1, PREG_SPLIT_NO_EMPTY);
        $approved = chat_llm_intent_words();
        if (mb_strlen($intro) > 125 || str_word_count($intro) > 18 || str_contains($intro, '?')
            || !preg_match("/^(?:here(?:'s| is| are)|let(?:'s| us)|i can (?:show|check|help|explain|review)|we can (?:review|look at))\b/iu", $intro)
            || preg_match("/\b(?:you are|you.re|you have|you will|you.ll|high risk|low risk|medium risk|pass|fail|failing|guarantee)\b/iu", $intro)
            || array_filter($introWords, static fn($w) => !isset($approved[$w]))) {
            $intro = null;
        }
    }
    return ['intent' => $intent, 'intro' => $intro];
}

/** Cloud classification uses restricted wording and candidate names only. */
function chat_llm_classify(string $q, ?array $sub, array $catalogue): ?array
{
    if (!chat_llm_routing_enabled() || chat_ollama_config() === null) return null;
    // Keep numerical what-if, combined requests, record edits, official facts,
    // system navigation, academic integrity and private-information requests local.
    if (chat_final_target_request($q)
        || chat_flow_unrelated_help($q)
        || preg_match('/\b(?:what if|suppose|if i|cgpa|gpa|accuracy|model accuracy|random forest|ridge regression|system|website|password|secret|key|email|matric|student id|id number|another|someone else|other student|friend|classmate|change|edit|update|delete|remove|modify|reset|enroll|enrol|enrollment|enrolment|register|registration|compare|overall|average|all|every|each|both|and|or)\b/u', $q)
        || count(chat_flow_advice_assessments($q)) > 1) return null;
    $text = chat_llm_sanitise_question($q, $sub, $catalogue);
    if ($text === null) return null;
    $candidates = chat_llm_intent_candidates($text, $sub !== null);
    if (!$candidates) return null;
    // Only academic intent words and a neutral subject marker are included.
    $system = 'You classify a student question for a Student Performance Prediction system. The question contains only approved words; subjecttoken denotes the student-specified subject. '
        . 'Choose exactly one offered intent, based on meaning rather than keyword priority: RISK = predicted risk level, FINAL = predicted final mark or grade, PROBLEM = which subject needs attention, BEST = strongest subject, IMPROVE = how to improve/study plan, '
        . 'ATTENDANCE = attendance record, LECTURER = who teaches, ADVISOR = assigned advisor, MARKS = recorded coursework marks, WHY_RISK = prediction reasons, MIDTERM/ASSIGNMENTS/QUIZZES/PARTICIPATION/PROJECTS = recorded mark for that assessment. '
        . 'If unclear, mixed, off-topic, about another person, or requesting changes, choose UNSUPPORTED. '
        . 'Return ONLY a JSON object with intent and intro. The intro is one short neutral English sentence introducing the locally retrieved answer, with no actual grades, marks, claims about the student, numbers, guarantees, or questions. '
        . 'Do not give the actual answer or choose a subject. Example: {"intent":"MARKS","intro":"Here are your recorded coursework marks."}';
    $context = json_encode(['question_words' => $text, 'subject_specified' => $sub !== null, 'offered_intents' => $candidates],
        JSON_UNESCAPED_UNICODE);
    if (!is_string($context)) return null;
    $raw = chat_ollama_request_raw($system, $context);
    return chat_llm_parse_intent($raw, $candidates);
}

/** Route only through existing read-only local handlers. */
function chat_llm_dispatch(array $route, array $user, ?array $rec, ?array $sub,
    bool $authorized, array $catalogue): ?array
{
    $intent = $route['intent'];
    $code = $sub['code'] ?? null;
    // Generic risk/improvement requests still require subject selection.
    if ($intent === 'RISK' && $code === null) {
        $result = chat_plan_prompt($rec, '', true);
        $result['llm_routed'] = true;
        return $result;
    }
    if ($intent === 'IMPROVE' && $code === null) {
        $result = chat_plan_prompt($rec);
        $result['llm_routed'] = true;
        return $result;
    }
    // The model only selects an enum; PHP constructs the canonical request.
    $questions = [
        'RISK' => 'What is my predicted risk level', 'FINAL' => 'What is my predicted final mark',
        'PROBLEM' => 'What is my problematic course', 'BEST' => 'What is my strongest academic subject',
        'IMPROVE' => 'How can I improve my academic performance', 'ATTENDANCE' => 'What is my attendance',
        'LECTURER' => 'Who is my lecturer', 'ADVISOR' => 'Who is my academic advisor',
        'MARKS' => 'What are my recorded marks', 'WHY_RISK' => 'Why this prediction',
        'MIDTERM' => 'What are my midterm marks', 'ASSIGNMENTS' => 'What are my assignment marks',
        'QUIZZES' => 'What are my quiz marks', 'PARTICIPATION' => 'What are my participation marks',
        'PROJECTS' => 'What are my project marks',
    ];
    if (!isset($questions[$intent])) return null;
    // Comparisons and adviser are account-wide, not course-specific.
    if (in_array($intent, ['PROBLEM', 'BEST', 'ADVISOR'], true) && $code !== null) return null;
    // Keep the assessment-specific advice details in the pre-existing local path.
    $question = $questions[$intent] . ($code === null ? '' : ' for ' . $code) . '?';
    // Avoid implicit worst-subject selection for recorded-mark queries.
    if ($code === null && in_array($intent, ['MARKS','MIDTERM','ASSIGNMENTS','QUIZZES','PARTICIPATION','PROJECTS'], true)
        && count(chat_plan_subjects($rec)) > 1) {
        return ['reply' => 'Which subject would you like to check? Please include the subject name, abbreviation or course code in your question.',
            'intent' => 'clarify', 'course' => null, 'llm_routed' => true];
    }
    // The last boolean disables recursive cloud routing; the local safety checks
    // and enrollment checks run again against the actual authenticated record.
    $result = chat_flow_reply($user, $question, $rec, $code, $authorized, $catalogue, null, false);
    if (($result['intent'] ?? '') === 'unrelated') return null;
    // Only use generated introductions with a successful compatible data route.
    $expected = [
        'RISK' => ['risk','final'], 'FINAL' => ['final'], 'PROBLEM' => ['problem'],
        'BEST' => ['best'], 'ATTENDANCE' => ['attendance'], 'LECTURER' => ['lecturer'],
        'ADVISOR' => ['advisor'], 'MARKS' => ['marks','subject_detail'], 'WHY_RISK' => ['why'],
        'MIDTERM' => ['assessment'], 'ASSIGNMENTS' => ['assessment'], 'QUIZZES' => ['assessment'],
        'PARTICIPATION' => ['assessment'], 'PROJECTS' => ['assessment'], 'IMPROVE' => ['model_plan','model_plan_llm'],
    ];
    $actual = $result['intent'] ?? '';
    if (!in_array($actual, $expected[$intent] ?? [], true)
        && !in_array($actual, ['subject_unenrolled','subject_pending','subject_missing','clarify','risk_subject_select','model_plan_select'], true)) return null;
    $result['llm_routed'] = true;
    // Study plans already have their own LLM explanation. Never prefix mandatory choices.
    if (is_string($route['intro'] ?? null) && in_array($actual, $expected[$intent] ?? [], true)
        && $intent !== 'IMPROVE' && !empty($rec['courses'])) {
        $result['reply'] = $route['intro'] . "\n\n" . $result['reply'];
        $result['llm_generated'] = true;
    }
    return $result;
}
