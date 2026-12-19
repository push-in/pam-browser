<?php

declare(strict_types=1);

use Pam\Browser\Browser;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Exception\MessageTooLarge;

require dirname(__DIR__).'/bootstrap.php';

$browser = Browser::launch();
try {
    // CDP runs over the browser's pipe: no debugging port for other local
    // accounts or a sidecar sharing the loopback to find.
    $listening = listeningTcpSockets($browser->profileDirectory());
    if ($listening !== [] || is_file($browser->profileDirectory().'/DevToolsActivePort')) {
        throw new RuntimeException('The browser listens on TCP: '.implode(', ', $listening));
    }
    // The same check sees the port of a browser launched with one.
    $withPort = Browser::launch(new LaunchOptions(remoteDebuggingPort: true));
    try {
        if (listeningTcpSockets($withPort->profileDirectory()) === []) {
            throw new RuntimeException('The TCP check did not find the debugging port it exists for.');
        }
    } finally {
        $withPort->close();
    }

    $version = $browser->version();
    $product = $version['product'] ?? null;
    if (!is_string($product) || !str_contains($product, 'Chrome')) {
        throw new RuntimeException('Browser.getVersion returned an invalid product.');
    }

    $page = $browser->newPage('data:text/html,<title>PAM Browser</title>');
    $title = $page->evaluate('document.title');
    if ($title !== 'PAM Browser') {
        throw new RuntimeException('Runtime.evaluate did not return the page title.');
    }

    $bindingPayload = null;
    $page->exposeBinding('pamBrowserTest', static function (mixed $payload) use (&$bindingPayload): void {
        $bindingPayload = $payload;
    });
    $page->evaluate('globalThis.pamBrowserTest(JSON.stringify({bridge: "ready"}))');
    if ($bindingPayload === null) {
        $page->pump(1.0);
    }
    if (!is_array($bindingPayload) || ($bindingPayload['bridge'] ?? null) !== 'ready') {
        throw new RuntimeException('Runtime binding did not deliver JavaScript data to PHP.');
    }

    // A JavaScript string may hold an unpaired UTF-16 surrogate. Chrome sends
    // it as the JSON escape "\ud800", which PHP refuses; it arrives as U+FFFD.
    if ($page->evaluate("'a\\uD800b'") !== "a\u{FFFD}b") {
        throw new RuntimeException('An unpaired surrogate in an evaluate result did not become U+FFFD.');
    }
    if ($page->evaluate("console.log('x\\uD800'); 3 + 3") !== 6) {
        throw new RuntimeException('A console event with an unpaired surrogate broke the evaluate in progress.');
    }
    $bindingPayload = null;
    $page->evaluate("globalThis.pamBrowserTest(JSON.stringify(['x\\uD800']))");
    if ($bindingPayload === null) {
        $page->pump(1.0);
    }
    if ($bindingPayload !== ["x\u{FFFD}"]) {
        throw new RuntimeException('A binding payload with an unpaired surrogate did not reach PHP.');
    }
    // Events of every tab share one connection: a page logging unpaired
    // surrogates must not fail the calls of another tab.
    $noisy = $browser->newPage('about:blank');
    $noisy->evaluate("globalThis.noise = setInterval(() => console.log('x\\uD800'), 5); true");
    $failures = [];
    for ($i = 0; $i < 100; $i++) {
        try {
            if ($page->evaluate('new Promise(resolve => setTimeout(() => resolve(1), 10))') !== 1) {
                $failures[] = 'wrong result';
            }
        } catch (Throwable $exception) {
            $failures[] = $exception->getMessage();
        }
    }
    $noisy->evaluate('clearInterval(globalThis.noise); true');
    if ($failures !== []) {
        throw new RuntimeException(sprintf(
            '%d of 100 evaluate calls failed while another tab logged unpaired surrogates: %s',
            count($failures),
            implode('; ', array_unique($failures)),
        ));
    }

    // A page decides how large Chrome's CDP messages are. One over the
    // transport limit (16 MiB) is dropped, and the connection keeps working.
    $logged = $page->evaluate('console.log("x".repeat(20 * 1024 * 1024)); "logged"');
    if ($logged !== 'logged' || $page->evaluate('6 * 7') !== 42) {
        throw new RuntimeException('The connection did not survive a CDP message over the byte limit.');
    }

    // LaunchOptions::$maxMessageBytes reaches the pipe: a result over the
    // default limit fails there and arrives whole with a higher one.
    $big = 'const s = "y".repeat(20 * 1024 * 1024); s';
    try {
        $page->evaluate($big);
        throw new RuntimeException('A 20 MiB result went through the default 16 MiB limit.');
    } catch (MessageTooLarge) {
    }
    $roomy = Browser::launch(new LaunchOptions(maxMessageBytes: 64 * 1024 * 1024));
    try {
        $result = $roomy->newPage()->evaluate($big);
        if (!is_string($result) || strlen($result) !== 20 * 1024 * 1024) {
            throw new RuntimeException('A 20 MiB result did not arrive whole under a 64 MiB limit.');
        }
        unset($result);
    } finally {
        $roomy->close();
    }

    // Events larger than the event queue budget (8 MiB) reach listeners only.
    $baseline = memory_get_usage();
    $page->evaluate('for (let i = 0; i < 20; i++) console.log(String.fromCharCode(97 + i).repeat(10 * 1024 * 1024)); true');
    $retained = memory_get_usage() - $baseline;
    if ($retained > 16 * 1024 * 1024) {
        throw new RuntimeException(sprintf('%.1f MiB of console events stayed in memory.', $retained / 1048576));
    }

    // Chrome's stderr goes to a file that lives as long as the browser. A page
    // can make Chrome log an ERROR line per failed TLS handshake, in a loop:
    // with the default --log-level=3 nothing is written; with Chrome's own
    // level (0) the same page writes hundreds of KB in a few seconds, which
    // proves the page did provoke them.
    [$tls, $tlsPort] = untrustedTlsServer();
    try {
        $quiet = stderrBytesAfterHandshakeFailures(Browser::launch(), $tlsPort);
        $chatty = stderrBytesAfterHandshakeFailures(Browser::launch(new LaunchOptions(arguments: ['--log-level=0'])), $tlsPort);
    } finally {
        proc_terminate($tls);
        proc_close($tls);
    }
    if ($quiet > 4096 || $chatty < 16384) {
        throw new RuntimeException(sprintf(
            'Failed TLS handshakes wrote %d bytes of stderr by default and %d with --log-level=0.',
            $quiet,
            $chatty,
        ));
    }

    // A fatal error skips destructors: the browser must not outlive PHP.
    // The child's stderr goes to a file: a Chrome that outlives the child
    // inherits it, and reading a pipe to its end would then never return.
    $childErrors = tempnam(sys_get_temp_dir(), 'pam-browser-fatal-');
    if ($childErrors === false) {
        throw new RuntimeException('Could not create a file for the child output.');
    }
    $child = proc_open([PHP_BINARY, __DIR__.'/fatal-child.php'], [1 => ['pipe', 'w'], 2 => ['file', $childErrors, 'w']], $pipes);
    if (!is_resource($child)) {
        throw new RuntimeException('Could not start the fatal error child.');
    }
    $profile = trim((string) fgets($pipes[1]));
    fclose($pipes[1]);
    $childExit = proc_close($child);
    $childOutput = file_get_contents($childErrors);
    unlink($childErrors);
    if ($profile === '' || $childExit === 0 || !str_contains((string) $childOutput, 'Allowed memory size')) {
        throw new RuntimeException('The child did not launch Chrome and die of a fatal error.');
    }
    clearstatcache();
    $running = processesUsing($profile);
    if ($running !== [] || is_dir($profile)) {
        $left = is_dir($profile) ? array_slice(scandir($profile) ?: [], 2) : [];
        $pkill = proc_open(['pkill', '-KILL', '-f', '--', '--user-data-dir='.$profile], [], $unused);
        if (is_resource($pkill)) {
            proc_close($pkill);
        }
        throw new RuntimeException(sprintf(
            'After the fatal error: %d Chrome process(es) still use %s, which still holds %s.',
            count($running),
            $profile,
            implode(', ', $left) ?: 'nothing',
        ));
    }

    fwrite(STDOUT, sprintf(
        "PAM Browser connected to %s over its CDP pipe (no TCP listener), created target %s, evaluated JavaScript, delivered a PHP binding, survived a 20 MiB CDP message, received one under a 64 MiB limit, kept %.1f MiB after 200 MiB of console events, wrote %d bytes of stderr during 5 s of failed TLS handshakes (%d with --log-level=0) and closed Chrome after a fatal error.\n",
        $product,
        $page->targetId,
        $retained / 1048576,
        $quiet,
        $chatty,
    ));
} finally {
    $browser->close();
}

/**
 * A local TLS server with a self-signed certificate (python3 and openssl, as
 * on the CI runner): every handshake Chrome tries fails with
 * ERR_CERT_AUTHORITY_INVALID.
 *
 * @return array{resource, int}
 */
function untrustedTlsServer(): array
{
    $server = proc_open(['python3', '-c', <<<'PY'
        import socket, ssl, subprocess, sys, tempfile, threading
        directory = tempfile.mkdtemp()
        subprocess.run(
            ["openssl", "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256", "-nodes",
             "-subj", "/CN=127.0.0.1", "-days", "1", "-keyout", directory + "/key.pem", "-out", directory + "/cert.pem"],
            check=True, capture_output=True,
        )
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(directory + "/cert.pem", directory + "/key.pem")
        listener = socket.socket()
        listener.bind(("127.0.0.1", 0))
        listener.listen(64)
        print(listener.getsockname()[1], flush=True)
        def handshake(connection):
            try:
                context.wrap_socket(connection, server_side=True).close()
            except Exception:
                connection.close()
        while True:
            connection, _ = listener.accept()
            threading.Thread(target=handshake, args=(connection,), daemon=True).start()
        PY], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the TLS server.');
    }
    $port = (int) fgets($pipes[1]);
    fclose($pipes[1]);
    if ($port < 1) {
        proc_close($server);
        throw new RuntimeException('The TLS server did not start (python3 and openssl are needed).');
    }

    return [$server, $port];
}

/** Size of the browser's stderr file after 5 s of a page fetching from the untrusted server in six loops. */
function stderrBytesAfterHandshakeFailures(Browser $browser, int $port): int
{
    try {
        $page = $browser->newPage('about:blank');
        $page->evaluate(sprintf(
            'for (let i = 0; i < 6; i++) (async () => { for (let n = 0; ; n++) { try { await fetch("https://127.0.0.1:%d/" + n); } catch (e) {} } })(); true',
            $port,
        ));
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $page->evaluate('1');
            usleep(100_000);
        }
        $attempts = $page->evaluate('performance.getEntriesByType("resource").length');
        if (!is_int($attempts) || $attempts < 20) {
            throw new RuntimeException('The page did not keep fetching: '.var_export($attempts, true));
        }
        $process = (new ReflectionProperty($browser, 'process'))->getValue($browser);
        $log = (new ReflectionProperty($process, 'stderr'))->getValue($process);
        $reader = (new ReflectionProperty($log, 'reader'))->getValue($log);
        $stat = is_resource($reader) ? fstat($reader) : false;
        if ($stat === false) {
            throw new RuntimeException('The stderr file is not open.');
        }

        return $stat['size'];
    } finally {
        $browser->close();
    }
}

/**
 * The processes whose command line holds --user-data-dir=$profile. pgrep runs
 * without a shell, since the `sh -c` line of exec() holds the pattern too and
 * pgrep would list that shell; `--` keeps the pattern's leading dashes from
 * being read as an option, which made pgrep print its usage and list nothing.
 *
 * @return list<int>
 */
function processesUsing(string $profile): array
{
    $pgrep = proc_open(['pgrep', '-f', '--', '--user-data-dir='.$profile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($pgrep)) {
        throw new RuntimeException('Could not start pgrep.');
    }
    $listed = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($pgrep);
    // 0: processes found, 1: none; anything else is a pgrep error.
    if ($status > 1) {
        throw new RuntimeException(sprintf('pgrep failed with status %d: %s', $status, trim($error)));
    }

    return array_map(intval(...), preg_split('/\s+/', trim($listed), -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

/**
 * Local addresses (hex, as in /proc/net/tcp*) of the TCP sockets in LISTEN
 * state that a process of the browser holds open.
 *
 * @return list<string>
 */
function listeningTcpSockets(string $profile): array
{
    $sockets = [];
    foreach (processesUsing($profile) as $pid) {
        foreach (glob("/proc/{$pid}/fd/*") ?: [] as $descriptor) {
            $target = @readlink($descriptor);
            if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/', $target, $match) === 1) {
                $sockets[$match[1]] = true;
            }
        }
    }
    $listening = [];
    foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $table) {
        foreach (array_slice(file($table) ?: [], 1) as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            // st 0A is LISTEN; the ninth field after the slot is the inode.
            if (($fields[3] ?? '') === '0A' && isset($sockets[$fields[9] ?? ''])) {
                $listening[] = $fields[1];
            }
        }
    }

    return $listening;
}
