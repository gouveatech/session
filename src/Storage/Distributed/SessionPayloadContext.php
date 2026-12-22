<?php

declare(strict_types=1);

namespace GouveaTech\Session\Storage\Distributed;

/** What a payload belongs to: codecs may bind encrypted payloads to it so they cannot be moved. */
final class SessionPayloadContext
{
    public function __construct(
        public readonly SessionNamespace $namespace,
        public readonly string $storageKey,
    ) {
    }
}
