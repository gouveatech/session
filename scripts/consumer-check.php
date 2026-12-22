<?php

declare(strict_types=1);

/**
 * Installs the committed HEAD as a consumer would, with the optional integrations (Encryption, Multitenant,
 * DataLayer) from Packagist, checks the distributed files, and runs the examples and an integration smoke test
 * from vendor/gouveatech/session with the default and the authoritative class map autoloader.
 * Usage: php scripts/consumer-check.php
 */

require __DIR__ . '/support.php';

$root = dirname(__DIR__);
[$work, $app] = installConsumer($root, 'consumer', [
    'gouveatech/datalayer' => '^0.2.0',
    'gouveatech/encryption' => '^0.1.0',
    'gouveatech/http' => '^0.1.0',
    'gouveatech/multitenant' => '^0.1.0',
]);
$installed = $app . '/vendor/gouveatech/session';
assertDistributedFiles($installed);

file_put_contents($app . '/smoke.php', <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Multitenant\{Tenant, TenantContext, TenantId, TenantScope};
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Integration\Multitenant\TenantSessionNamespace;
use GouveaTech\Session\Storage\Backend\{PdoSessionBackend, PdoSessionSchema};
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;

$path = sys_get_temp_dir() . '/gt-session-consumer-' . bin2hex(random_bytes(4)) . '.sqlite';
$connection = Connection::connect(ConnectionConfig::sqlite($path));
foreach (PdoSessionSchema::statements('sqlite') as $statement) {
    $connection->executeStatement($statement);
}
$scope = new TenantScope();
$resolver = TenantSessionNamespace::resolver($scope, 'consumer');
$context = new TenantContext(new Tenant(TenantId::fromText('acme')));
$id = $scope->run($context, static function () use ($connection, $resolver): string {
    $store = new DistributedSessionStore(PdoSessionBackend::fromDataLayer($connection), $resolver);
    $store->start(new SessionConfiguration());
    $store->set('user', 'synthetic');
    $id = $store->id();
    $store->close();
    return $id;
});
$seen = $scope->run($context, static function () use ($connection, $resolver, $id): mixed {
    $store = new DistributedSessionStore(PdoSessionBackend::fromDataLayer($connection), $resolver);
    $store->start(new SessionConfiguration(), $id);
    $value = $store->get('user');
    $store->abort();
    return $value;
});
unset($connection);
gc_collect_cycles();
if (!unlink($path)) {
    echo "temporary database left behind\n";
    exit(1);
}
echo $seen === 'synthetic' ? "datalayer and multitenant integration ok\n" : "integration failed\n";
exit($seen === 'synthetic' ? 0 : 1);
PHP);

runExamples($app, $installed, [
    [['examples/distributed/sqlite-store.php'], 0, ['payload encrypted at rest: yes', 'stale write refused: yes', 'session after logout: gone', 'other tenant sees the session: no']],
    [['examples/distributed/redis-store.php'], getenv('GT_SESSION_REDIS_HOST') ? 0 : 64, []],
    [['examples/http/demo.php'], 0, []],
]);
foreach (['default' => [], 'authoritative' => ['--classmap-authoritative']] as $mode => $flags) {
    runCommand([composerBinary(), 'dump-autoload', '--no-interaction', ...$flags], $app);
    [$code, $out] = runCommand([PHP_BINARY, '-d', 'error_reporting=-1', $app . '/smoke.php'], $app);
    if ($code !== 0 || !str_contains($out, 'integration ok') || str_contains($out, 'Warning:')) {
        failCheck("integration smoke ({$mode}) failed", $out);
    }
    echo "ok  integration smoke ({$mode} autoloader)\n";
}

removeTree($work);
echo "consumer check passed\n";
