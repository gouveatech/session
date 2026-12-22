<?php

declare(strict_types=1);

/*
 * Worker process for the concurrency tests. It opens the same real backend as the parent test, runs one
 * scenario against a session identifier, and reports through its exit code and one JSON line on stdout.
 * Exit codes: 0 success, 3 conflict (write refused), 4 lock wait timeout, 5 a live session was replaced by
 * a new one, 1 unexpected failure.
 */

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionConflictException;
use GouveaTech\Session\Exception\SessionLockTimeoutException;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;
use GouveaTech\Session\Tests\Support\BackendFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$job = json_decode(base64_decode($argv[1] ?? '', true) ?: '', true);
if (!is_array($job) || !is_array($job['backend'] ?? null) || !is_string($job['mode'] ?? null) || !is_string($job['id'] ?? null)) {
    fwrite(STDERR, "invalid job\n");
    exit(1);
}

/** @var array{type: string} $spec */
$spec = $job['backend'];
$mode = $job['mode'];
$sessionId = $job['id'];
$iterations = is_int($job['iterations'] ?? null) ? $job['iterations'] : 1;
$holdMilliseconds = is_int($job['hold'] ?? null) ? $job['hold'] : 0;
$lockTtl = is_int($job['lockTtl'] ?? null) ? $job['lockTtl'] : 30_000;
$lockWait = is_int($job['lockWait'] ?? null) ? $job['lockWait'] : 60_000;
$label = is_string($job['label'] ?? null) ? $job['label'] : 'worker';

$backend = BackendFactory::create($spec);
$configuration = new SessionConfiguration();
$namespace = new SessionNamespace('concurrency-app');
$options = new DistributedSessionOptions(lockTtlMilliseconds: $lockTtl, lockWaitMilliseconds: $lockWait, retryIntervalMilliseconds: 5);
$report = ['label' => $label];

try {
    switch ($mode) {
        case 'increment':
            for ($i = 0; $i < $iterations; $i++) {
                $store = new DistributedSessionStore($backend, $namespace, $options);
                $store->start($configuration, $sessionId);
                if ($store->id() !== $sessionId) {
                    fwrite(STDOUT, json_encode($report + ['result' => 'replaced', 'iteration' => $i]) . "\n");
                    exit(5);
                }
                $count = $store->get('count');
                $store->set('count', (is_int($count) ? $count : 0) + 1);
                $store->set('last', $label);
                usleep(random_int(0, 2_000));
                $store->close();
            }
            break;
        case 'hold':
            $store = new DistributedSessionStore($backend, $namespace, $options);
            $store->start($configuration, $sessionId);
            $report['opened'] = $store->id();
            fwrite(STDOUT, json_encode(['label' => $label, 'locked' => true]) . "\n");
            fflush(STDOUT);
            usleep($holdMilliseconds * 1000);
            $store->set('writer', $label);
            $store->close();
            break;
        case 'crash':
            $store = new DistributedSessionStore($backend, $namespace, $options);
            $store->start($configuration, $sessionId);
            $store->set('writer', 'crashed-' . $label);
            // Leave without close(): the lock stays until its lease expires.
            fwrite(STDOUT, json_encode(['label' => $label, 'locked' => true]) . "\n");
            exit(0);
        case 'rotate':
            $store = new DistributedSessionStore($backend, $namespace, $options);
            $store->start($configuration, $sessionId);
            $report['sawOriginal'] = $store->get('origin') === 'seed';
            $report['openedExisting'] = $store->id() === $sessionId;
            $store->regenerate();
            $report['newId'] = $store->id();
            $store->set('rotatedBy', $label);
            usleep(random_int(0, 5_000));
            $store->close();
            break;
        default:
            throw new RuntimeException('Unknown mode.');
    }
} catch (SessionConflictException) {
    fwrite(STDOUT, json_encode($report + ['result' => 'conflict']) . "\n");
    exit(3);
} catch (SessionLockTimeoutException) {
    fwrite(STDOUT, json_encode($report + ['result' => 'timeout']) . "\n");
    exit(4);
} catch (Throwable $failure) {
    fwrite(STDERR, get_class($failure) . ': ' . $failure->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, json_encode($report + ['result' => 'ok']) . "\n");
exit(0);
