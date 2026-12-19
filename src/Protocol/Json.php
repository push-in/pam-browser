<?php

declare(strict_types=1);

namespace Pam\Browser\Protocol;

use JsonException;

/**
 * Decodes JSON that Chrome or page JavaScript produced.
 *
 * JavaScript strings are UTF-16 and may hold an unpaired surrogate
 * ('\uD800'). V8's JSON.stringify and the CDP serializer keep it as the
 * escape "\ud800", which is valid JSON, but PHP refuses the document with
 * JSON_ERROR_UTF16. Only on that error each unpaired surrogate escape becomes
 * U+FFFD and the payload is decoded again, so the common path costs nothing.
 *
 * @internal
 */
final class Json
{
    /**
     * An unpaired surrogate escape. Every other escape is matched first, left
     * to right, and skipped: an escaped backslash ("\\") so it never starts
     * a match, a high surrogate followed by a low one (a pair, which stays),
     * and any other escape. preg_replace() with no callback keeps the cost of
     * a hostile 16 MiB message near the cost of decoding it (one PHP call per
     * escape would cost about thirty times as much).
     */
    private const string UNPAIRED = '/\\\\(?:u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u(?![dD][89a-fA-F])[0-9a-fA-F]{4}|[^u])(*SKIP)(*FAIL)|\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}/';

    private function __construct()
    {
    }

    /** @throws JsonException */
    public static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() !== JSON_ERROR_UTF16) {
                throw $exception;
            }
        }

        return json_decode(self::replaceUnpairedSurrogates($json), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function replaceUnpairedSurrogates(string $json): string
    {
        return preg_replace(self::UNPAIRED, '\\\\ufffd', $json) ?? $json;
    }
}
