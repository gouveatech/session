<?php

declare(strict_types=1);

/*
 * Distributed session store on a disposable SQLite file, with synthetic data only:
 * strict identifiers, login rotation, tenant isolation, stale-write protection, logout and maintenance.
 * Encryption at rest is shown when gouveatech/encryption is installed.
 * Run: php examples/distributed/sqlite-store.php
 */

use GouveaTech\Encryption\Algorithm;
use GouveaTech\Encryption\Cipher;
use GouveaTech\Encryption\Contract\EncryptorInterface;
use GouveaTech\Encryption\EncryptionKey;
use GouveaTech\Encryption\KeyId;
use GouveaTech\Encryption\Keyring;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\MillisecondClockInterface;
use GouveaTech\Session\Exception\SessionConflictException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;
use GouveaTech\Session\Storage\Codec\EncryptedPayloadCodec;
use GouveaTech\Session\Storage\Distributed\DistributedSessionOptions;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionGarbageCollector;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;

$autoload = null;
foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__, 4) . '/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "Run composer install first.\n");
    exit(1);
}
require $autoload;

$path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-example-' . bin2hex(random_bytes(6)) . '.sqlite';

// Everything that holds the connection lives inside this function, so the file can be deleted afterwards
// (Windows refuses to delete a file that is still open).
$run = static function (string $path): void {
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Deployment step, never an HTTP request: create the table once.
    foreach (PdoSessionSchema::statements('sqlite') as $statement) {
        $pdo->exec($statement);
    }

    $backend = new PdoSessionBackend($pdo);
    $configuration = new SessionConfiguration();
    $codec = null;
    if (interface_exists(EncryptorInterface::class)) {
        $algorithm = Algorithm::XChaCha20Poly1305->isAvailable() ? Algorithm::XChaCha20Poly1305 : Algorithm::Aes256Gcm;
        $codec = new EncryptedPayloadCodec(new Cipher(new Keyring(EncryptionKey::generate(KeyId::fromString('example-1'))), $algorithm));
    }
    $session = static fn (string $tenant): SessionManager => new SessionManager(
        new DistributedSessionStore($backend, new SessionNamespace('example-app', $tenant), new DistributedSessionOptions(lockWaitMilliseconds: 0), $codec),
        $configuration,
        new GouveaTech\Session\Clock\SystemClock(),
    );

    $visitor = $session('acme');
    $visitor->start(str_repeat('f', 64));
    echo 'forged identifier replaced: ', $visitor->id() !== str_repeat('f', 64) ? 'yes' : 'no', PHP_EOL;
    $visitor->set('cart', ['sku-synthetic-1']);
    $anonymousId = $visitor->id();
    $visitor->close();

    $login = $session('acme');
    $login->start($anonymousId);
    $login->regenerate();
    $login->set('user', 'synthetic-user-7');
    $userId = $login->id();
    $login->close();
    echo 'login rotated the identifier: ', $userId !== $anonymousId ? 'yes' : 'no', PHP_EOL;

    $old = $session('acme');
    $old->start($anonymousId);
    echo 'pre-login identifier dead: ', $old->id() !== $anonymousId ? 'yes' : 'no', PHP_EOL;
    $old->abort();

    $otherTenant = $session('globex');
    $otherTenant->start($userId);
    echo 'other tenant sees the session: ', $otherTenant->has('user') ? 'yes' : 'no', PHP_EOL;
    $otherTenant->abort();

    $statement = $pdo->query('SELECT payload FROM gt_sessions');
    $raw = $statement === false ? '' : $statement->fetchColumn();
    $raw = is_string($raw) ? $raw : '';
    echo 'payload encrypted at rest: ', $codec === null ? 'skipped (gouveatech/encryption not installed)' : (str_starts_with((string) base64_decode($raw, true), 'gte1:') ? 'yes' : 'no'), PHP_EOL;

    // Advance the lease clock directly so the stale-writer example does not depend on runner speed.
    $leaseClock = new class ((int) floor(microtime(true) * 1000)) implements MillisecondClockInterface {
        public function __construct(public int $milliseconds)
        {
        }

        public function nowMilliseconds(): int
        {
            return $this->milliseconds;
        }

        public function advance(int $milliseconds): void
        {
            $this->milliseconds += $milliseconds;
        }
    };
    $leaseOptions = new DistributedSessionOptions(lockTtlMilliseconds: 100, lockWaitMilliseconds: 0);
    $slow = new DistributedSessionStore($backend, new SessionNamespace('example-app', 'acme'), $leaseOptions, $codec, $leaseClock);
    $slow->start($configuration, $userId);
    $slow->set('user', 'stale-writer');
    $leaseClock->advance(101);
    $fast = new DistributedSessionStore($backend, new SessionNamespace('example-app', 'acme'), $leaseOptions, $codec, $leaseClock);
    $fast->start($configuration, $userId);
    $fast->set('seen', true);
    $fast->close();
    try {
        $slow->close();
        echo 'stale write refused: no', PHP_EOL;
    } catch (SessionConflictException) {
        echo 'stale write refused: yes', PHP_EOL;
    }

    $logout = $session('acme');
    $logout->start($userId);
    $user = $logout->get('user');
    echo 'user after the stale write: ', is_string($user) ? $user : '(none)', PHP_EOL;
    $logout->invalidate();
    $after = $session('acme');
    $after->start($userId);
    echo 'session after logout: ', $after->has('user') ? 'still there' : 'gone', PHP_EOL;
    $after->abort();

    echo 'expired records collected: ', (new SessionGarbageCollector($backend))->collect(), PHP_EOL;
};

try {
    $run($path);
} finally {
    gc_collect_cycles();
    if (is_file($path) && !unlink($path)) {
        fwrite(STDERR, "The temporary database could not be deleted: {$path}\n");
        exit(1);
    }
}
