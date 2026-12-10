<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Chromium\BrowserProcess;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Exception\BrowserException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class BrowserProcessTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function portValues(): iterable
    {
        yield 'minimum' => ['1', true];
        yield 'common debugging port' => ['9222', true];
        yield 'maximum' => ['65535', true];
        yield 'zero' => ['0', false];
        yield 'overflow' => ['65536', false];
        yield 'sign' => ['+9222', false];
        yield 'whitespace' => [' 9222', false];
        yield 'non-digit' => ['922x', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('portValues')]
    public function testCdpPortValidationDoesNotDependOnCtype(string $value, bool $expected): void
    {
        $method = new ReflectionMethod(BrowserProcess::class, 'isValidPort');

        self::assertSame($expected, $method->invoke(null, $value));
    }

    public function testCdpRunsOverThePipeByDefaultAndNoDebuggingPortIsOpened(): void
    {
        $arguments = self::arguments(new LaunchOptions(arguments: ['--lang=pt-BR']));

        self::assertContains('--remote-debugging-pipe', $arguments);
        self::assertSame([], preg_grep('/^--remote-debugging-(port|address)/', $arguments));
        self::assertSame(['--lang=pt-BR', 'about:blank'], array_slice($arguments, -2));
        self::assertContains('--log-level=3', $arguments);
    }

    public function testTheDebuggingPortIsOnlyOpenedOnRequest(): void
    {
        $arguments = self::arguments(new LaunchOptions(remoteDebuggingPort: true));

        self::assertNotContains('--remote-debugging-pipe', $arguments);
        self::assertContains('--remote-debugging-address=127.0.0.1', $arguments);
        self::assertContains('--remote-debugging-port=0', $arguments);
    }

    /** @return iterable<string, array{string}> */
    public static function transportSwitches(): iterable
    {
        yield 'port' => ['--remote-debugging-port=9222'];
        yield 'address' => ['--remote-debugging-address=0.0.0.0'];
        yield 'pipe' => ['--remote-debugging-pipe'];
        yield 'one dash' => ['-remote-debugging-port=9222'];
        yield 'upper case' => ['--Remote-Debugging-Port=9222'];
    }

    #[DataProvider('transportSwitches')]
    public function testExtraArgumentsCannotChooseTheCdpTransport(string $switch): void
    {
        $this->expectException(BrowserException::class);
        $this->expectExceptionMessage('remoteDebuggingPort');

        new LaunchOptions(arguments: [$switch]);
    }

    public function testTheMessageLimitMustBePositive(): void
    {
        self::assertSame(64 * 1_048_576, (new LaunchOptions(maxMessageBytes: 64 * 1_048_576))->maxMessageBytes);
        self::assertSame(16_777_216, (new LaunchOptions())->maxMessageBytes);

        $this->expectException(BrowserException::class);
        $this->expectExceptionMessage('message limit');

        new LaunchOptions(maxMessageBytes: 0);
    }

    public function testPersistentProfileDropsItsStaleCdpMarkerBeforeLaunch(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-browser-marker-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $marker = $directory.DIRECTORY_SEPARATOR.'DevToolsActivePort';
        self::assertSame(21, file_put_contents($marker, "9222\n/devtools/stale\n"));
        try {
            $method = new ReflectionMethod(BrowserProcess::class, 'removeStaleActivePort');
            $method->invoke(null, $directory);
            self::assertFileDoesNotExist($marker);
        } finally {
            if (is_file($marker) || is_link($marker)) unlink($marker);
            if (is_dir($directory)) rmdir($directory);
        }
    }

    /** @return list<string> */
    private static function arguments(LaunchOptions $options): array
    {
        $method = new ReflectionMethod(BrowserProcess::class, 'arguments');
        /** @var list<string> */
        return $method->invoke(null, '/usr/bin/chromium', '/tmp/pam-browser-test', $options);
    }
}
