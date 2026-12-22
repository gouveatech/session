<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Distributed;

use PHPUnit\Framework\TestCase;

/** Reads the disposable server settings; a required server that is not configured fails the run. */
final class ServerEnvironment
{
    public static function value(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function requireOrSkip(TestCase $test, string $service, string $variable, ?string $extension): void
    {
        $required = self::value('GT_SESSION_REQUIRE_' . $service) === '1';
        $problem = null;
        if ($extension !== null && !extension_loaded($extension)) {
            $problem = $extension . ' is not loaded';
        } elseif (self::value($variable) === null) {
            $problem = $variable . ' is not set';
        }
        if ($problem === null) {
            return;
        }
        if ($required) {
            $test::fail($service . ' session tests are required but ' . $problem . '.');
        }
        $test->markTestSkipped($service . ' session tests need a disposable server: ' . $problem . '.');
    }
}
