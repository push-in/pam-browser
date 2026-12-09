<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;

/**
 * CDP over the pipe of a browser launched with --remote-debugging-pipe: it
 * reads commands from its fd 3 and writes responses and events to its fd 4,
 * each message a JSON text ended by a NUL byte. Only the process that
 * launched the browser holds the other ends; a debugging port, by contrast,
 * is open to every local account and every process that shares the host's
 * loopback.
 */
final class PipeTransport implements Transport
{
    private const int READ_BYTES = 65_536;

    private string $buffer = '';
    /** The buffer holds no NUL before this offset. */
    private int $scanned = 0;
    private bool $closed = false;

    /** A message over the byte limit is being dropped, chunk by chunk, until its NUL. */
    private bool $dropping = false;
    private int $droppedBytes = 0;
    private string $droppedPrefix = '';
    /** The limit the message being dropped went over. */
    private int $dropLimit = 0;

    public function __construct(
        private readonly PipeStream $stream,
        private readonly float $writeTimeoutSeconds = 10.0,
        private readonly int $maxPayloadBytes = 16_777_216,
    ) {
        if ($writeTimeoutSeconds <= 0.0 || $maxPayloadBytes < 1) {
            throw new ProtocolException('A CDP pipe needs a positive write timeout and message limit.');
        }
    }

    /**
     * @throws ProtocolException when the transport is closed, for a payload
     *         with a NUL byte (nothing is written then),
     *         or when the write fails or times out; the transport is then
     *         closed, because part of the message may be on the pipe already
     *         and the next one would be glued to it (the stream's error is
     *         the previous exception)
     */
    public function send(string $payload): void
    {
        $this->assertOpen();
        if (str_contains($payload, "\0")) {
            throw new ProtocolException('A CDP message cannot contain a NUL byte: it ends messages on the pipe.');
        }
        try {
            $this->stream->write($payload."\0", $this->writeTimeoutSeconds);
        } catch (\Throwable $failure) {
            $this->shut();

            throw self::ioFailure('Writing to the CDP pipe failed', $failure);
        }
    }

    /**
     * Returns the next message, or null on timeout or once the browser closed
     * its end of the pipe (later calls then throw).
     *
     * @throws MessageTooLarge once per message over the byte limit, after its
     *         last byte was read and discarded; the transport stays usable
     * @throws ProtocolException for a message that is not valid UTF-8 (that
     *         message is skipped), or when reading fails (the transport is
     *         then closed)
     */
    public function receive(float $timeoutSeconds): ?string
    {
        $this->assertOpen();
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (true) {
            $message = $this->nextMessage();
            if ($message !== null) {
                return $this->validateUtf8($message);
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }
            try {
                $chunk = $this->stream->read(self::READ_BYTES, $remaining);
            } catch (\Throwable $failure) {
                $this->shut();

                throw self::ioFailure('Reading from the CDP pipe failed', $failure);
            }
            if ($chunk === '') {
                if ($this->stream->ended()) {
                    // What is left is a message the browser never ended.
                    $this->shut();
                }

                return null;
            }
            $this->buffer .= $chunk;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->shut();
    }

    /** Closed by close(), or once the browser closed its end. */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Takes the next whole message out of the buffer, or returns null until
     * more bytes arrive. A message over the limit never stays in the buffer
     * as a whole: its bytes are discarded as they arrive (keeping only the
     * first ones for the exception), and MessageTooLarge is thrown at its
     * NUL, so the next call starts at the next message.
     */
    private function nextMessage(): ?string
    {
        if ($this->dropping) {
            $end = strpos($this->buffer, "\0");
            if ($end === false) {
                $this->discard(strlen($this->buffer));

                return null;
            }
            $this->discard($end);
            $this->buffer = substr($this->buffer, 1);
            $dropped = new MessageTooLarge($this->droppedBytes, $this->dropLimit, $this->droppedPrefix);
            $this->dropping = false;
            $this->droppedBytes = 0;
            $this->droppedPrefix = '';

            throw $dropped;
        }

        $end = strpos($this->buffer, "\0", $this->scanned);
        $bytes = $end === false ? strlen($this->buffer) : $end;
        $limit = MessageLimit::bytes($bytes, $this->maxPayloadBytes);
        if ($bytes > $limit) {
            $this->dropping = true;
            $this->dropLimit = $limit;
            $this->scanned = 0;

            return $this->nextMessage();
        }
        if ($end === false) {
            $this->scanned = strlen($this->buffer);

            return null;
        }

        $message = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 1);
        $this->scanned = 0;

        return $message;
    }

    private function discard(int $bytes): void
    {
        $keep = min($bytes, MessageTooLarge::PREFIX_BYTES - strlen($this->droppedPrefix));
        if ($keep > 0) {
            $this->droppedPrefix .= substr($this->buffer, 0, $keep);
        }
        $this->droppedBytes += $bytes;
        $this->buffer = substr($this->buffer, $bytes);
    }

    private function shut(): void
    {
        $this->closed = true;
        $this->buffer = $this->droppedPrefix = '';
        $this->scanned = 0;
        try {
            $this->stream->close();
        } catch (\Throwable) {
            // The browser may already have closed its end; the transport is closed either way.
        }
    }

    /**
     * A stream error as a ProtocolException, which clients already treat as a
     * lost connection; it stays a RuntimeException for older catch blocks.
     */
    private static function ioFailure(string $what, \Throwable $failure): \Throwable
    {
        if ($failure instanceof ProtocolException || !$failure instanceof \RuntimeException) {
            return $failure;
        }

        return new ProtocolException($what.': '.$failure->getMessage(), 0, $failure);
    }

    private function validateUtf8(string $payload): string
    {
        if (preg_match('//u', $payload) !== 1) {
            throw new ProtocolException('Received invalid UTF-8 in a CDP message.');
        }

        return $payload;
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new ProtocolException('CDP pipe transport is closed.');
        }
    }
}
