<?php

declare(strict_types=1);

namespace Pam\Browser\Chromium;

use Pam\Browser\Exception\BrowserException;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Transport\NativePipeStream;
use Pam\Browser\Transport\PamPipeStream;
use Pam\Browser\Transport\PipeStream;
use Pam\Browser\Transport\PipeTransport;
use Pam\Stream\Streams;

final class BrowserProcess
{
    /**
     * Browsers still open, by object id, with the PHP process that launched
     * them: closed by a shutdown function, which PHP still runs after a fatal
     * error, unlike destructors.
     *
     * @var array<int, array{\WeakReference<self>, int|false}>
     */
    private static array $open = [];

    private static bool $closesAtShutdown = false;

    /** @var resource|null */
    private $process;

    private bool $closed = false;

    /**
     * @param resource $process
     * @param ?string $webSocketUrl the debugging port's endpoint, only with
     *        LaunchOptions::$remoteDebuggingPort; null when CDP runs over the pipe
     */
    private function __construct(
        $process,
        public readonly ?string $webSocketUrl,
        public readonly string $userDataDirectory,
        private readonly bool $ownsUserDataDirectory,
        private readonly ?PipeTransport $pipe,
        private readonly StderrLog $stderr,
    ) {
        $this->process = $process;
        self::$open[spl_object_id($this)] = [\WeakReference::create($this), getmypid()];
        if (!self::$closesAtShutdown) {
            self::$closesAtShutdown = true;
            register_shutdown_function(self::closeOpenAtShutdown(...));
        }
    }

    public static function launch(?LaunchOptions $options = null): self
    {
        $options ??= new LaunchOptions();
        $executable = ExecutableLocator::discover($options->executable);
        $ownsDirectory = $options->userDataDirectory === null;
        $userDataDirectory = $options->userDataDirectory ?? self::temporaryDirectory();
        if (!is_dir($userDataDirectory) && !mkdir($userDataDirectory, 0700, true)) {
            throw new BrowserException('Unable to create the Chromium user data directory.');
        }
        self::removeStaleActivePort($userDataDirectory);
        try {
            $stderr = StderrLog::open(onlyFatalLogs: self::onlyFatalLogs($options));
        } catch (BrowserException $exception) {
            if ($ownsDirectory) {
                self::removeDirectory($userDataDirectory);
            }
            throw $exception;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', '/dev/null', 'a'],
            // Read back only when the launch fails, to say why.
            2 => $stderr->descriptor(),
        ];
        if (!$options->remoteDebuggingPort) {
            // --remote-debugging-pipe: Chrome reads CDP from its fd 3 and
            // writes it to its fd 4, pipes only this process holds.
            $descriptors[3] = ['pipe', 'r'];
            $descriptors[4] = ['pipe', 'w'];
        }
        $pipes = [];
        $process = proc_open(
            self::arguments($executable, $userDataDirectory, $options),
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            $stderr->close();
            if ($ownsDirectory) {
                self::removeDirectory($userDataDirectory);
            }
            throw new BrowserException('Unable to launch Chrome/Chromium.');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $pipe = null;
        try {
            if ($options->remoteDebuggingPort) {
                $webSocketUrl = self::awaitEndpoint($process, $userDataDirectory, $options->timeoutSeconds, $stderr);
            } else {
                $webSocketUrl = null;
                $pipe = new PipeTransport(
                    self::pipeStream($pipes[3], $pipes[4]),
                    $options->timeoutSeconds,
                    $options->maxMessageBytes,
                );
                self::awaitPipe($process, $pipe, $options->timeoutSeconds, $stderr);
            }
        } catch (\Throwable $exception) {
            if ($pipe !== null) {
                $pipe->close();
            } else {
                foreach ([3, 4] as $descriptor) {
                    if (isset($pipes[$descriptor]) && is_resource($pipes[$descriptor])) {
                        fclose($pipes[$descriptor]);
                    }
                }
            }
            proc_terminate($process);
            proc_close($process);
            $stderr->close();
            if ($ownsDirectory) {
                self::removeDirectory($userDataDirectory);
            }
            throw $exception;
        }

        return new self($process, $webSocketUrl, $userDataDirectory, $ownsDirectory, $pipe, $stderr);
    }

    /**
     * PAM's non-blocking streams in the PAM runtime; stream_select() on stock
     * PHP, where Pam\Stream does not exist.
     *
     * @param resource $toBrowser
     * @param resource $fromBrowser
     */
    private static function pipeStream($toBrowser, $fromBrowser): PipeStream
    {
        return class_exists(Streams::class)
            ? new PamPipeStream($toBrowser, $fromBrowser)
            : new NativePipeStream($toBrowser, $fromBrowser);
    }

    /** The CDP transport over the browser's pipe; null with LaunchOptions::$remoteDebuggingPort. */
    public function pipeTransport(): ?PipeTransport
    {
        return $this->pipe;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        unset(self::$open[spl_object_id($this)]);

        // Chrome treats the end of its CDP pipe as a request to quit.
        try {
            $this->pipe?->close();
        } catch (\Throwable) {
            // The process is stopped below either way.
        }

        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
        }
        $this->process = null;
        $this->stderr->close();

        if ($this->ownsUserDataDirectory) {
            self::removeDirectory($this->userDataDirectory);
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * A fatal error (memory_limit, max_execution_time) skips destructors, and
     * the browser would keep running after PHP exits. A forked child leaves
     * its parent's browsers alone.
     */
    private static function closeOpenAtShutdown(): void
    {
        $pid = getmypid();
        foreach (self::$open as $key => [$reference, $owner]) {
            if ($owner !== $pid) {
                continue;
            }
            unset(self::$open[$key]);
            try {
                $reference->get()?->close();
            } catch (\Throwable) {
                // Best effort while PHP shuts down.
            }
        }
    }

    /** @return list<string> */
    private static function arguments(string $executable, string $userDataDirectory, LaunchOptions $options): array
    {
        $arguments = [$executable];
        if ($options->remoteDebuggingPort) {
            array_push($arguments, '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=0');
        } else {
            $arguments[] = '--remote-debugging-pipe';
        }
        array_push(
            $arguments,
            '--user-data-dir='.$userDataDirectory,
            '--no-first-run',
            '--no-default-browser-check',
            '--disable-background-networking',
            '--disable-component-update',
            '--disable-sync',
        );
        if ($options->headless) {
            $arguments[] = '--headless=new';
            $arguments[] = '--disable-gpu';
        }
        if (self::onlyFatalLogs($options)) {
            // Chrome writes ERROR lines to stderr by default, and a page can
            // provoke them in a loop (a failed TLS handshake per fetch): about
            // 35 KB/s into a file that lives as long as the browser. FATAL
            // lines, such as the sandbox's, still come through.
            $arguments[] = '--log-level=3';
        }
        array_push($arguments, ...$options->arguments);
        $arguments[] = 'about:blank';

        return $arguments;
    }

    /** Unless the caller chose Chrome's logging itself (--log-level, --enable-logging). */
    private static function onlyFatalLogs(LaunchOptions $options): bool
    {
        foreach ($options->arguments as $argument) {
            $switch = strtolower(ltrim($argument, '-/'));
            if (str_starts_with($switch, 'log-level') || str_starts_with($switch, 'enable-logging')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Waits until the browser answers over its pipe. It reads the pipe only
     * once DevTools is up; a browser that cannot start closes it.
     *
     * @param resource $process
     */
    private static function awaitPipe($process, PipeTransport $pipe, float $timeoutSeconds, StderrLog $stderr): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        try {
            $pipe->send('{"id":0,"method":"Browser.getVersion"}');
        } catch (ProtocolException) {
            // A browser that fails fast closes its end before the request goes out.
            self::awaitExitAfterClosedPipe($process, $deadline, $stderr);
        }

        while (($remaining = $deadline - microtime(true)) > 0) {
            try {
                $message = $pipe->receive($remaining);
            } catch (MessageTooLarge) {
                continue;
            } catch (ProtocolException) {
                $message = null;
            }
            if ($message !== null) {
                $decoded = json_decode($message, true);
                if (is_array($decoded) && ($decoded['id'] ?? null) === 0) {
                    if (!is_array($decoded['result'] ?? null)) {
                        throw $stderr->failure('Chrome/Chromium did not answer Browser.getVersion over its CDP pipe.');
                    }

                    return;
                }
                continue;
            }
            if ($pipe->isClosed()) {
                self::awaitExitAfterClosedPipe($process, $deadline, $stderr);
            }
        }

        throw $stderr->failure('Timed out waiting for the Chromium CDP pipe.');
    }

    /**
     * The browser closed its end of the pipe: it is exiting, without CDP.
     *
     * @param resource $process
     */
    private static function awaitExitAfterClosedPipe($process, float $deadline, StderrLog $stderr): never
    {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                throw $stderr->failure('Chrome/Chromium exited before exposing CDP.', $status);
            }
            self::delay(0.01);
        } while (microtime(true) < $deadline);

        throw $stderr->failure('Chrome/Chromium closed its CDP pipe without exiting.');
    }

    /** @param resource $process */
    private static function awaitEndpoint($process, string $directory, float $timeoutSeconds, StderrLog $stderr): string
    {
        $activePort = $directory.DIRECTORY_SEPARATOR.'DevToolsActivePort';
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                throw $stderr->failure('Chrome/Chromium exited before exposing CDP.', $status);
            }

            $contents = @file_get_contents($activePort);
            if (is_string($contents)) {
                $lines = preg_split('/\R/', trim($contents));
                $port = $lines[0] ?? null;
                $path = $lines[1] ?? null;
                if (is_string($port) && self::isValidPort($port) && is_string($path) && str_starts_with($path, '/')) {
                    return sprintf('ws://127.0.0.1:%d%s', (int) $port, $path);
                }
            }

            self::delay(0.01);
        } while (microtime(true) < $deadline);

        throw $stderr->failure('Timed out waiting for the Chromium CDP endpoint.');
    }

    private static function isValidPort(string $value): bool
    {
        if (preg_match('/^[0-9]{1,5}$/D', $value) !== 1) {
            return false;
        }
        $port = (int) $value;

        return $port >= 1 && $port <= 65_535;
    }

    private static function removeStaleActivePort(string $directory): void
    {
        $activePort = $directory.DIRECTORY_SEPARATOR.'DevToolsActivePort';
        if ((is_file($activePort) || is_link($activePort)) && !unlink($activePort)) {
            throw new BrowserException('Unable to remove the stale Chromium CDP endpoint marker.');
        }
    }

    private static function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-browser-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new BrowserException('Unable to create a temporary Chromium profile.');
        }

        return $directory;
    }

    private static function delay(float $seconds): void
    {
        if (function_exists('Pam\\Async\\delay')) {
            \Pam\Async\delay($seconds);
            return;
        }
        usleep((int) ($seconds * 1_000_000));
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || !str_starts_with(basename($directory), 'pam-browser-')) {
            return;
        }

        // Chrome's helper processes can still write here for a moment after
        // the browser process exited: a single pass often left Default/ behind.
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            self::removeTree($directory);
            clearstatcache(true, $directory);
            if (!is_dir($directory)) {
                return;
            }
            self::delay(0.05);
        }
    }

    private static function removeTree(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
