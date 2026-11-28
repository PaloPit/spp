<?php
/** POST (advisor) add an advising note for one of the advisor's own advisees. JSON: { matric, note } */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['advisor']);
if (!is_post()) {
    api_error('POST required.', 405);
}
$b = api_body();
$note = trim((string) ($b['note'] ?? ''));
if ($note === '' || mb_strlen($note) > 4000) {
    api_error('Please write a note (up to 4000 characters).', 422);
}
$st = db()->prepare('SELECT id FROM student_records WHERE matric_no = ? AND advisor_id = ?');
$st->execute([strtoupper((string) ($b['matric'] ?? '')), $user['id']]);
$srId = $st->fetchColumn();
if (!$srId) {
    api_error('That student is not one of your advisees.', 403);
}
rec_add_note((int) $srId, (int) $user['id'], $note);
$rows = rec_build([(int) $srId], true);
api_out(['ok' => true, 'notes' => $rows[0]['notes'] ?? []]);
