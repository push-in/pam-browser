<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\ByteStream;
use Pam\Browser\Transport\StreamConnector;
use Pam\Browser\Transport\WebSocketTransport;
use Pam\Browser\WebSocket\FrameCodec;
use PHPUnit\Framework\TestCase;

final class OversizedMessageTest extends TestCase
{
    private const int MIB = 1_048_576;

    public function testAnOversizedMessageIsDroppedAsItArrivesAndTheNextOneIsReceived(): void
    {
        $event = '{"method":"Runtime.consoleAPICalled","params":{"type":"log","args":[{"type":"string","value":"';
        $stream = new ScriptedByteStream((static function () use ($event): \Generator {
            yield ScriptedByteStream::header(0x1, true, 100 * self::MIB);
            yield $event;
            yield from ScriptedByteStream::filler(100 * self::MIB - strlen($event));
            yield ScriptedByteStream::frame(0x1, true, '{"id":7,"result":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, self::MIB);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $first = null;
        try {
            $transport->receive(5.0);
        } catch (ProtocolException $exception) {
            $first = $exception;
        }
        $peak = memory_get_peak_usage() - $before;

        self::assertSame('{"id":7,"result":{}}', $transport->receive(5.0), 'the connection keeps working after an oversized message');
        self::assertInstanceOf(MessageTooLarge::class, $first);
        self::assertSame(100 * self::MIB, $first->bytes);
        self::assertSame(self::MIB, $first->limit);
        self::assertSame(MessageTooLarge::PREFIX_BYTES, strlen($first->prefix));
        self::assertSame('Runtime.consoleAPICalled', $first->eventMethod());
        self::assertNull($first->commandId());
        self::assertLessThan(2 * self::MIB, $peak, 'the dropped payload is never buffered');
        self::assertFalse($stream->closed);
    }

    public function testAnOversizedFragmentedMessageIsDroppedUntilItsFinalFrame(): void
    {
        $head = '{"id":3,"result":{"data":"';
        $stream = new ScriptedByteStream((static function () use ($head): \Generator {
            yield ScriptedByteStream::frame(0x1, false, $head.str_repeat('a', 600 - strlen($head)));
            yield ScriptedByteStream::frame(0x9, true, 'still there?');
            yield ScriptedByteStream::frame(0x0, false, str_repeat('b', 600));
            yield ScriptedByteStream::frame(0x0, true, str_repeat('c', 600));
            yield ScriptedByteStream::frame(0x1, true, '{"id":4,"result":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, 1_024);

        $first = null;
        try {
            $transport->receive(5.0);
        } catch (ProtocolException $exception) {
            $first = $exception;
        }

        self::assertSame('{"id":4,"result":{}}', $transport->receive(5.0));
        self::assertInstanceOf(MessageTooLarge::class, $first);
        self::assertSame(1_800, $first->bytes);
        self::assertSame(3, $first->commandId());
        self::assertStringStartsWith($head.'aaa', $first->prefix);
        self::assertSame(1, substr_count($stream->written, "\x8A\x8C"), 'the ping between the fragments was answered');
    }

    public function testAMessageThatMemoryLimitCannotHoldIsDroppedInsteadOfAFatalError(): void
    {
        $stream = new ScriptedByteStream((static function (): \Generator {
            yield ScriptedByteStream::header(0x1, true, 16 * self::MIB).'{"id":9,"result":{"data":"';
            yield from ScriptedByteStream::filler(16 * self::MIB - 26);
            yield ScriptedByteStream::frame(0x1, true, '{"id":10,"result":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, 64 * self::MIB);

        $previous = (string) ini_get('memory_limit');
        // Decoding 16 MiB takes about 32 MiB: more than is left under this limit.
        ini_set('memory_limit', (string) (memory_get_usage() + 24 * self::MIB));
        try {
            $first = null;
            try {
                $transport->receive(5.0);
            } catch (ProtocolException $exception) {
                $first = $exception;
            }
            $next = $transport->receive(5.0);
        } finally {
            ini_set('memory_limit', $previous);
        }

        self::assertSame('{"id":10,"result":{}}', $next);
        self::assertInstanceOf(MessageTooLarge::class, $first);
        self::assertSame(9, $first->commandId());
        self::assertLessThan(16 * self::MIB, $first->limit, 'the limit follows memory_limit');
        self::assertGreaterThan(4 * self::MIB, $first->limit);
    }

    public function testDroppingResumesAcrossReceiveCallsThatTimeOut(): void
    {
        $stream = new ScriptedByteStream((static function (): \Generator {
            yield ScriptedByteStream::header(0x1, true, 10_240).'{"method":"Network.dataReceived","params":{"x":"';
            yield str_repeat('x', 2_000);
            yield ''; // nothing more arrives before this receive() times out
            yield from ScriptedByteStream::filler(10_240 - 2_000 - 48, 1_000);
            yield ScriptedByteStream::frame(0x1, true, '{"method":"Page.loadEventFired","params":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, 1_024);

        self::assertNull($transport->receive(0.01), 'half of the oversized message arrived: keep waiting');
        try {
            $transport->receive(5.0);
            self::fail('Expected the dropped message to be reported once it ended.');
        } catch (MessageTooLarge $exception) {
            self::assertSame(10_240, $exception->bytes);
            self::assertSame('Network.dataReceived', $exception->eventMethod());
        }
        self::assertSame('{"method":"Page.loadEventFired","params":{}}', $transport->receive(5.0));
    }

    public function testAFramingErrorClosesTheConnectionInsteadOfRepeating(): void
    {
        $stream = new ScriptedByteStream((static function (): \Generator {
            yield "\x81\x85\x01\x02\x03\x04igohn"; // a masked frame from the server
            yield ScriptedByteStream::frame(0x1, true, '{"id":1,"result":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, 1_024);

        try {
            $transport->receive(5.0);
            self::fail('Expected a protocol error.');
        } catch (ProtocolException $exception) {
            self::assertFalse($exception instanceof MessageTooLarge, $exception->getMessage());
            self::assertStringContainsString('must not be masked', $exception->getMessage());
        }
        self::assertTrue($stream->closed, 'the socket is released');

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('WebSocket transport is closed.');
        $transport->receive(5.0);
    }

    public function testInvalidUtf8SkipsOnlyThatMessage(): void
    {
        $stream = new ScriptedByteStream((static function (): \Generator {
            yield ScriptedByteStream::frame(0x1, true, "{\"value\":\"\xFF\xFE\"}");
            yield ScriptedByteStream::frame(0x1, true, '{"id":1,"result":{}}');
        })());
        $transport = ScriptedByteStream::connect($stream, 1_024);

        try {
            $transport->receive(5.0);
            self::fail('Expected invalid UTF-8 to be refused.');
        } catch (ProtocolException $exception) {
            self::assertFalse($exception instanceof MessageTooLarge, $exception->getMessage());
        }

        self::assertSame('{"id":1,"result":{}}', $transport->receive(5.0));
        self::assertFalse($stream->closed);
    }

    public function testTheCodecStillRefusesAnOversizedFrameButCanReadItsHeader(): void
    {
        $codec = new FrameCodec(maxPayloadBytes: 16);
        $buffer = ScriptedByteStream::header(0x1, true, 60_000).'{"id":';

        $header = $codec->decodeHeader($buffer);
        self::assertNotNull($header);
        self::assertSame(60_000, $header->payloadBytes);
        self::assertSame(4, $header->headerBytes);
        self::assertTrue($header->final);

        $this->expectException(ProtocolException::class);
        $codec->decodeServer($buffer);
    }
}

/**
 * A WebSocket server scripted by a generator of byte chunks: it answers the
 * handshake, then each read() returns the next chunk ('' = nothing arrived
 * before the timeout). Large payloads are generated lazily.
 */
final class ScriptedByteStream implements ByteStream
{
    public bool $closed = false;
    public string $written = '';

    private string $handshake = '';
    private bool $connected = false;

    /** @param \Generator<int, string> $chunks */
    public function __construct(private readonly \Generator $chunks)
    {
    }

    public static function connect(self $stream, int $maxPayloadBytes): WebSocketTransport
    {
        return WebSocketTransport::connect(
            'ws://127.0.0.1:9222/devtools/browser/test',
            new class ($stream) implements StreamConnector {
                public function __construct(private readonly ByteStream $stream)
                {
                }

                public function connect(string $address, float $timeoutSeconds): ByteStream
                {
                    return $this->stream;
                }
            },
            maxPayloadBytes: $maxPayloadBytes,
        );
    }

    public static function header(int $opcode, bool $final, int $length): string
    {
        $first = chr(($final ? 0x80 : 0) | $opcode);
        if ($length <= 125) {
            return $first.chr($length);
        }
        if ($length <= 65_535) {
            return $first.chr(126).pack('n', $length);
        }

        return $first.chr(127).pack('N2', 0, $length);
    }

    public static function frame(int $opcode, bool $final, string $payload): string
    {
        return self::header($opcode, $final, strlen($payload)).$payload;
    }

    /** @return \Generator<int, string> */
    public static function filler(int $bytes, int $chunk = 65_536): \Generator
    {
        $block = str_repeat('x', $chunk);
        while ($bytes > 0) {
            $size = min($chunk, $bytes);
            yield $size === $chunk ? $block : substr($block, 0, $size);
            $bytes -= $size;
        }
    }

    public function read(int $length, float $timeoutSeconds): string
    {
        if (!$this->connected) {
            $this->connected = true;

            return $this->handshake;
        }
        if (!$this->chunks->valid()) {
            return '';
        }
        $chunk = $this->chunks->current();
        $this->chunks->next();

        return $chunk;
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        if ($this->handshake === '' && preg_match('/Sec-WebSocket-Key: ([^\r]+)/', $data, $matches) === 1) {
            $accept = base64_encode(sha1($matches[1].'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $this->handshake = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n";
        } else {
            $this->written .= $data;
        }

        return strlen($data);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
