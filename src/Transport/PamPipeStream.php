<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

use Pam\Stream\Readable;
use Pam\Stream\Streams;
use Pam\Stream\Writable;

/** The browser's DevTools pipe as non-blocking PAM streams. */
final readonly class PamPipeStream implements PipeStream
{
    private Writable $toBrowser;
    private Readable $fromBrowser;

    /**
     * @param resource $toBrowser our end of the pipe the browser reads (its fd 3)
     * @param resource $fromBrowser our end of the pipe the browser writes (its fd 4)
     */
    public function __construct($toBrowser, $fromBrowser, int $highWaterMark = 65_536)
    {
        $this->toBrowser = Streams::writable($toBrowser, $highWaterMark);
        $this->fromBrowser = Streams::readable($fromBrowser, $highWaterMark);
    }

    public function read(int $length, float $timeoutSeconds): string
    {
        try {
            return $this->fromBrowser->read($length, $timeoutSeconds);
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() === 'Stream operation timed out.') {
                return '';
            }
            throw $exception;
        }
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        return $this->toBrowser->write($data, $timeoutSeconds);
    }

    public function ended(): bool
    {
        return $this->fromBrowser->eof();
    }

    public function close(): void
    {
        $this->toBrowser->close();
        $this->fromBrowser->close();
    }
}
