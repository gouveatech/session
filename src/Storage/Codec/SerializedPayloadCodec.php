<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Codec;

use GouveaTech\Session\Contract\SessionPayloadCodecInterface;
use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Storage\Distributed\SessionPayloadContext;
use GouveaTech\Session\Support\SessionValueValidator;

/**
 * Lossless encoding of scalar and array attributes with PHP's serializer. Objects are refused when writing,
 * and reading never instantiates classes (`allowed_classes => false`) and re-validates every attribute.
 * This codec does not authenticate the payload: anyone who can write the storage can change attributes.
 * Wrap it in EncryptedPayloadCodec when storage writers are not fully trusted.
 */
final class SerializedPayloadCodec implements SessionPayloadCodecInterface
{
    private const PREFIX = 'gts1:';
    private const MAX_DEPTH = 64;

    public function encode(array $attributes, SessionPayloadContext $context): string
    {
        foreach ($attributes as $key => $value) {
            if (!self::isValidKey($key) || !SessionValueValidator::isValid($value)) {
                throw new SessionCodecException('A session attribute cannot be stored by the payload codec.');
            }
        }

        return self::PREFIX . serialize($attributes);
    }

    public function decode(string $payload, SessionPayloadContext $context): array
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new SessionCodecException('The session payload format is not recognized.');
        }

        $serialized = substr($payload, strlen(self::PREFIX));
        $failed = false;
        set_error_handler(static function () use (&$failed): bool {
            $failed = true;

            return true;
        });
        try {
            $attributes = unserialize($serialized, ['allowed_classes' => false, 'max_depth' => self::MAX_DEPTH]);
        } finally {
            restore_error_handler();
        }

        if ($failed || !is_array($attributes)) {
            throw new SessionCodecException('The session payload is malformed.');
        }

        $decoded = [];
        foreach ($attributes as $key => $value) {
            if (!is_string($key) || !self::isValidKey($key) || !SessionValueValidator::isValid($value)) {
                throw new SessionCodecException('The session payload contains an unsupported attribute.');
            }
            $decoded[$key] = $value;
        }

        return $decoded;
    }

    /** Integer keys are refused: PHP turns numeric attribute names into integers. */
    private static function isValidKey(int|string $key): bool
    {
        return is_string($key) && preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]{0,127}\z/D', $key) === 1;
    }
}
