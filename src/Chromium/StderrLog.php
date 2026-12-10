<?php

declare(strict_types=1);

namespace Pam\Browser\Chromium;

use Pam\Browser\Exception\BrowserException;

/**
 * Where the browser's stderr goes: a private temporary file (0600, from
 * tmpfile()), so a failed launch can say why. A file and not a pipe: nothing
 * reads stderr during a session, and a full pipe would block Chrome.
 *
 * The browser writes through one handle and this class reads through another,
 * so reading never moves the browser's write offset. On POSIX systems the file
 * is unlinked as soon as both handles are open: nothing is left on disk even
 * if PHP is killed, and the space is freed once the browser has exited and
 * close() ran. Elsewhere, tmpfile() removes it on close().
 *
 * @internal
 */
final class StderrLog
{
    /** The tail shown in an exception: at most this many bytes... */
    public const TAIL_BYTES = 2048;

    /** ...and at most this many lines, whichever is shorter. */
    public const TAIL_LINES = 20;

    /** How far back from the end the sandbox failure is looked for. */
    private const SCAN_BYTES = 65_536;

    /** Signals whose numbers are the same on Linux and macOS. */
    private const SIGNALS = [
        1 => 'SIGHUP',
        2 => 'SIGINT',
        3 => 'SIGQUIT',
        4 => 'SIGILL',
        5 => 'SIGTRAP',
        6 => 'SIGABRT',
        8 => 'SIGFPE',
        9 => 'SIGKILL',
        11 => 'SIGSEGV',
        13 => 'SIGPIPE',
        14 => 'SIGALRM',
        15 => 'SIGTERM',
    ];

    /**
     * @param resource|null $writer
     * @param resource|null $reader
     */
    private function __construct(
        private $writer,
        private $reader,
        private bool $onlyFatalLogs,
    ) {
    }

    /** @param bool $onlyFatalLogs the browser was started with --log-level=3 */
    public static function open(bool $onlyFatalLogs = false): self
    {
        $writer = tmpfile();
        if ($writer === false) {
            throw new BrowserException('Unable to create a temporary file for the Chromium error output.');
        }
        $path = stream_get_meta_data($writer)['uri'] ?? null;
        $reader = is_string($path) ? @fopen($path, 'rb') : false;
        if ($reader === false) {
            fclose($writer);
            throw new BrowserException('Unable to open the temporary file for the Chromium error output.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            // Both handles keep the file; the browser inherits the writer's.
            @unlink($path);
        }

        return new self($writer, $reader, $onlyFatalLogs);
    }

    /**
     * The proc_open() descriptor for the browser's stderr.
     *
     * @return resource
     */
    public function descriptor()
    {
        return $this->writer ?? throw new \LogicException('The Chromium error output is closed.');
    }

    /**
     * The launch failure with how the browser ended, the end of its stderr
     * and, when its sandbox could not start, what to do about it.
     *
     * @param ?array{running: bool, signaled: bool, termsig: int, exitcode: int} $status
     *        the process status when it exited, null while it still runs
     */
    public function failure(string $message, ?array $status = null): BrowserException
    {
        if ($status !== null && !$status['running']) {
            $message = sprintf('%s: %s.', rtrim($message, '.'), self::describeExit($status));
        }

        $output = $this->read();
        $tail = self::tail($output);
        if ($tail !== '') {
            $message .= " Its stderr ended with:\n".$tail;
        } elseif ($this->onlyFatalLogs) {
            $message .= ' It wrote nothing to stderr: PAM Browser starts it with --log-level=3 (fatal errors only);'
                .' pass --log-level=0 in LaunchOptions::$arguments to see its other errors, such as a missing display.';
        }
        if (self::isSandboxFailure($output)) {
            $message .= "\nChrome's sandbox could not start: it needs unprivileged user namespaces or its SUID helper"
                .' (chrome-sandbox). Where neither is available, such as a container or a root account, pass'
                .' --no-sandbox in LaunchOptions::$arguments.';
        }

        return new BrowserException($message);
    }

    public function close(): void
    {
        foreach ([$this->reader, $this->writer] as $handle) {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        $this->reader = null;
        $this->writer = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @param array{running: bool, signaled: bool, termsig: int, exitcode: int} $status */
    public static function describeExit(array $status): string
    {
        if ($status['signaled']) {
            $name = self::SIGNALS[$status['termsig']] ?? null;

            return $name === null
                ? sprintf('terminated by signal %d', $status['termsig'])
                : sprintf('terminated by signal %d (%s)', $status['termsig'], $name);
        }

        return sprintf('exit code %d', $status['exitcode']);
    }

    /**
     * The last TAIL_LINES lines within the last TAIL_BYTES bytes, without
     * terminal control sequences or other control characters.
     */
    public static function tail(string $output): string
    {
        $output = self::clean($output);
        $output = rtrim($output, "\n");
        if ($output === '') {
            return '';
        }
        if (strlen($output) > self::TAIL_BYTES) {
            $output = substr($output, -self::TAIL_BYTES);
            // Never start inside a multibyte character, nor with a cut line.
            $output = ltrim($output, "\x80..\xBF");
            $newline = strpos($output, "\n");
            if ($newline !== false) {
                $output = substr($output, $newline + 1);
            }
        }
        $lines = explode("\n", $output);

        return implode("\n", array_slice($lines, -self::TAIL_LINES));
    }

    public static function isSandboxFailure(string $output): bool
    {
        return str_contains($output, 'setuid_sandbox_host') || str_contains($output, 'No usable sandbox');
    }

    private function read(): string
    {
        if (!is_resource($this->reader)) {
            return '';
        }
        clearstatcache();
        $stat = fstat($this->reader);
        $size = is_array($stat) ? $stat['size'] : 0;
        $offset = max(0, $size - self::SCAN_BYTES);
        if ($size <= 0 || fseek($this->reader, $offset) !== 0) {
            return '';
        }
        $output = stream_get_contents($this->reader, self::SCAN_BYTES);
        if (!is_string($output)) {
            return '';
        }
        if ($offset > 0) {
            // Started inside a line, perhaps inside a character: skip to the next line.
            $newline = strpos($output, "\n");
            $output = $newline === false ? '' : substr($output, $newline + 1);
        }

        return $output;
    }

    private static function clean(string $output): string
    {
        $output = str_replace(["\r\n", "\r"], "\n", $output);
        // CSI (colours, cursor moves) and OSC (window titles, links) sequences.
        $output = (string) preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]|\x1B\][^\x07\x1B]*(?:\x07|\x1B\\\\)?|\x1B./s', '', $output);
        // Any other C0 control character and DEL; tabs become spaces.
        $output = str_replace("\t", ' ', $output);
        $output = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $output);
        if (preg_match('//u', $output) === 1) {
            // C1 controls, of which U+009B starts a CSI sequence on some terminals.
            return (string) preg_replace('/[\x{80}-\x{9F}]/u', '', $output);
        }

        // Not UTF-8: keep the printable ASCII only.
        return (string) preg_replace('/[^\x0A\x20-\x7E]/', '?', $output);
    }
}
