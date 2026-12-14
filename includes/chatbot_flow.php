<?php
/** Local scope and subject routing. No raw questions or student records are sent to an LLM. */
declare(strict_types=1);

function chat_flow_decline(): array
{
    return ['reply' => 'Sorry, I cannot answer this question. This is a student performance prediction system. I can answer related questions only.' . "\n\nWould you like to continue in a new chat?", 'intent' => 'unrelated', 'course' => null];
}


/** State transition for the latest bot turn; no user-supplied session or course IDs. */
function chat_flow_choice(?string $intent, string $message): ?string
{
    $choice = trim(chat_normalise($message), " ?!.\t\n");
    $yes = in_array($choice, ['yes', 'yes please', 'yeah', 'y', 'ya', 'continue', 'start new chat'], true);
    $no = in_array($choice, ['no', 'no thanks', 'no thank you', 'n', 'tidak', 'tak'], true);
    if ($intent === 'chat_ended') return 'ended';
    if ($intent === 'unrelated') {
        if ($yes) return 'fresh';
        if ($no) return 'end';
        // Do not block a distress message while waiting for Yes/No.
        if (preg_match('/kill myself|suicid|end my life|want to die|self.?harm|hurt myself|overwhelm|burnout|anxious|depress|panic|hopeless|stressed/u', $choice)) return null;
        return 'ask_choice';
    }
    if ($intent === 'subject_unenrolled') {
        if ($yes) return 'enroll';
        if ($no) return 'skip_enroll';
    }
    return null;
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

function chat_flow_related(string $q): bool
{
    // Conservative local scope gate. Explicit academic anchors or short conversational
    // controls are required; generic words such as why, explain, help and tips are not enough.
    return chat_final_target_request($q)
        || (bool) preg_match('/\b(?:academic|coursework|assessment[s]?|mid[ -]?term|assignment[s]?|quiz(?:zes)?|participation|attendance|lecturer[s]?|advisor[s]?|enroll(?:ed|ment)?|enrol(?:led|ment)?|semester|cgpa|gpa|predicted (?:mark|grade|final|risk)|prediction model|student performance|risk level|my (?:risk|grade[s]?|mark[s]?|score[s]?|result[s]?|performance|course[s]?|subject[s]?|status)|final (?:exam|mark|grade|result)|problematic (?:course|subject)|study (?:plan|tips|guide)|each subject|all subjects|enrolled subjects|grade weightage|pass or fail|will i pass|can i pass|model[- ]based|random forest|ridge regression)\b/u', $q)
        || (chat_has($q, 'what if', 'suppose') && chat_word($q, 'projects', 'project', 'midterm', 'assignments', 'quizzes', 'participation'))
        || (bool) preg_match('/^(?:hi|hello|hey|hai|salam|help|menu|thanks|thank you|bye|goodbye|who are you|what can you do|how can i improve|why this prediction|how am i doing|what is my risk|which assessment should i improve first|how accurate is the prediction|bagaimana saya boleh meningkatkan prestasi akademik saya)[ ?.!,]*$/u', $q);
}

function chat_flow_reply(array $user, string $message, ?array $rec, ?string $lastCourse, bool $authorized, array $catalogue): array
{
    $q = chat_normalise($message);
    $q = trim(preg_replace('/^[^\p{L}\p{N}]+/u', '', $q) ?? $q);
    // Safety support is kept local and takes precedence over topic rejection.
    if (preg_match('/kill myself|suicid|end my life|want to die|wanna die|self.?harm|hurt myself|don\'?t want to (live|be here)|no reason to live|better off dead|end it all|overwhelm|burnout|burnt out|burned out|anxious|anxiety|depress|give up|giving up|can\'?t cope|cannot cope|panic|hopeless|so stressed|very stressed|feel like a failure/u', $q)) {
        return chat_reply_local($user, $message, $rec, $lastCourse, false);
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
        if (preg_match('/\b(?:improve|improvement|recommendations?|study plan|priorit(?:y|ies))\b/u', $q) && !chat_has($q, 'what if', 'suppose')) {
            return chat_model_plan_reply(RiskModel::active(), $enrolled, $authorized);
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
    if (!chat_flow_related($q)) return chat_flow_decline();
    if (preg_match('/\b(?:improve|improvement|recommendations?|study plan|priorit(?:y|ies))\b/u', $q) && !chat_has($q, 'what if', 'suppose', 'how to enroll')) {
        $course = null;
        foreach ($rec['courses'] ?? [] as $c) if ($lastCourse && strcasecmp($c['code'], $lastCourse) === 0) { $course = $c; break; }
        $course = $course ?? (!empty($rec['courses']) ? chat_worst($rec) : null);
        if ($course) return chat_model_plan_reply(RiskModel::active(), $course, $authorized);
    }
    return chat_reply_local($user, $message, $rec, $lastCourse, $authorized);
}
