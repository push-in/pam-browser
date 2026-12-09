<?php

declare(strict_types=1);

namespace Pam\Browser\Exception;

/**
 * A WebSocket message over the transport's byte limit was dropped as it
 * arrived. The connection stays usable: the next receive() returns the next
 * message.
 */
final class MessageTooLarge extends ProtocolException
{
    /** How many leading bytes of a dropped message are kept in $prefix. */
    public const int PREFIX_BYTES = 256;

    public function __construct(
        /** Size of the dropped message, in bytes. */
        public readonly int $bytes,
        public readonly int $limit,
        /** The message's first bytes (at most PREFIX_BYTES), enough to tell a CDP response from an event. */
        public readonly string $prefix,
    ) {
        parent::__construct(sprintf(
            'Dropped a WebSocket message of %d bytes: the limit is %d bytes.',
            $bytes,
            $limit,
        ));
    }

    /** The CDP command id when the dropped message was a response (`{"id":N,...`), null otherwise. */
    public function commandId(): ?int
    {
        return preg_match('/^\{\s*"id"\s*:\s*(\d{1,18})\s*[,}]/', $this->prefix, $match) === 1 ? (int) $match[1] : null;
    }

    /** The CDP event method when the dropped message was an event (`{"method":"...",...`), null otherwise. */
    public function eventMethod(): ?string
    {
        return preg_match('/^\{\s*"method"\s*:\s*"([A-Za-z0-9_.]{1,128})"/', $this->prefix, $match) === 1 ? $match[1] : null;
    }
}
