<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

/**
 * The largest CDP message a transport accepts now: its byte limit, lowered
 * when PHP's memory_limit leaves no room to decode a message of that size. A
 * process that runs out of memory dies with a fatal error, and the browser it
 * started keeps running.
 *
 * @internal
 */
final class MessageLimit
{
    /**
     * Memory a received message needs per byte of it while it is decoded:
     * about two (the message plus its decoded copy), plus room for whoever
     * reads the result.
     */
    private const int MEMORY_PER_MESSAGE_BYTE = 3;

    /** Messages up to this size skip the memory_limit check. */
    private const int MEMORY_CHECK_FROM_BYTES = 1_048_576;

    public static function bytes(int $messageBytes, int $maxPayloadBytes): int
    {
        if ($messageBytes <= self::MEMORY_CHECK_FROM_BYTES || $messageBytes > $maxPayloadBytes) {
            return $maxPayloadBytes;
        }
        $setting = (string) ini_get('memory_limit');
        $memoryLimit = $setting === '' ? -1 : ini_parse_quantity($setting);
        if ($memoryLimit <= 0) {
            return $maxPayloadBytes;
        }

        return min($maxPayloadBytes, intdiv(max(0, $memoryLimit - memory_get_usage()), self::MEMORY_PER_MESSAGE_BYTE));
    }
}
