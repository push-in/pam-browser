<?php

declare(strict_types=1);

namespace Pam\Browser\Tests\Unit;

use Pam\Browser\Chromium\BrowserProcess;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Chromium\StderrLog;
use Pam\Browser\Exception\BrowserException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * Launches fake browsers (executable scripts) to check what a failed launch
 * reports: how the process ended and the end of its stderr.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class LaunchFailureTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $temporaryBefore;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-browser-fakes-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->temporaryBefore = self::temporaryEntries();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            } elseif (is_dir($path) && !in_array(basename($path), ['.', '..'], true)) {
                array_map('unlink', glob($path.'/*') ?: []);
                rmdir($path);
            }
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{bool}> */
    public static function transports(): iterable
    {
        yield 'pipe' => [false];
        yield 'port' => [true];
    }

    #[DataProvider('transports')]
    public function testAnExitCarriesTheLastLinesOfStderr(bool $port): void
    {
        $chrome = $this->fake('for i in $(seq 1 50); do echo "chrome says line $i" >&2; done; exit 1');

        $message = $this->launchFailure($chrome, $port);

        self::assertStringStartsWith('Chrome/Chromium exited before exposing CDP: exit code 1.', $message);
        $stderr = self::stderrOf($message);
        self::assertSame(
            array_map(static fn (int $line): string => 'chrome says line '.$line, range(31, 50)),
            explode("\n", $stderr),
        );
        $this->assertNoLogLeft();
    }

    #[DataProvider('transports')]
    public function testLongLinesAreCutToTheLast2KiB(bool $port): void
    {
        $chrome = $this->fake('for i in $(seq 1 50); do printf "%04d%0196d\n" "$i" 0 >&2; done; exit 3');

        $stderr = self::stderrOf($this->launchFailure($chrome, $port));

        self::assertLessThanOrEqual(StderrLog::TAIL_BYTES, strlen($stderr));
        $lines = explode("\n", $stderr);
        self::assertSame('0050', substr((string) end($lines), 0, 4));
        foreach ($lines as $line) {
            // Whole lines only: the cut never leaves half a line at the top.
            self::assertSame(200, strlen($line));
        }
        self::assertCount(10, $lines);
    }

    #[DataProvider('transports')]
    public function testADeathBySignalIsNamedInsteadOfExitCodeMinusOne(bool $port): void
    {
        $chrome = $this->fake('echo "about to abort" >&2; kill -ABRT $$');

        $message = $this->launchFailure($chrome, $port);

        self::assertStringStartsWith(
            'Chrome/Chromium exited before exposing CDP: terminated by signal 6 (SIGABRT).',
            $message,
        );
        self::assertStringNotContainsString('exit code -1', $message);
        self::assertSame('about to abort', self::stderrOf($message));
    }

    #[DataProvider('transports')]
    public function testASandboxFailureExplainsWhatToPass(bool $port): void
    {
        $chrome = $this->fake(
            'echo "[1:1:FATAL:setuid_sandbox_host.cc(163)] The SUID sandbox helper binary was found, but is not configured correctly." >&2; kill -TRAP $$',
        );

        $message = $this->launchFailure($chrome, $port);

        self::assertStringContainsString('terminated by signal 5 (SIGTRAP)', $message);
        self::assertStringContainsString('setuid_sandbox_host.cc', $message);
        self::assertStringContainsString("\nChrome's sandbox could not start", $message);
        self::assertStringContainsString('--no-sandbox in LaunchOptions::$arguments', $message);
    }

    public function testNoSandboxHintForOtherFailures(): void
    {
        $message = $this->launchFailure($this->fake('echo "cannot open display" >&2; exit 1'), false);

        self::assertStringNotContainsString('sandbox', $message);
    }

    public function testTerminalControlSequencesAreRemoved(): void
    {
        $chrome = $this->fake('printf "\033[31mred\033[0m \033]0;title\007done\tnow\r\n\001bell\n" >&2; exit 1');

        $stderr = self::stderrOf($this->launchFailure($chrome, false));

        self::assertSame("red done now\nbell", $stderr);
    }

    public function testAnExitWithoutStderrSaysOnlyHowItEnded(): void
    {
        $message = $this->launchFailure($this->fake('exit 127'), true);

        self::assertSame('Chrome/Chromium exited before exposing CDP: exit code 127.', $message);
    }

    public function testACallersProfileOnlyHoldsWhatTheBrowserWrote(): void
    {
        $profile = $this->directory.'/profile';
        $chrome = $this->fake('echo crashed >&2; exit 1');

        $this->launchFailure($chrome, false, $profile);

        self::assertDirectoryExists($profile);
        self::assertSame([], array_values(array_diff(scandir($profile) ?: [], ['.', '..'])));
        $this->assertNoLogLeft();
    }

    #[DataProvider('transports')]
    public function testAMebibyteOfStderrDoesNotStallTheLaunchAndCloseLeavesNothing(bool $port): void
    {
        $process = BrowserProcess::launch(new LaunchOptions(
            executable: $this->cdpFake(),
            timeoutSeconds: 10.0,
            remoteDebuggingPort: $port,
        ));
        $profile = $process->userDataDirectory;
        try {
            if ($port) {
                self::assertSame('ws://127.0.0.1:9222/devtools/browser/fake', $process->webSocketUrl);
            } else {
                self::assertNotNull($process->pipeTransport());
            }
        } finally {
            $process->close();
        }

        self::assertDirectoryDoesNotExist($profile);
        $this->assertNoLogLeft();
    }

    public function testTheTailStartsOnAWholeCharacterAndLine(): void
    {
        $output = str_repeat('é', 3000)."\nlast line ✓\n";

        $tail = StderrLog::tail($output);

        self::assertSame('last line ✓', $tail);
        self::assertSame(1, preg_match('//u', StderrLog::tail(str_repeat('é', 3000))));
        self::assertLessThanOrEqual(StderrLog::TAIL_BYTES, strlen(StderrLog::tail(str_repeat('é', 3000))));
    }

    public function testOutputThatIsNotUtf8KeepsOnlyPrintableAscii(): void
    {
        self::assertSame('caf? ok', StderrLog::tail("caf\xE9 ok\n"));
    }

    private function fake(string $body): string
    {
        $path = $this->directory.'/chrome-'.bin2hex(random_bytes(4));
        self::assertNotFalse(file_put_contents($path, "#!/bin/sh\n".$body."\n"));
        chmod($path, 0700);

        return $path;
    }

    /**
     * A browser that writes 1 MiB to stderr before it exposes CDP, on the
     * pipe (answers Browser.getVersion, quits when the pipe closes) or on the
     * port (writes DevToolsActivePort, quits on SIGTERM).
     */
    private function cdpFake(): string
    {
        return $this->fake(<<<'SH'
            head -c 1048576 /dev/zero | tr '\000' x >&2
            profile=
            pipe=
            for argument; do
                case "$argument" in
                    --user-data-dir=*) profile=${argument#--user-data-dir=} ;;
                    --remote-debugging-pipe) pipe=1 ;;
                esac
            done
            if [ -n "$pipe" ]; then
                printf '{"id":0,"result":{"product":"Fake/1.0"}}\000' >&4
                exec cat <&3 >/dev/null
            fi
            printf '9222\n/devtools/browser/fake\n' > "$profile/DevToolsActivePort"
            exec sleep 30
            SH);
    }

    private function launchFailure(string $executable, bool $port, ?string $profile = null): string
    {
        try {
            $process = BrowserProcess::launch(new LaunchOptions(
                executable: $executable,
                userDataDirectory: $profile,
                timeoutSeconds: 5.0,
                remoteDebuggingPort: $port,
            ));
        } catch (BrowserException $exception) {
            return $exception->getMessage();
        }
        $process->close();
        self::fail('The fake browser launched.');
    }

    private static function stderrOf(string $message): string
    {
        $marker = " Its stderr ended with:\n";
        $start = strpos($message, $marker);
        self::assertNotFalse($start, 'No stderr in: '.$message);
        $stderr = substr($message, $start + strlen($marker));
        $hint = strpos($stderr, "\nChrome's sandbox");

        return $hint === false ? $stderr : substr($stderr, 0, $hint);
    }

    private function assertNoLogLeft(): void
    {
        clearstatcache();
        self::assertSame([], array_values(array_diff(self::temporaryEntries(), $this->temporaryBefore)));
        // Not even unlinked but still open: the process holds no handle on a log.
        foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
            $target = @readlink($fd);
            if (is_string($target)) {
                self::assertStringNotContainsString(sys_get_temp_dir().DIRECTORY_SEPARATOR.'php', $target);
            }
        }
    }

    /** @return list<string> */
    private static function temporaryEntries(): array
    {
        return array_values(array_filter(
            scandir(sys_get_temp_dir()) ?: [],
            static fn (string $name): bool => str_starts_with($name, 'php') || str_starts_with($name, 'pam-browser-'),
        ));
    }
}
