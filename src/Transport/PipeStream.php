<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

/**
 * The two ends of the pipe a browser launched with --remote-debugging-pipe
 * talks CDP over: what it reads (its fd 3) and what it writes (its fd 4).
 */
interface PipeStream
{
    /** Up to $length bytes from the browser; '' on timeout or once ended(). */
    public function read(int $length, float $timeoutSeconds): string;

    public function write(string $data, float $timeoutSeconds): int;

    /** The browser closed its end: it exited, or is exiting. */
    public function ended(): bool;

    public function close(): void;
}
