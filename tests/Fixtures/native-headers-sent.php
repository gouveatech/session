<?php

declare(strict_types=1);

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Storage\NativePhpSessionStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (ini_set('session.save_path', sys_get_temp_dir()) === false) {
    exit(2);
}

$mode = $argv[1] ?? '';
if (str_starts_with($mode, 'raw-')) {
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');

    if ($mode === 'raw-start') {
        echo 'body-before-raw-start';
        flush();
        $started = @session_start();
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_abort();
        }

        exit($started ? 0 : 1);
    }

    if (!@session_start()) {
        exit(2);
    }
    echo 'body-before-raw-regenerate';
    flush();
    $regenerated = @session_regenerate_id(true);
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_abort();
    }

    exit($regenerated ? 1 : 0);
}

$store = new NativePhpSessionStore();
$configuration = new SessionConfiguration(name: 'GTHeadersSentProbe' . bin2hex(random_bytes(3)));

if ($mode === 'handler-failure') {
    $handler = new class implements SessionHandlerInterface {
        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            throw new RuntimeException('Injected secret storage failure.');
        }

        public function write(string $id, string $data): bool
        {
            return true;
        }

        public function destroy(string $id): bool
        {
            return true;
        }

        public function gc(int $max_lifetime): int
        {
            return 0;
        }
    };

    if (!session_set_save_handler($handler, true)) {
        exit(2);
    }
    try {
        $store->start($configuration);
    } catch (GouveaTech\Session\Exception\SessionStorageException) {
        echo 'handler-failure-failed-closed';
        exit(0);
    }

    exit(1);
}

if ($mode === 'start') {
    echo 'body-before-start';
    flush();
    try {
        $store->start($configuration);
    } catch (SessionStateException) {
        exit(0);
    }

    exit(1);
}

$store->start($configuration);
echo 'body-before-rotation';
flush();
try {
    $store->regenerate();
} catch (SessionStateException) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_abort();
    }

    exit(0);
}

exit(1);
