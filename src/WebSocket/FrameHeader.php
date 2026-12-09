<?php

declare(strict_types=1);

namespace Pam\Browser\WebSocket;

/** A server frame's header, decoded before its payload has arrived. */
final readonly class FrameHeader
{
    public function __construct(
        public FrameType $type,
        public bool $final,
        /** Bytes of the header itself; the payload starts right after them. */
        public int $headerBytes,
        public int $payloadBytes,
    ) {
    }
}
