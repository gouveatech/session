<?php

declare(strict_types=1);

/**
 * Installs the committed HEAD with only its required dependencies: no Redis, Encryption, Multitenant or
 * DataLayer. The native store, the PDO backend on raw PDO and the HTTP example must work, and none of the
 * optional packages may be installed.
 * Usage: php scripts/minimal-check.php
 */

require __DIR__ . '/support.php';

$root = dirname(__DIR__);
[$work, $app] = installConsumer($root, 'minimal', []);
$installed = $app . '/vendor/gouveatech/session';
assertDistributedFiles($installed);

foreach (['gouveatech/encryption', 'gouveatech/multitenant', 'gouveatech/datalayer', 'gouveatech/authentication', 'gouveatech/cache', 'phpunit/phpunit'] as $optional) {
    if (is_dir($app . '/vendor/' . $optional)) {
        failCheck('an optional package was installed: ' . $optional);
    }
}

runExamples($app, $installed, [
    [['examples/distributed/sqlite-store.php'], 0, ['payload encrypted at rest: skipped', 'stale write refused: yes', 'session after logout: gone']],
    [['examples/http/demo.php'], 64, ['needs gouveatech/http']],
]);

removeTree($work);
echo "minimal check passed\n";
