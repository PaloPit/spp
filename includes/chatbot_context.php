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
    $reply = '🎯 **Model-based improvement plan for ' . chat_label($course) . "**\n\n"
        . 'Predicted risk: **' . $base['risk'] . '**. Predicted final mark: **' . chat_fmt($base['predictedTotal']) . "/100**.\n\n"
        . "I tested increasing each assessment by up to 10 percentage points separately, using the active risk and final-mark models. Priorities are ranked by reduction in predicted high-risk probability, then predicted mark gain.\n\n";
    foreach ($plan['priorities'] as $i => $item) {
        $key = $item['key'];
        $reply .= ($i + 1) . '. **' . CHAT_LABELS[$key] . '**: ' . chat_fmt($item['from']) . '% → ' . chat_fmt($item['to']) . '%; '
            . 'estimated high-risk probability reduction ' . chat_fmt($item['risk_drop'] * 100) . ' percentage points; predicted mark gain '
            . chat_fmt($item['mark_gain']) . '. ' . CHAT_TIPS[$key] . "\n";
    }
    if (!$plan['priorities']) $reply .= "No tested assessment increase improved either outcome without worsening the other. Discuss available options with your lecturer.\n";
    $reply .= "\nThese are hypothetical model estimates, not causal effects or guarantees. Recorded marks may not be changeable; check with your lecturer.";
    // Only the supplementary explanation is external. The plan is always produced locally.
    if ($academicAuthorized && !empty($plan['priorities'])) {
        $explanation = chat_llm_model_explanation(chat_model_context($plan));
        if ($explanation !== null) {
            $reply .= "\n\n🤖 **AI explanation (supplementary):** " . $explanation;
            return ['reply' => $reply, 'intent' => 'model_plan_llm', 'course' => $course['code']];
        }
        $reply .= "\n\nAI explanation unavailable or disabled; the model-based plan above is still valid.";
    }
    return ['reply' => $reply, 'intent' => 'model_plan', 'course' => $course['code']];
}
