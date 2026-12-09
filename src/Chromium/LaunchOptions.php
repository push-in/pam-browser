<?php

declare(strict_types=1);

namespace Pam\Browser\Chromium;

use Pam\Browser\Exception\BrowserException;

final readonly class LaunchOptions
{
    /**
     * @param list<string> $arguments extra Chrome/Chromium switches; the CDP
     *        transport (`--remote-debugging-*`) is not one of them
     * @param bool $remoteDebuggingPort speak CDP over a debugging port on
     *        127.0.0.1 instead of the browser's pipe. Any local account, and
     *        any process that shares the host's loopback (a sidecar in the
     *        same pod), can then drive the browser and read what it can: keep
     *        it for tools that must attach from outside, on a host of one user.
     * @param int $maxMessageBytes largest CDP message the transport accepts
     *        (a screenshot or PDF of a tall page is one message); larger ones
     *        are dropped with MessageTooLarge, and memory_limit can lower it
     */
    public function __construct(
        public ?string $executable = null,
        public ?string $userDataDirectory = null,
        public bool $headless = true,
        public float $timeoutSeconds = 15.0,
        public array $arguments = [],
        public bool $remoteDebuggingPort = false,
        public int $maxMessageBytes = 16_777_216,
    ) {
        if ($timeoutSeconds <= 0.0 || $timeoutSeconds > 300.0) {
            throw new BrowserException('Chromium launch timeout must be between 0 and 300 seconds.');
        }
        if ($maxMessageBytes < 1) {
            throw new BrowserException('The CDP message limit must be at least one byte.');
        }
        foreach ($arguments as $argument) {
            if ($argument === '' || str_contains($argument, "\0")) {
                throw new BrowserException('Chromium arguments must be non-empty and contain no NUL bytes.');
            }
            // Chromium also reads switches written with one dash (and with / on Windows).
            if (str_starts_with(strtolower(ltrim($argument, '-/')), 'remote-debugging-')) {
                throw new BrowserException(sprintf(
                    'Chromium argument %s sets the CDP transport: PAM Browser chooses it (remoteDebuggingPort).',
                    $argument,
                ));
            }
        }
    }
}
