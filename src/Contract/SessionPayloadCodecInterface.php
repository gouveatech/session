<?php

declare(strict_types=1);

namespace GouveaTech\Session\Contract;

use GouveaTech\Session\Exception\SessionCodecException;
use GouveaTech\Session\Storage\Distributed\SessionPayloadContext;

/** Turns session attributes into the stored payload and back. */
interface SessionPayloadCodecInterface
{
    /**
     * @param array<string, mixed> $attributes
     *
     * @throws SessionCodecException when an attribute cannot be stored safely
     */
    public function encode(array $attributes, SessionPayloadContext $context): string;

    /**
     * @return array<string, mixed>
     *
     * @throws SessionCodecException when the payload is malformed, tampered with or bound to another context
     */
    public function decode(string $payload, SessionPayloadContext $context): array;
}
