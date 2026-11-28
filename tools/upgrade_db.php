<?php
/**
 * Upgrade an EXISTING database created by an older version of this project (safe to run again):
 *
 *     php tools/upgrade_db.php
 *
 * The website also does this automatically the first time someone logs in after the files are replaced, so running it by hand
 * is optional. See includes/upgrade.php for what it changes. Fresh installs do not need it.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/upgrade.php';
spp_upgrade_db(db(), static function (string $m): void {
    echo $m, "\n";
});
echo spp_schema_current(db()) ? "Database is up to date.\n" : "Something is still out of date - see the messages above.\n";
