<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\NativePipeStream;
use Pam\Browser\Transport\PipeTransport;
use PHPUnit\Framework\TestCase;

/** Real pipes to a child process, as BrowserProcess gets them from proc_open(). */
final class NativePipeStreamTest extends TestCase
{
    /** @var resource|null */
    private $child = null;

    protected function tearDown(): void
    {
        if (is_resource($this->child)) {
            proc_terminate($this->child, 9);
            proc_close($this->child);
        }
        $this->child = null;
    }

    public function testCdpMessagesGoThroughTheChildAndBack(): void
    {
        $transport = new PipeTransport($this->pipeTo(['cat']), 2.0);

        $transport->send('{"id":1,"method":"Browser.getVersion"}');
        $transport->send(str_repeat('a', 60_000));

        self::assertSame('{"id":1,"method":"Browser.getVersion"}', $transport->receive(2.0));
        self::assertSame(str_repeat('a', 60_000), $transport->receive(2.0));
    }

    public function testAReadTimesOutWithNothingAndTheStreamStaysOpen(): void
    {
        $stream = $this->pipeTo(['cat']);

        $started = microtime(true);
        self::assertSame('', $stream->read(1024, 0.2));
        $elapsed = microtime(true) - $started;

        self::assertGreaterThanOrEqual(0.15, $elapsed);
        self::assertLessThan(1.5, $elapsed);
        self::assertFalse($stream->ended());
    }

    public function testTheChildClosingItsEndEndsTheStream(): void
    {
        $stream = $this->pipeTo([PHP_BINARY, '-r', 'fwrite(STDOUT, "last\0"); fclose(STDOUT); sleep(5);']);

        self::assertSame("last\0", $this->readUntil($stream, 5));
        self::assertSame('', $stream->read(1024, 2.0));
        self::assertTrue($stream->ended());
        self::assertSame('', $stream->read(1024, 2.0), 'reads after the end return at once');
    }

    public function testAWriteTheChildNeverReadsTimesOut(): void
    {
        $stream = $this->pipeTo([PHP_BINARY, '-r', 'sleep(5);']);

        $started = microtime(true);
        try {
            $stream->write(str_repeat('x', 4 * 1_048_576), 0.3);
            self::fail('a write nobody reads must time out');
        } catch (ProtocolException $exception) {
            self::assertStringContainsString('Timed out', $exception->getMessage());
        }
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testAWriteAfterTheChildExitedFailsInsteadOfKillingPhp(): void
    {
        $stream = $this->pipeTo([PHP_BINARY, '-r', 'exit(0);']);
        self::assertIsResource($this->child);
        $deadline = microtime(true) + 5.0;
        while (proc_get_status($this->child)['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $this->expectException(ProtocolException::class);
        $stream->write(str_repeat('x', 1_048_576), 1.0);
    }

    public function testAClosedStreamRefusesToReadAndWrite(): void
    {
        $stream = $this->pipeTo(['cat']);
        $stream->close();
        $stream->close();

        try {
            $stream->read(10, 0.1);
            self::fail('read after close');
        } catch (ProtocolException) {
        }
        $this->expectException(ProtocolException::class);
        $stream->write('x', 0.1);
    }

    /** @param list<string> $command */
    private function pipeTo(array $command): NativePipeStream
    {
        $child = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        self::assertIsResource($child);
        $this->child = $child;

        return new NativePipeStream($pipes[0], $pipes[1]);
    }

    private function readUntil(NativePipeStream $stream, int $bytes): string
    {
        $data = '';
        $deadline = microtime(true) + 5.0;
        while (strlen($data) < $bytes && microtime(true) < $deadline) {
            $data .= $stream->read($bytes - strlen($data), 1.0);
        }

        return $data;
    }
}
