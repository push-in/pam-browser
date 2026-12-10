<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\ByteStream;
use Pam\Browser\Transport\StreamConnector;
use Pam\Browser\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;

final class WebSocketTransportTest extends TestCase
{
    public function testCloseSurvivesABrokenPipeAndStillClosesTheStream(): void
    {
        $stream = new BrokenPipeByteStream();
        $transport = WebSocketTransport::connect('ws://127.0.0.1:9222/devtools/browser/test', new class ($stream) implements StreamConnector {
            public function __construct(private readonly ByteStream $stream)
            {
            }

            public function connect(string $address, float $timeoutSeconds): ByteStream
            {
                return $this->stream;
            }
        });
        $stream->broken = true;

        $transport->close();

        self::assertTrue($stream->closed);
    }

    public function testAFailedSendClosesTheTransportSoNoFrameIsGluedToAHalfWrittenOne(): void
    {
        $stream = new BrokenPipeByteStream();
        $transport = WebSocketTransport::connect('ws://127.0.0.1:9222/devtools/browser/test', new class ($stream) implements StreamConnector {
            public function __construct(private readonly ByteStream $stream)
            {
            }

            public function connect(string $address, float $timeoutSeconds): ByteStream
            {
                return $this->stream;
            }
        });
        $stream->broken = true;

        try {
            $transport->send('{"id":1,"method":"Page.captureScreenshot"}');
            self::fail('the write failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Writing to the CDP WebSocket failed: Unable to write to stream.', $failure->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious());
        }
        self::assertTrue($stream->closed);

        $stream->broken = false;
        $this->expectException(ProtocolException::class);
        $transport->send('{"id":2,"method":"Browser.getVersion"}');
    }

    /**
     * A Pong half written (the peer stopped reading and the write timed out)
     * must close the transport like a failed send(): the next frame would be
     * glued to the half frame (push-in/pam-team#421).
     */
    public function testAFailedPongClosesTheTransportLikeAFailedSend(): void
    {
        $stream = new ScriptedWebSocketStream();
        $transport = self::connect($stream);
        $stream->reads[] = self::serverFrame(0x9, 'ping');
        $stream->failWrites = 'timed out after writing 3 of 10 bytes';

        try {
            $transport->receive(1.0);
            self::fail('the Pong write failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Writing to the CDP WebSocket failed: timed out after writing 3 of 10 bytes', $failure->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious());
        }
        self::assertTrue($stream->closed);

        $stream->failWrites = null;
        $writes = count($stream->written);
        try {
            $transport->send('{"id":2,"method":"Browser.getVersion"}');
            self::fail('a closed transport refuses to send');
        } catch (ProtocolException $closed) {
            self::assertSame('WebSocket transport is closed.', $closed->getMessage());
        }
        self::assertCount($writes, $stream->written, 'nothing is glued to the half-written Pong');
    }

    public function testAFailedCloseEchoClosesTheTransport(): void
    {
        $stream = new ScriptedWebSocketStream();
        $transport = self::connect($stream);
        $stream->reads[] = self::serverFrame(0x8, pack('n', 1000));
        $stream->failWrites = 'Broken pipe';

        try {
            $transport->receive(1.0);
            self::fail('the Close echo failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Writing to the CDP WebSocket failed: Broken pipe', $failure->getMessage());
        }
        self::assertTrue($stream->closed);
        $this->expectExceptionMessage('WebSocket transport is closed.');
        $transport->receive(0.0);
    }

    public function testAnEchoedCloseEndsTheConnection(): void
    {
        $stream = new ScriptedWebSocketStream();
        $transport = self::connect($stream);
        $stream->reads[] = self::serverFrame(0x8, pack('n', 1000));

        self::assertNull($transport->receive(1.0));
        $echo = end($stream->written);
        self::assertIsString($echo);
        self::assertSame(0x88, ord($echo[0]), 'the Close is echoed');
        self::assertTrue($stream->closed);
    }

    public function testAFailedReadIsAProtocolExceptionAndClosesTheTransport(): void
    {
        $stream = new ScriptedWebSocketStream();
        $transport = self::connect($stream);
        $reset = new \RuntimeException('Connection reset by peer');
        $stream->reads[] = $reset;

        try {
            $transport->receive(1.0);
            self::fail('the read failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Reading from the CDP WebSocket failed: Connection reset by peer', $failure->getMessage());
            self::assertSame($reset, $failure->getPrevious());
        }
        self::assertTrue($stream->closed);
        $this->expectExceptionMessage('WebSocket transport is closed.');
        $transport->receive(0.0);
    }

    public function testAPayloadOverTheLimitWritesNothingAndKeepsTheConnection(): void
    {
        $stream = new ScriptedWebSocketStream();
        $transport = self::connect($stream, maxPayloadBytes: 128);
        $writes = count($stream->written);

        try {
            $transport->send(str_repeat('x', 129));
            self::fail('an oversized payload is refused');
        } catch (ProtocolException $refused) {
            self::assertSame('WebSocket payload exceeds the configured byte limit.', $refused->getMessage());
        }
        self::assertFalse($stream->closed);
        self::assertCount($writes, $stream->written);

        $transport->send('{"id":3,"method":"Runtime.evaluate","params":{"expression":"1+1"}}');
        $stream->reads[] = self::serverFrame(0x1, '{"id":3,"result":{"result":{"type":"number","value":2}}}');
        self::assertSame('{"id":3,"result":{"result":{"type":"number","value":2}}}', $transport->receive(1.0));
        self::assertCount($writes + 1, $stream->written);
    }

    private static function connect(ScriptedWebSocketStream $stream, int $maxPayloadBytes = 16_777_216): WebSocketTransport
    {
        return WebSocketTransport::connect('ws://127.0.0.1:9222/devtools/browser/test', new class ($stream) implements StreamConnector {
            public function __construct(private readonly ByteStream $stream)
            {
            }

            public function connect(string $address, float $timeoutSeconds): ByteStream
            {
                return $this->stream;
            }
        }, maxPayloadBytes: $maxPayloadBytes);
    }

    /** An unmasked frame, as a server sends it (payload under 126 bytes). */
    private static function serverFrame(int $opcode, string $payload): string
    {
        return chr(0x80 | $opcode).chr(strlen($payload)).$payload;
    }
}

final class BrokenPipeByteStream implements ByteStream
{
    public bool $broken = false;
    public bool $closed = false;

    /** @var list<string> */
    private array $reads = [];

    public function read(int $length, float $timeoutSeconds): string
    {
        return array_shift($this->reads) ?? '';
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        if ($this->broken) {
            throw new \RuntimeException('Unable to write to stream.');
        }
        preg_match('/Sec-WebSocket-Key: ([^\r]+)/', $data, $matches);
        $accept = base64_encode(sha1(($matches[1] ?? '').'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $this->reads[] = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n";

        return strlen($data);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

/** Answers the handshake, then plays scripted reads (bytes or a failure) and records writes. */
final class ScriptedWebSocketStream implements ByteStream
{
    /** @var list<string|\Throwable> */
    public array $reads = [];
    /** @var list<string> */
    public array $written = [];
    /** A write fails with this message while set. */
    public ?string $failWrites = null;
    public bool $closed = false;

    public function read(int $length, float $timeoutSeconds): string
    {
        $next = array_shift($this->reads) ?? '';
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        if ($this->failWrites !== null) {
            throw new \RuntimeException($this->failWrites);
        }
        if (preg_match('/Sec-WebSocket-Key: ([^\r]+)/', $data, $matches) === 1) {
            $accept = base64_encode(sha1($matches[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $this->reads[] = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n";
        } else {
            $this->written[] = $data;
        }

        return strlen($data);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
