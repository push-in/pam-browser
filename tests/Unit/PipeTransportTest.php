<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\PipeStream;
use Pam\Browser\Transport\PipeTransport;
use PHPUnit\Framework\TestCase;

final class PipeTransportTest extends TestCase
{
    private const int MIB = 1_048_576;

    public function testCommandsAreSentEndedByANulByte(): void
    {
        $stream = new ScriptedPipeStream([]);
        $transport = new PipeTransport($stream);

        $transport->send('{"id":1,"method":"Browser.getVersion"}');
        $transport->send('{"id":2,"method":"Target.getTargets"}');

        self::assertSame("{\"id\":1,\"method\":\"Browser.getVersion\"}\0{\"id\":2,\"method\":\"Target.getTargets\"}\0", $stream->written);
    }

    public function testAPayloadWithANulByteIsRefusedBeforeAnythingIsWritten(): void
    {
        $stream = new ScriptedPipeStream([]);
        $transport = new PipeTransport($stream);

        $this->expectException(ProtocolException::class);
        try {
            $transport->send("{\"id\":1}\0{\"id\":2}");
        } finally {
            self::assertSame('', $stream->written);
        }
    }

    public function testAWriteThatFailsHalfwayClosesTheTransportSoNoMessageIsGluedToTheRest(): void
    {
        $stream = new ScriptedPipeStream([]);
        $transport = new PipeTransport($stream);
        $stream->writeFailsAfterBytes = 5;

        try {
            $transport->send('{"id":1,"method":"Page.captureScreenshot"}');
            self::fail('the write failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Writing to the CDP pipe failed: write timed out', $failure->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious());
        }
        self::assertTrue($transport->isClosed());
        self::assertSame(1, $stream->closes);

        $stream->writeFailsAfterBytes = null;
        try {
            $transport->send('{"id":2,"method":"Browser.getVersion"}');
            self::fail('a closed transport refuses to send');
        } catch (ProtocolException) {
        }
        self::assertSame('{"id"', $stream->written, 'nothing was glued to the half-written message');
    }

    public function testAReadThatFailsClosesTheTransportWithAProtocolException(): void
    {
        $stream = new ScriptedPipeStream(["{\"id\":1,\"result\":{}}\0"]);
        $transport = new PipeTransport($stream);

        self::assertSame('{"id":1,"result":{}}', $transport->receive(1.0));
        $stream->readFailure = new \RuntimeException('Unable to read from stream.');
        try {
            $transport->receive(1.0);
            self::fail('the read failure reaches the caller');
        } catch (ProtocolException $failure) {
            self::assertSame('Reading from the CDP pipe failed: Unable to read from stream.', $failure->getMessage());
        }
        self::assertTrue($transport->isClosed());
        self::assertSame(1, $stream->closes);
    }

    public function testMessagesAreSplitAtNulBytesWhateverTheChunksAre(): void
    {
        $transport = new PipeTransport(new ScriptedPipeStream([
            "{\"id\":1,\"result\":{}}\0{\"method\":\"Page.load",
            "EventFired\",\"params\":{}}\0{\"id\"",
            ":2,\"result\":{\"product\":\"Chrome\"}}\0",
        ]));

        self::assertSame('{"id":1,"result":{}}', $transport->receive(1.0));
        self::assertSame('{"method":"Page.loadEventFired","params":{}}', $transport->receive(1.0));
        self::assertSame('{"id":2,"result":{"product":"Chrome"}}', $transport->receive(1.0));
        self::assertNull($transport->receive(0.01), 'nothing more before the timeout');
        self::assertFalse($transport->isClosed());
    }

    public function testAnOversizedMessageIsDroppedAsItArrivesAndTheNextOneIsReceived(): void
    {
        $event = '{"method":"Runtime.consoleAPICalled","params":{"type":"log","args":[{"type":"string","value":"';
        $stream = new ScriptedPipeStream((static function () use ($event): \Generator {
            yield $event;
            for ($sent = strlen($event); $sent < 100 * self::MIB; $sent += 65_536) {
                yield str_repeat('x', min(65_536, 100 * self::MIB - $sent));
            }
            yield "\0{\"id\":7,\"result\":{}}\0";
        })());
        $transport = new PipeTransport($stream, maxPayloadBytes: self::MIB);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $first = null;
        try {
            $transport->receive(5.0);
        } catch (MessageTooLarge $exception) {
            $first = $exception;
        }
        $peak = memory_get_peak_usage() - $before;

        self::assertSame('{"id":7,"result":{}}', $transport->receive(5.0), 'the transport keeps working after an oversized message');
        self::assertInstanceOf(MessageTooLarge::class, $first);
        self::assertSame(100 * self::MIB, $first->bytes);
        self::assertSame(self::MIB, $first->limit);
        self::assertSame(MessageTooLarge::PREFIX_BYTES, strlen($first->prefix));
        self::assertSame('Runtime.consoleAPICalled', $first->eventMethod());
        self::assertLessThan(3 * self::MIB, $peak, 'the dropped message is never buffered');
        self::assertFalse($stream->closed);
    }

    public function testAnOversizedMessageThatArrivedWholeIsDroppedToo(): void
    {
        $oversized = '{"id":3,"result":{"data":"'.str_repeat('a', 2_000).'"}}';
        $transport = new PipeTransport(new ScriptedPipeStream([
            $oversized."\0{\"id\":4,\"result\":{}}\0",
        ]), maxPayloadBytes: 1_024);

        $first = null;
        try {
            $transport->receive(1.0);
        } catch (MessageTooLarge $exception) {
            $first = $exception;
        }

        self::assertInstanceOf(MessageTooLarge::class, $first);
        self::assertSame(3, $first->commandId());
        self::assertSame(strlen($oversized), $first->bytes);
        self::assertSame(1_024, $first->limit);
        self::assertSame('{"id":4,"result":{}}', $transport->receive(1.0));
    }

    public function testInvalidUtf8SkipsThatMessageOnly(): void
    {
        $transport = new PipeTransport(new ScriptedPipeStream(["{\"method\":\"\xC3\x28\"}\0{\"id\":5,\"result\":{}}\0"]));

        try {
            $transport->receive(1.0);
            self::fail('invalid UTF-8 was accepted');
        } catch (ProtocolException $exception) {
            self::assertNotInstanceOf(MessageTooLarge::class, $exception);
        }
        self::assertSame('{"id":5,"result":{}}', $transport->receive(1.0));
    }

    public function testTheEndOfThePipeClosesTheTransport(): void
    {
        $stream = new ScriptedPipeStream(["{\"id\":1,\"result\":{}}\0{\"id\":2,\"res"], endsAfterScript: true);
        $transport = new PipeTransport($stream);

        self::assertSame('{"id":1,"result":{}}', $transport->receive(1.0));
        self::assertNull($transport->receive(1.0), 'the message the browser never ended is lost');
        self::assertTrue($transport->isClosed());
        self::assertTrue($stream->closed);

        $this->expectException(ProtocolException::class);
        $transport->receive(1.0);
    }

    public function testCloseClosesBothEndsOnceAndSendingAfterwardsFails(): void
    {
        $stream = new ScriptedPipeStream([]);
        $transport = new PipeTransport($stream);

        $transport->close();
        $transport->close();

        self::assertTrue($stream->closed);
        self::assertSame(1, $stream->closes);
        $this->expectException(ProtocolException::class);
        $transport->send('{"id":1,"method":"Browser.close"}');
    }

    public function testAMessageSplitIntoManySmallChunksIsScannedOnce(): void
    {
        $chunk = str_repeat('b', 64);
        $chunks = (static function () use ($chunk): \Generator {
            yield '{"id":9,"result":{"data":"';
            for ($i = 0; $i < 131_072; ++$i) {
                yield $chunk;
            }
            yield "\"}}\0";
        })();
        $transport = new PipeTransport(new ScriptedPipeStream($chunks));

        $started = hrtime(true);
        $message = $transport->receive(30.0);
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        self::assertIsString($message);
        self::assertSame(8 * self::MIB + 29, strlen($message));
        // Searching the whole buffer again for every chunk reads ~512 GiB here
        // (over 10 s); one pass takes milliseconds.
        self::assertLessThan(2_000, $elapsedMs);
    }
}

final class ScriptedPipeStream implements PipeStream
{
    public string $written = '';
    public bool $closed = false;
    public int $closes = 0;
    /** The next write puts this many bytes on the pipe, then times out. */
    public ?int $writeFailsAfterBytes = null;
    /** The next read throws this. */
    public ?\Throwable $readFailure = null;
    private bool $ended = false;

    /** @param iterable<string> $chunks */
    public function __construct(private iterable $chunks, private readonly bool $endsAfterScript = false)
    {
        if (is_array($this->chunks)) {
            $this->chunks = new \ArrayIterator($this->chunks);
        }
    }

    public function read(int $length, float $timeoutSeconds): string
    {
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
        \assert($this->chunks instanceof \Iterator);
        if (!$this->chunks->valid()) {
            $this->ended = $this->endsAfterScript;

            return '';
        }
        $chunk = $this->chunks->current();
        $this->chunks->next();

        return $chunk;
    }

    public function write(string $data, float $timeoutSeconds): int
    {
        if ($this->writeFailsAfterBytes !== null) {
            $this->written .= substr($data, 0, $this->writeFailsAfterBytes);

            throw new \RuntimeException('write timed out');
        }
        $this->written .= $data;

        return strlen($data);
    }

    public function ended(): bool
    {
        return $this->ended;
    }

    public function close(): void
    {
        $this->closed = true;
        ++$this->closes;
    }
}
