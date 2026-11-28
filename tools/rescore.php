<?php
/** Re-run predictions for every record that was not scored by the active model (run after retraining). */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/records.php';
$r = rec_rescore_all();
echo "Re-scored {$r['rescored']} course records with model {$r['modelVersion']}.\n";
