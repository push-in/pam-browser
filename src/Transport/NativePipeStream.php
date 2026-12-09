<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

use Pam\Browser\Exception\ProtocolException;

/**
 * The browser's DevTools pipe on stock PHP streams, with stream_select()
 * timeouts: BrowserProcess uses it outside the PAM runtime, where Pam\Stream
 * does not exist (tools that run on plain PHP, such as pam-crawl-browser's
 * test suite).
 */
final class NativePipeStream implements PipeStream
{
    /** @var resource|null */
    private $toBrowser;
    /** @var resource|null */
    private $fromBrowser;
    private bool $ended = false;

    /**
     * @param resource $toBrowser our end of the pipe the browser reads (its fd 3)
     * @param resource $fromBrowser our end of the pipe the browser writes (its fd 4)
     */
    public function __construct($toBrowser, $fromBrowser)
    {
        if (!stream_set_blocking($toBrowser, false) || !stream_set_blocking($fromBrowser, false)) {
            throw new ProtocolException('Unable to make the CDP pipe non-blocking.');
        }
        $this->toBrowser = $toBrowser;
        $this->fromBrowser = $fromBrowser;
    }

    public function read(int $length, float $timeoutSeconds): string
    {
        $stream = $this->open($this->fromBrowser);
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (!$this->ended) {
            $data = fread($stream, max(1, $length));
            if ($data === false) {
                throw new ProtocolException('Reading from the CDP pipe failed.');
            }
            if ($data !== '') {
                return $data;
            }
            if (feof($stream)) {
                $this->ended = true;

                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                break;
            }
            $read = [$stream];
            $write = $except = null;
            $seconds = (int) $remaining;
            if (@stream_select($read, $write, $except, $seconds, (int) (($remaining - $seconds) * 1_000_000)) === false) {
                throw new ProtocolException('Waiting on the CDP pipe failed.');
            }
        }

        return '';
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        $stream = $this->open($this->toBrowser);
        $total = strlen($data);
        $written = 0;
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while ($written < $total) {
            $bytes = @fwrite($stream, $written === 0 ? $data : substr($data, $written));
            if ($bytes === false) {
                throw new ProtocolException('Writing to the CDP pipe failed: the browser closed it.');
            }
            $written += $bytes;
            if ($written === $total) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw new ProtocolException('Timed out writing to the CDP pipe.');
            }
            $read = $except = null;
            $write = [$stream];
            $seconds = (int) $remaining;
            if (@stream_select($read, $write, $except, $seconds, (int) (($remaining - $seconds) * 1_000_000)) === false) {
                throw new ProtocolException('Waiting on the CDP pipe failed.');
            }
        }

        return $written;
    }

    public function ended(): bool
    {
        return $this->ended;
    }

    public function close(): void
    {
        foreach ([$this->toBrowser, $this->fromBrowser] as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        $this->toBrowser = $this->fromBrowser = null;
    }

    /**
     * @param resource|null $stream
     * @return resource
     */
    private function open($stream)
    {
        if (!is_resource($stream)) {
            throw new ProtocolException('The CDP pipe is closed.');
        }

        return $stream;
    }
}
