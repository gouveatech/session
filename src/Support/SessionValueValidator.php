<?php

declare(strict_types=1);

namespace GouveaTech\Session\Support;

final class SessionValueValidator
{
    private const MAX_DEPTH = 16;
    private const MAX_ITEMS = 4096;
    private const MAX_STRING_BYTES = 65536;

    public static function isValid(mixed $value): bool
    {
        $items = 0;

        return self::visit($value, 0, $items);
    }

    private static function visit(mixed $value, int $depth, int &$items): bool
    {
        if ($depth > self::MAX_DEPTH || ++$items > self::MAX_ITEMS) {
            return false;
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        if (is_string($value)) {
            return strlen($value) <= self::MAX_STRING_BYTES;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && strlen($key) > 256) {
                return false;
            }

            if (!self::visit($item, $depth + 1, $items)) {
                return false;
            }
        }

        return true;
    }
}
