<?php
/**
 * GET  student records with their courses and predictions, worst risk first.
 *   ?q=text  ?risk=high,medium,low,none  ?limit=50  ?offset=0  ?matric=A22EC0001
 * Lecturers see everyone, advisors their advisees, students only themselves.
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer', 'advisor', 'student']);

$scope = api_scope($user);
$q = (string) ($_GET['q'] ?? '');
if (!empty($_GET['matric']) && $user['role'] !== 'student') {
    $q = '';
    $exact = strtoupper((string) $_GET['matric']);
    $scope['matric'] = $exact;
}
$riskMap = ['high' => 'High Risk', 'medium' => 'Medium Risk', 'low' => 'Low Risk', 'none' => 'none'];
$risks = [];
foreach (explode(',', (string) ($_GET['risk'] ?? '')) as $r) {
    if (isset($riskMap[trim($r)])) {
        $risks[] = $riskMap[trim($r)];
    }
}
$defaultLimit = $user['role'] === 'lecturer' ? 50 : 1000;
[$ids, $total] = rec_list_ids($scope, $q, $risks, (int) ($_GET['limit'] ?? $defaultLimit), (int) ($_GET['offset'] ?? 0));
api_out(['ok' => true, 'total' => $total, 'records' => rec_build($ids, $user['role'] !== 'student', $user['role'] === 'lecturer' ? (int) $user['id'] : null)]);
