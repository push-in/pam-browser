<?php

declare(strict_types=1);

namespace Pam\Browser\Transport;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\WebSocket\Frame;
use Pam\Browser\WebSocket\FrameCodec;
use Pam\Browser\WebSocket\FrameType;

final class WebSocketTransport implements Transport
{
    private const ACCEPT_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private string $buffer = '';
    private string $fragment = '';
    private bool $fragmenting = false;
    private bool $closed = false;

    /** A message over the byte limit is being dropped, frame by frame, until its final frame. */
    private bool $dropping = false;
    /** Payload bytes of the frame being dropped that have not arrived yet. */
    private int $dropLeft = 0;
    /** The frame being dropped ends its message. */
    private bool $dropFinal = false;
    private int $droppedBytes = 0;
    private string $droppedPrefix = '';
    /** The limit the message being dropped went over. */
    private int $dropLimit = 0;

    private function __construct(
        private readonly ByteStream $stream,
        private readonly FrameCodec $codec,
        private readonly float $writeTimeoutSeconds,
        private readonly int $maxPayloadBytes,
    ) {
    }

    public static function connect(
        string $url,
        ?StreamConnector $connector = null,
        float $timeoutSeconds = 10.0,
        int $maxPayloadBytes = 16_777_216,
    ): self {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'ws') {
            throw new ProtocolException('CDP requires a valid local ws:// WebSocket URL.');
        }

        $host = $parts['host'] ?? null;
        $port = $parts['port'] ?? 80;
        if (!is_string($host) || $host === '') {
            throw new ProtocolException('WebSocket URL must contain a host and valid port.');
        }

        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';
        if (isset($parts['query'])) {
            $path .= '?'.$parts['query'];
        }

        $connector ??= new PamStreamConnector();
        $addressHost = str_contains($host, ':') ? '['.$host.']' : $host;
        $stream = $connector->connect(sprintf('tcp://%s:%d', $addressHost, $port), $timeoutSeconds);
        $key = base64_encode(random_bytes(16));
        $request = implode("\r\n", [
            sprintf('GET %s HTTP/1.1', $path),
            sprintf('Host: %s:%d', $host, $port),
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: '.$key,
            'Sec-WebSocket-Version: 13',
            '',
            '',
        ]);

        try {
            $stream->write($request, $timeoutSeconds);
            [$response, $remaining] = self::readHandshake($stream, $timeoutSeconds);
            self::validateHandshake($response, $key);
        } catch (\Throwable $exception) {
            $stream->close();
            throw $exception;
        }

        $transport = new self(
            $stream,
            new FrameCodec($maxPayloadBytes),
            $timeoutSeconds,
            $maxPayloadBytes,
        );
        $transport->buffer = $remaining;

        return $transport;
    }

    /**
     * @throws ProtocolException when the transport is closed, for a payload
     *         over the byte limit (nothing is written then and the transport
     *         stays usable), or when the write fails or times out; the
     *         transport is then closed, because part of the frame may be on
     *         the socket already and the next one would be glued to it (the
     *         stream's error is the previous one)
     */
    public function send(string $payload): void
    {
        $this->assertOpen();
        $this->write($this->codec->encodeClient(FrameType::Text, $payload));
    }

    /**
     * Returns the next text message, or null on timeout or once the server
     * closed the connection.
     *
     * @throws MessageTooLarge once per message over the byte limit, after its
     *         last byte was read and discarded; the connection stays usable
     * @throws ProtocolException when the server breaks the WebSocket framing,
     *         or when reading, answering a Ping or echoing a Close fails (the
     *         connection is then closed, as after a failed send()), or for a
     *         text message that is not valid UTF-8 (that message is skipped)
     */
    public function receive(float $timeoutSeconds): ?string
    {
        $this->assertOpen();
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (true) {
            try {
                $frame = $this->nextFrame();
            } catch (MessageTooLarge $dropped) {
                throw $dropped;
            } catch (ProtocolException $exception) {
                // The framing is lost: fail the connection (RFC 6455, 7.1.7)
                // rather than throw the same error on every later receive().
                $this->fail();
                throw $exception;
            }

            if ($frame !== null) {
                if ($frame->type === FrameType::Ping) {
                    $this->write($this->codec->encodeClient(FrameType::Pong, $frame->payload));
                    continue;
                }
                if ($frame->type === FrameType::Pong) {
                    continue;
                }
                if ($frame->type === FrameType::Close) {
                    $this->write($this->codec->encodeClient(FrameType::Close, $frame->payload));
                    $this->fail();
                    return null;
                }

                $message = $this->consumeDataFrame($frame->type, $frame->payload, $frame->final);
                if ($message !== null) {
                    return $message;
                }
                continue;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }
            try {
                $chunk = $this->stream->read(65_536, $remaining);
            } catch (\Throwable $failure) {
                $this->fail();

                throw self::ioFailure('Reading from the CDP WebSocket failed', $failure);
            }
            if ($chunk === '') {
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

        try {
            $this->stream->write(
                $this->codec->encodeClient(FrameType::Close, pack('n', 1000)),
                $this->writeTimeoutSeconds,
            );
        } catch (\Throwable) {
            // The close frame is best effort: the peer may already be gone.
        } finally {
            $this->closed = true;
            $this->stream->close();
        }
    }

    /** @return array{string, string} */
    private static function readHandshake(ByteStream $stream, float $timeoutSeconds): array
    {
        $response = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (!str_contains($response, "\r\n\r\n")) {
            if (strlen($response) > 16_384) {
                throw new ProtocolException('WebSocket handshake headers exceed 16 KiB.');
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new ProtocolException('WebSocket handshake timed out.');
            }
            $chunk = $stream->read(4_096, $remaining);
            if ($chunk === '') {
                throw new ProtocolException('WebSocket server closed during handshake.');
            }
            $response .= $chunk;
        }

        [$headers, $remaining] = explode("\r\n\r\n", $response, 2);

        return [$headers."\r\n\r\n", $remaining];
    }

    private static function validateHandshake(string $response, string $key): void
    {
        [$headers] = explode("\r\n\r\n", $response, 2);
        $lines = explode("\r\n", $headers);
        $status = array_shift($lines);
        if (preg_match('/^HTTP\/1\.[01] 101(?: |$)/', $status) !== 1) {
            throw new ProtocolException('WebSocket server rejected the upgrade request.');
        }

        $values = [];
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $values[strtolower(trim($name))] = trim($value);
        }

        $expected = base64_encode(sha1($key.self::ACCEPT_GUID, true));
        if (!hash_equals($expected, $values['sec-websocket-accept'] ?? '')) {
            throw new ProtocolException('WebSocket server returned an invalid accept key.');
        }
        if (strtolower($values['upgrade'] ?? '') !== 'websocket') {
            throw new ProtocolException('WebSocket upgrade response is missing the Upgrade header.');
        }
        $connectionTokens = array_map('trim', explode(',', strtolower($values['connection'] ?? '')));
        if (!in_array('upgrade', $connectionTokens, true)) {
            throw new ProtocolException('WebSocket upgrade response is missing the Connection token.');
        }
    }

    /**
     * Returns the next whole frame in the buffer, or null until more bytes
     * arrive. A data message over the byte limit never reaches the buffer as
     * a whole: its payload is discarded as it arrives (keeping only its first
     * bytes for the exception), and MessageTooLarge is thrown after its final
     * frame, so the next call starts at the next frame.
     */
    private function nextFrame(): ?Frame
    {
        while (true) {
            if ($this->dropping) {
                if ($this->dropLeft > 0) {
                    if ($this->buffer === '') {
                        return null;
                    }
                    $take = min($this->dropLeft, strlen($this->buffer));
                    $keep = min($take, MessageTooLarge::PREFIX_BYTES - strlen($this->droppedPrefix));
                    if ($keep > 0) {
                        $this->droppedPrefix .= substr($this->buffer, 0, $keep);
                    }
                    $this->buffer = substr($this->buffer, $take);
                    $this->dropLeft -= $take;
                    if ($this->dropLeft > 0) {
                        return null;
                    }
                }
                if ($this->dropFinal) {
                    $dropped = new MessageTooLarge($this->droppedBytes, $this->dropLimit, $this->droppedPrefix);
                    $this->dropping = false;
                    $this->dropFinal = false;
                    $this->droppedBytes = 0;
                    $this->droppedPrefix = '';

                    throw $dropped;
                }
            }

            $header = $this->codec->decodeHeader($this->buffer);
            if ($header === null) {
                return null;
            }

            if (!$header->type->isControl()) {
                $continues = $this->fragmenting || $this->dropping;
                if ($header->type === FrameType::Text && $continues) {
                    throw new ProtocolException('Received a new WebSocket data frame during fragmentation.');
                }
                if ($header->type === FrameType::Continuation && !$continues) {
                    throw new ProtocolException('Received an unexpected WebSocket continuation frame.');
                }

                $messageBytes = ($this->dropping ? $this->droppedBytes : strlen($this->fragment)) + $header->payloadBytes;
                $limit = $this->dropping ? $this->dropLimit : MessageLimit::bytes($messageBytes, $this->maxPayloadBytes);
                if ($this->dropping || $messageBytes > $limit) {
                    if (!$this->dropping) {
                        $this->dropping = true;
                        $this->dropLimit = $limit;
                        $this->droppedPrefix = substr($this->fragment, 0, MessageTooLarge::PREFIX_BYTES);
                        $this->fragment = '';
                        $this->fragmenting = false;
                    }
                    $this->droppedBytes = $messageBytes;
                    $this->dropLeft = $header->payloadBytes;
                    $this->dropFinal = $header->final;
                    $this->buffer = substr($this->buffer, $header->headerBytes);
                    continue;
                }
            }

            $frameBytes = $header->headerBytes + $header->payloadBytes;
            if (strlen($this->buffer) < $frameBytes) {
                return null;
            }
            $payload = substr($this->buffer, $header->headerBytes, $header->payloadBytes);
            $this->buffer = substr($this->buffer, $frameBytes);

            return new Frame($header->type, $payload, $header->final);
        }
    }

    /** Assembles data frames, whose order and size nextFrame() already checked. */
    private function consumeDataFrame(FrameType $type, string $payload, bool $final): ?string
    {
        if ($type === FrameType::Text) {
            if ($final) {
                return $this->validateUtf8($payload);
            }
            $this->fragmenting = true;
            $this->fragment = $payload;
            return null;
        }

        $this->fragment .= $payload;
        if (!$final) {
            return null;
        }

        $message = $this->fragment;
        $this->fragment = '';
        $this->fragmenting = false;

        return $this->validateUtf8($message);
    }

    /**
     * Writes a whole frame, built by the caller before: a frame that cannot be
     * built leaves the connection as it was. A failed write closes the
     * transport, because part of the frame may be on the socket already.
     */
    private function write(string $frame): void
    {
        try {
            $this->stream->write($frame, $this->writeTimeoutSeconds);
        } catch (\Throwable $failure) {
            $this->fail();

            throw self::ioFailure('Writing to the CDP WebSocket failed', $failure);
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

    private function fail(): void
    {
        $this->closed = true;
        $this->buffer = $this->fragment = $this->droppedPrefix = '';
        try {
            $this->stream->close();
        } catch (\Throwable) {
            // The stream may already be broken; the transport is closed either way.
        }
    }

    private function validateUtf8(string $payload): string
    {
        if (preg_match('//u', $payload) !== 1) {
            throw new ProtocolException('Received invalid UTF-8 in a WebSocket text frame.');
        }

        return $payload;
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new ProtocolException('WebSocket transport is closed.');
        }
    }
}
