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
     * Every escape sequence, left to right, so an escaped backslash ("\\")
     * never starts a match. A high surrogate followed by a low one is a pair
     * and stays; any other surrogate escape is captured as unpaired.
     */
    private const string ESCAPE = '/\\\\(?:u(?:[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|([dD][89a-fA-F][0-9a-fA-F]{2}))|u[0-9a-fA-F]{4}|.)/s';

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
        $replaced = preg_replace_callback(
            self::ESCAPE,
            static fn (array $match): string => ($match[1] ?? '') !== '' ? '\\ufffd' : $match[0],
            $json,
        );

        return $replaced ?? $json;
    }
}
