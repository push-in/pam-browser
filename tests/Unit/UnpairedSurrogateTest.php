<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use JsonException;
use Pam\Browser\Connection;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Page;
use Pam\Browser\Protocol\Event;
use Pam\Browser\Protocol\Json;
use Pam\Browser\Protocol\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A JavaScript string may hold an unpaired UTF-16 surrogate ('\uD800'). Chrome
 * sends it as the JSON escape "\ud800", which PHP refuses with
 * JSON_ERROR_UTF16 (push-in/pam-team#904).
 */
final class UnpairedSurrogateTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function strings(): iterable
    {
        yield 'unpaired high surrogate' => ['"a\ud800b"', "a\u{FFFD}b"];
        yield 'unpaired low surrogate' => ['"a\udc00b"', "a\u{FFFD}b"];
        yield 'high surrogate at the end' => ['"a\uDBFF"', "a\u{FFFD}"];
        yield 'two high surrogates before a low one' => ['"\ud800\ud83d\ude00"', "\u{FFFD}\u{1F600}"];
        yield 'low surrogate before a pair' => ['"\ude00\ud83d\ude00"', "\u{FFFD}\u{1F600}"];
        yield 'pair next to an unpaired one' => ['"\uD83D\uDE00\uDC00"', "\u{1F600}\u{FFFD}"];
        yield 'escaped backslash before u' => ['"\\\\ud800\udc01"', "\\ud800\u{FFFD}"];
        yield 'escaped backslash before an escape' => ['"\\\\\ud800"', "\\\u{FFFD}"];
        yield 'other escapes stay' => ['"\"\n\u00e9\ud800\/"', "\"\n\u{E9}\u{FFFD}/"];
    }

    #[DataProvider('strings')]
    public function testItReplacesOnlyUnpairedSurrogateEscapes(string $json, string $expected): void
    {
        self::assertSame($expected, Json::decode($json));
    }

    public function testItDecodesValidJsonUnchanged(): void
    {
        $json = '{"text":"\ud83d\ude00 \\\\ud800","n":[1,2.5,null,true]}';

        self::assertSame(json_decode($json, true, flags: JSON_THROW_ON_ERROR), Json::decode($json));
    }

    /**
     * A page decides what the fallback gets: 16 MiB of short escapes and one
     * unpaired surrogate. Its replacement must cost about as much as decoding
     * the message, not one PHP call per escape (about 30 times as much), since
     * the connection's other tabs wait for it.
     */
    public function testTheReplacementOfAMessageFullOfEscapesCostsAboutAsMuchAsDecodingIt(): void
    {
        $escapes = str_repeat('\\n', 1_000_000);
        $clean = '{"method":"Runtime.consoleAPICalled","params":{"value":"'.$escapes.'"}}';
        $hostile = '{"method":"Runtime.consoleAPICalled","params":{"value":"'.$escapes.'\ud800"}}';

        $decode = self::fastest(static fn (): mixed => json_decode($clean, true, flags: JSON_THROW_ON_ERROR));
        $fallback = self::fastest(static fn (): mixed => Json::decode($hostile));

        self::assertLessThan(
            10 * $decode,
            $fallback,
            sprintf('fallback %.1f ms vs json_decode %.1f ms', $fallback / 1e6, $decode / 1e6),
        );
    }

    public function testOtherMalformedJsonStillFails(): void
    {
        foreach (['{"a":', "\"\xff\"", '"\ud800" trailing'] as $json) {
            try {
                Json::decode($json);
                self::fail('Expected malformed JSON to fail: '.$json);
            } catch (JsonException $exception) {
                self::assertNotSame(JSON_ERROR_UTF16, $exception->getCode(), $json);
            }
        }
    }

    public function testResponseDecodesAnUnpairedSurrogate(): void
    {
        $response = Response::fromPayload('{"id":7,"result":{"value":"a\ud800b"}}');

        self::assertSame(['value' => "a\u{FFFD}b"], $response->result);
    }

    public function testAnEventWithAnUnpairedSurrogateDoesNotFailTheCommandInProgress(): void
    {
        $transport = new ConnectionFakeTransport([
            '{"method":"Runtime.consoleAPICalled","sessionId":"tab-a","params":{"type":"log","args":[{"type":"string","value":"x\ud800"}]}}',
            '{"id":1,"result":{"product":"Chrome/151"}}',
        ]);
        $connection = new Connection($transport);
        $logged = null;
        $connection->on('Runtime.consoleAPICalled', static function (Event $event) use (&$logged): void {
            $logged = $event->parameters['args'];
        });

        self::assertSame(['product' => 'Chrome/151'], $connection->command('Browser.getVersion', sessionId: 'tab-b'));
        self::assertSame([['type' => 'string', 'value' => "x\u{FFFD}"]], $logged);
    }

    public function testAQueuedResponseWithAnUnpairedSurrogateIsDecoded(): void
    {
        $transport = new ConnectionFakeTransport([
            '{"id":2,"result":{"value":"\udfff"}}',
            '{"id":1,"result":{}}',
        ]);
        $connection = new Connection($transport);
        $connection->command('Page.enable');

        // Response 2 arrived while command 1 waited; command 2 reads it from the queue.
        self::assertSame(['value' => "\u{FFFD}"], $connection->command('Runtime.evaluate'));
    }

    public function testEvaluateReturnsTheReplacementCharacter(): void
    {
        $page = new Page(new Connection(new ConnectionFakeTransport([
            '{"id":1,"result":{"result":{"type":"string","value":"a\ud800b"}}}',
        ])), 'target', 'session');

        self::assertSame("a\u{FFFD}b", $page->evaluate("'a\\uD800b'"));
    }

    public function testABindingPayloadWithAnUnpairedSurrogateReachesTheCallback(): void
    {
        $transport = new ConnectionFakeTransport([
            '{"id":1,"result":{}}',
            // JSON.stringify(['x\uD800']) in the page, sent as a string parameter.
            '{"method":"Runtime.bindingCalled","sessionId":"session","params":{"name":"bridge","payload":"[\"x\\\\ud800\"]"}}',
        ]);
        $page = new Page(new Connection($transport), 'target', 'session');
        $received = null;
        $page->exposeBinding('bridge', static function (mixed $value) use (&$received): void {
            $received = $value;
        });

        self::assertTrue($page->pump());
        self::assertSame(["x\u{FFFD}"], $received);
    }

    public function testMalformedJsonFromCdpStillFails(): void
    {
        $connection = new Connection(new ConnectionFakeTransport(['{"id":1,"result":']));

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Received malformed JSON from CDP.');
        $connection->command('Browser.getVersion');
    }

    /** @param callable(): mixed $run */
    private static function fastest(callable $run): int
    {
        $best = PHP_INT_MAX;
        for ($i = 0; $i < 5; ++$i) {
            $started = hrtime(true);
            $run();
            $best = min($best, hrtime(true) - $started);
        }

        return $best;
    }
}
