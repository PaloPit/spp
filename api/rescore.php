<?php
/** POST (lecturer) re-run predictions for every record that was not scored by the active model (after retraining). */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/api.php';
$user = api_boot(['lecturer']);
if (!is_post()) {
    api_error('POST required.', 405);
}
set_time_limit(180);
api_out(['ok' => true] + rec_rescore_all());
