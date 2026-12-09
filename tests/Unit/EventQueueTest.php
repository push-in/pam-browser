<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Connection;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Protocol\Event;
use Pam\Browser\Transport\Transport;
use PHPUnit\Framework\TestCase;

final class EventQueueTest extends TestCase
{
    private const int MIB = 1_048_576;

    public function testLargeEventsReachListenersWithoutBeingRetained(): void
    {
        // 20 console.log() calls of 2 MiB each, as a page can make them.
        $transport = new GeneratedTransport((static function (): \Generator {
            for ($index = 0; $index < 20; ++$index) {
                yield '{"method":"Runtime.consoleAPICalled","params":{"type":"log","args":[{"type":"string","value":"'
                    .str_repeat(chr(97 + $index), 2 * self::MIB).'"}]}}';
            }
            yield null; // a generator holds its last value until the next yield
        })());
        $connection = new Connection($transport, self::MIB);
        $seen = 0;
        $connection->on('Runtime.consoleAPICalled', static function (Event $event) use (&$seen): void {
            ++$seen;
        });

        $before = memory_get_usage();
        while ($connection->pump(0.0)) {
        }
        $retained = memory_get_usage() - $before;

        self::assertSame(20, $seen);
        self::assertLessThan(self::MIB, $retained, sprintf('%.1f MiB stayed in memory after the events were handled', $retained / self::MIB));
    }

    public function testTheQueueKeepsWithinItsMemoryBudget(): void
    {
        // 40 events of 256 KiB fit the old 256-per-method count, not an 8 MiB budget.
        $transport = new GeneratedTransport((static function (): \Generator {
            for ($index = 0; $index < 40; ++$index) {
                yield '{"method":"Network.dataReceived","params":{"requestId":"'.$index.'","data":"'.str_repeat('d', 262_144).'"}}';
            }
            yield null; // a generator holds its last value until the next yield
        })());
        $connection = new Connection($transport);

        $before = memory_get_usage();
        while ($connection->pump(0.0)) {
        }
        $retained = memory_get_usage() - $before;

        self::assertLessThan(Connection::DEFAULT_MAX_QUEUED_EVENT_BYTES + self::MIB, $retained);
        self::assertGreaterThan(6 * self::MIB, $retained, 'recent events stay queued for waitForEvent()');
        $newest = $connection->waitForEvent(
            'Network.dataReceived',
            static fn (Event $event): bool => ($event->parameters['requestId'] ?? null) === '39',
            0.01,
        );
        self::assertSame('39', $newest->parameters['requestId']);
    }

    public function testWaitForEventStillFindsAnEventThatArrivedEarlierEvenWithAListener(): void
    {
        $connection = new Connection(new GeneratedTransport((static function (): \Generator {
            yield '{"method":"Page.loadEventFired","params":{"timestamp":1},"sessionId":"s"}';
            yield '{"id":1,"result":{"frameId":"f"}}';
        })()));
        $heard = 0;
        $connection->on('Page.loadEventFired', static function () use (&$heard): void {
            ++$heard;
        });

        self::assertSame(['frameId' => 'f'], $connection->command('Page.navigate'));
        $event = $connection->waitForEvent('Page.loadEventFired', static fn (Event $event): bool => $event->sessionId === 's', 0.01);

        self::assertSame(1, $heard);
        self::assertSame(1, $event->parameters['timestamp']);
    }

    public function testTheOldestEventsLeaveTheQueueFirstAcrossMethods(): void
    {
        $event = static fn (string $method, string $id): string => '{"method":"'.$method.'","params":{"id":"'.$id.'","pad":"'.str_repeat('p', 100_000).'"}}';
        $connection = new Connection(new GeneratedTransport((static function () use ($event): \Generator {
            yield $event('A', 'a1');
            yield $event('B', 'b1');
            yield $event('A', 'a2');
            yield $event('B', 'b2');
        })()), 350_000);
        while ($connection->pump(0.0)) {
        }

        self::assertSame('a2', $connection->waitForEvent('A', null, 0.01)->parameters['id']);
        self::assertSame('b1', $connection->waitForEvent('B', null, 0.01)->parameters['id']);
        self::assertSame('b2', $connection->waitForEvent('B', null, 0.01)->parameters['id']);
        $this->expectException(ProtocolException::class);
        $connection->waitForEvent('A', null, 0.01);
    }

    public function testAZeroBudgetKeepsNothingForWaitForEvent(): void
    {
        $connection = new Connection(new GeneratedTransport((static function (): \Generator {
            yield '{"method":"Page.loadEventFired","params":{}}';
        })()), 0);
        $heard = 0;
        $connection->on('Page.loadEventFired', static function () use (&$heard): void {
            ++$heard;
        });

        self::assertTrue($connection->pump(0.0));
        self::assertSame(1, $heard);
        $this->expectException(ProtocolException::class);
        $connection->waitForEvent('Page.loadEventFired', null, 0.01);
    }

    public function testACommandWhoseResponseWasDroppedFailsAtOnce(): void
    {
        $connection = new Connection(new GeneratedTransport((static function (): \Generator {
            yield new MessageTooLarge(80 * self::MIB, 64 * self::MIB, '{"id":1,"result":{"data":"iVBORw0KGgo');
            yield '{"id":2,"result":{}}';
        })()));

        $started = microtime(true);
        try {
            $connection->command('Page.captureScreenshot', timeoutSeconds: 30.0);
            self::fail('Expected the dropped response to fail the command.');
        } catch (MessageTooLarge $exception) {
            self::assertSame(80 * self::MIB, $exception->bytes);
        }
        self::assertLessThan(1.0, microtime(true) - $started);
        self::assertSame([], $connection->command('Runtime.evaluate'), 'the next command works');
    }

    public function testADroppedEventIsSkippedByCommandsAndPump(): void
    {
        $heard = 0;
        $connection = new Connection(new GeneratedTransport((static function (): \Generator {
            yield new MessageTooLarge(70 * self::MIB, 64 * self::MIB, '{"method":"Runtime.consoleAPICalled","params":{"type":"log"');
            yield '{"id":1,"result":{"ok":true}}';
            yield new MessageTooLarge(70 * self::MIB, 64 * self::MIB, '{"method":"Runtime.consoleAPICalled","params":{"type":"log"');
        })()));
        $connection->on('Runtime.consoleAPICalled', static function () use (&$heard): void {
            ++$heard;
        });

        self::assertSame(['ok' => true], $connection->command('Runtime.evaluate'));
        self::assertTrue($connection->pump(0.0), 'a dropped message counts as read');
        self::assertFalse($connection->pump(0.0));
        self::assertSame(0, $heard);
    }

    public function testANumericEventMethodFromAHostileEndpointIsEvictedLikeAnyOther(): void
    {
        $connection = new Connection(new GeneratedTransport((static function (): \Generator {
            yield '{"method":"123","params":{"pad":"'.str_repeat('p', 100_000).'"}}';
            yield '{"method":"Page.loadEventFired","params":{"pad":"'.str_repeat('p', 100_000).'"}}';
        })()), 150_000);
        while ($connection->pump(0.0)) {
        }

        self::assertSame('Page.loadEventFired', $connection->waitForEvent('Page.loadEventFired', null, 0.01)->method);
    }

    public function testTheBudgetCannotBeNegative(): void
    {
        $this->expectException(ProtocolException::class);
        new Connection(new GeneratedTransport((static function (): \Generator {
            yield from [];
        })()), -1);
    }
}

/**
 * Hands out the generator's messages one per receive(): null is a receive()
 * that timed out, and an exception is thrown, as the WebSocket transport does
 * for a dropped message.
 */
final class GeneratedTransport implements Transport
{
    /** @param \Generator<int, string|\Throwable|null> $incoming */
    public function __construct(private readonly \Generator $incoming)
    {
    }

    public function send(string $payload): void
    {
    }

    public function receive(float $timeoutSeconds): ?string
    {
        if (!$this->incoming->valid()) {
            return null;
        }
        $next = $this->incoming->current();
        $this->incoming->next();
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function close(): void
    {
    }
}
