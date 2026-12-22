<?php

declare(strict_types=1);

/*
 * Distributed session store on Redis (ext-redis). Needs a disposable local server:
 *   GT_SESSION_REDIS_HOST=127.0.0.1 php examples/distributed/redis-store.php
 * Exits with 64 when no server is configured; nothing falls back to local storage.
 */

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Storage\Backend\RedisSessionBackend;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;

foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__, 4) . '/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        require $candidate;
        break;
    }
}

$host = getenv('GT_SESSION_REDIS_HOST');
if (!is_string($host) || $host === '' || !class_exists(Redis::class)) {
    fwrite(STDERR, "Set GT_SESSION_REDIS_HOST to a disposable Redis server and enable ext-redis.\n");
    exit(64);
}

$redis = new Redis();
$redis->connect($host, (int) (getenv('GT_SESSION_REDIS_PORT') ?: 6379), 2.0);
$backend = new RedisSessionBackend($redis, 'gt-example:' . bin2hex(random_bytes(4)) . ':');
$configuration = new SessionConfiguration();

$store = new DistributedSessionStore($backend, new SessionNamespace('example-app'));
$store->start($configuration);
$store->set('user', 'synthetic-user-7');
$id = $store->id();
$store->close();

$again = new DistributedSessionStore($backend, new SessionNamespace('example-app'));
$again->start($configuration, $id);
echo 'reopened from Redis: ', $again->get('user') === 'synthetic-user-7' ? 'yes' : 'no', PHP_EOL;
$again->destroy();
