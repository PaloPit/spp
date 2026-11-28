<?php
/** GET cohort counts (KPI cards / donut) and the active model's evaluation. */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer', 'advisor', 'student']);

$info = RiskModel::active()->publicInfo();
api_out([
    'ok' => true,
    'summary' => $user['role'] === 'student' ? null : rec_summary(api_scope($user)),
    'model' => $info,
]);
