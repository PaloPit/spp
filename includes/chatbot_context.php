<?php
/** Model-derived study plan. No SQL, student identifiers or raw chat text leave this module. */
declare(strict_types=1);

function chat_model_plan(RiskModel $model, array $course): array
{
    // Recompute both baseline and scenarios with the SAME active model, not cached predictions.
    $scores = $course['scores'];
    $base = $model->predict($scores);
    $items = [];
    foreach (CHAT_KEYS as $key) {
        $new = min(100.0, (float) $scores[$key] + 10.0);
        if ($new <= $scores[$key]) continue;
        $scenario = $scores;
        $scenario[$key] = $new;
        $p = $model->predict($scenario);
        $items[] = ['key' => $key, 'from' => (float) $scores[$key], 'to' => $new,
            'risk' => $p['risk'], 'risk_drop' => round($base['probs']['High Risk'] - $p['probs']['High Risk'], 4),
            'mark_gain' => round($p['predictedTotal'] - $base['predictedTotal'], 2)];
    }
    // Prefer a reduction in high-risk probability, then predicted mark improvement.
    // Forests are not necessarily monotonic: never present a worse scenario as a benefit.
    $items = array_values(array_filter($items, fn($i) => $i['risk_drop'] >= 0 && $i['mark_gain'] >= 0
        && ($i['risk_drop'] > 0 || $i['mark_gain'] > 0)
        && CHAT_RISK_RANK[$i['risk']] >= CHAT_RISK_RANK[$base['risk']]));
    usort($items, fn($a, $b) => $b['risk_drop'] <=> $a['risk_drop'] ?: $b['mark_gain'] <=> $a['mark_gain'] ?: strcmp($a['key'], $b['key']));
    return ['baseline' => $base, 'priorities' => array_slice($items, 0, 3)];
}

function chat_model_context(array $plan): array
{
    // Explicit allowlist: do not serialize the record, exact marks, probabilities, course or chat.
    $risk = $plan['baseline']['risk'];
    $priorities = [];
    foreach ($plan['priorities'] as $item) {
        $key = $item['key'];
        $priorities[] = ['assessment' => CHAT_LABELS[$key], 'approved_tip' => $key === 'projects' ? 'Plan your milestones and show your progress to your lecturer early.' : CHAT_TIPS[$key]];
    }
    return ['risk_category' => $risk, 'ordered_priorities' => $priorities];
}

function chat_model_plan_reply(RiskModel $model, array $course, bool $academicAuthorized): array
{
    if (($course['final'] ?? null) !== null) {
        return ['reply' => 'This course already has a recorded final result. Ask your lecturer or advisor about future improvement options.', 'intent' => 'model_plan', 'course' => $course['code']];
    }
    $plan = chat_model_plan($model, $course);
    $base = $plan['baseline'];
    $reply = '🎯 **Your study plan for ' . chat_label($course) . "**\n\n"
        . '🚦 **Current risk level:** ' . (CHAT_RISK_ICON[$base['risk']] ?? '') . ' ' . $base['risk'] . "\n"
        . '📊 **Estimated final mark:** ' . chat_fmt($base['predictedTotal']) . "/100\n\n";
    if ($plan['priorities']) {
        $reply .= "📚 **What should you focus on first?**\n\n"
            . "Based on your current results, try these individual score targets.\n\n";
    }
    foreach ($plan['priorities'] as $i => $item) {
        $key = $item['key'];
        $reply .= ($i + 1) . '. ' . CHAT_ICONS[$key] . ' **' . CHAT_LABELS[$key] . '**' . "\n"
            . '   🎯 Aim to improve from '
            . chat_fmt($item['from']) . '% to ' . chat_fmt($item['to']) . "%.\n"
            . '   💡 ' . CHAT_TIPS[$key] . "\n";
        if ($item['risk_drop'] > 0) {
            $reply .= "   🛡️ This could lower your chance of being at high risk.\n";
        }
        if ($item['mark_gain'] > 0) {
            $reply .= '   📈 Your estimated final mark could increase by about ' . chat_fmt($item['mark_gain']) . " marks out of 100.\n";
        }
        $reply .= "\n";
    }
    if (!$plan['priorities']) {
        $reply .= "💡 I could not find a clear improvement target from the scores I checked. Ask your lecturer what you can work on next.\n\n";
    }
    // Every prediction and target above remains local. Ollama gets only the
    // allowlisted assessment names and generic tips, if explicitly enabled.
    if (!empty($plan['priorities'])) {
        $explanation = null;
        if (chat_ollama_selected()) {
            $explanation = chat_ollama_study_advice(array_column($plan['priorities'], 'key'));
        } elseif ($academicAuthorized) {
            $explanation = chat_llm_model_explanation(chat_model_context($plan));
        }
        if ($explanation !== null) {
            $label = chat_ollama_selected() ? 'Ollama Cloud study advice' : 'A little advice';
            $reply = rtrim($reply) . "\n\n🤖 **" . $label . ":** " . $explanation;
            return ['reply' => $reply, 'intent' => 'model_plan_llm', 'course' => $course['code']];
        }
    }
    return ['reply' => rtrim($reply), 'intent' => 'model_plan', 'course' => $course['code']];
}
