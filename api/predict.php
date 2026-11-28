<?php
/** POST what-if prediction for the lecturer's simulator (nothing is saved). JSON: { scores:{...5 scores} } */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer', 'advisor']);
if (!is_post()) {
    api_error('POST required.', 405);
}
$b = api_body();
$scores = [];
foreach (REC_SCORE_FIELDS as $k) {
    $v = rec_num($b['scores'][$k] ?? null);
    if ($v === null || $v < 0 || $v > 100) {
        api_error(REC_SCORE_LABELS[$k] . ' must be a number from 0 to 100.', 422);
    }
    $scores[$k] = $v;
}
api_out(['ok' => true, 'prediction' => RiskModel::active()->predict($scores)]);
