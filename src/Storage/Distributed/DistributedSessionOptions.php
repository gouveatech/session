<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

use GouveaTech\Session\Exception\SessionConfigurationException;

/** Lock and payload limits of the distributed session store. */
final class DistributedSessionOptions
{
    public const DEFAULT_LOCK_TTL_MILLISECONDS = 30_000;
    public const DEFAULT_LOCK_WAIT_MILLISECONDS = 10_000;
    public const DEFAULT_RETRY_INTERVAL_MILLISECONDS = 25;
    public const DEFAULT_MAX_PAYLOAD_BYTES = 262_144;
    public const DEFAULT_EXPIRY_MARGIN_SECONDS = 60;

    /**
     * @param int $lockTtlMilliseconds lease of a session lock; an expired lease may be taken over by another
     *        request, after which the previous owner can no longer write
     * @param int $lockWaitMilliseconds how long a request waits for a busy session before failing
     * @param int $retryIntervalMilliseconds pause between lock attempts while waiting
     * @param int $maxPayloadBytes largest encoded payload accepted when writing or reading
     * @param int $expiryMarginSeconds kept on top of the idle timeout before a record may be collected
     */
    public function __construct(
        public readonly int $lockTtlMilliseconds = self::DEFAULT_LOCK_TTL_MILLISECONDS,
        public readonly int $lockWaitMilliseconds = self::DEFAULT_LOCK_WAIT_MILLISECONDS,
        public readonly int $retryIntervalMilliseconds = self::DEFAULT_RETRY_INTERVAL_MILLISECONDS,
        public readonly int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
        public readonly int $expiryMarginSeconds = self::DEFAULT_EXPIRY_MARGIN_SECONDS,
    ) {
        if ($lockTtlMilliseconds < 100 || $lockTtlMilliseconds > 600_000) {
            throw new SessionConfigurationException('The session lock lease must be between 100 ms and 10 minutes.');
        }
        if ($lockWaitMilliseconds < 0 || $lockWaitMilliseconds > 120_000) {
            throw new SessionConfigurationException('The session lock wait must be between 0 and 120 seconds.');
        }
        if ($retryIntervalMilliseconds < 1 || $retryIntervalMilliseconds > 1_000) {
            throw new SessionConfigurationException('The session lock retry interval must be between 1 and 1000 ms.');
        }
        if ($maxPayloadBytes < 1_024 || $maxPayloadBytes > 16_777_216) {
            throw new SessionConfigurationException('The session payload limit must be between 1 KiB and 16 MiB.');
        }
        if ($expiryMarginSeconds < 0 || $expiryMarginSeconds > 86_400) {
            throw new SessionConfigurationException('The session expiry margin must be between 0 and 86400 seconds.');
        }
    }
}
