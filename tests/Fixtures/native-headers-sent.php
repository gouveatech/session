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
