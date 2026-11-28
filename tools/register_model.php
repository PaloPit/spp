<?php
/**
 * Register (and activate) a trained model file. Normally not needed: a new ml/models/risk_model.json is
 * picked up automatically on the next request. Use this to activate a different file.
 *   php tools/register_model.php [ml/models/risk_model.json]
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ml.php';
$path = $argv[1] ?? RiskModel::DEFAULT_ARTIFACT;
$id = RiskModel::register($path, true);
echo "Model #$id ($path) is now active. Run: php tools/rescore.php  to update existing predictions.\n";
