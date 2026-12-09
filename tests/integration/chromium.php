<?php

declare(strict_types=1);

use Pam\Browser\Browser;

require dirname(__DIR__).'/bootstrap.php';

$browser = Browser::launch();
try {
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

    // A page decides how large Chrome's CDP messages are. One over the
    // transport limit (16 MiB) is dropped, and the connection keeps working.
    $logged = $page->evaluate('console.log("x".repeat(20 * 1024 * 1024)); "logged"');
    if ($logged !== 'logged' || $page->evaluate('6 * 7') !== 42) {
        throw new RuntimeException('The connection did not survive a CDP message over the byte limit.');
    }

    // Events larger than the event queue budget (8 MiB) reach listeners only.
    $baseline = memory_get_usage();
    $page->evaluate('for (let i = 0; i < 20; i++) console.log(String.fromCharCode(97 + i).repeat(10 * 1024 * 1024)); true');
    $retained = memory_get_usage() - $baseline;
    if ($retained > 16 * 1024 * 1024) {
        throw new RuntimeException(sprintf('%.1f MiB of console events stayed in memory.', $retained / 1048576));
    }

    // A fatal error skips destructors: the browser must not outlive PHP.
    $child = proc_open([PHP_BINARY, __DIR__.'/fatal-child.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) {
        throw new RuntimeException('Could not start the fatal error child.');
    }
    $profile = trim((string) fgets($pipes[1]));
    $childOutput = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $childExit = proc_close($child);
    if ($profile === '' || $childExit === 0 || !str_contains((string) $childOutput, 'Allowed memory size')) {
        throw new RuntimeException('The child did not launch Chrome and die of a fatal error.');
    }
    clearstatcache();
    exec('pgrep -f '.escapeshellarg('--user-data-dir='.$profile), $running);
    if ($running !== [] || is_dir($profile)) {
        $left = is_dir($profile) ? array_slice(scandir($profile) ?: [], 2) : [];
        exec('pkill -f '.escapeshellarg('--user-data-dir='.$profile));
        throw new RuntimeException(sprintf(
            'After the fatal error: %d Chrome process(es) still use %s, which still holds %s.',
            count($running),
            $profile,
            implode(', ', $left) ?: 'nothing',
        ));
    }

    fwrite(STDOUT, sprintf(
        "PAM Browser connected to %s, created target %s, evaluated JavaScript, delivered a PHP binding, survived a 20 MiB CDP message, kept %.1f MiB after 200 MiB of console events and closed Chrome after a fatal error.\n",
        $product,
        $page->targetId,
        $retained / 1048576,
    ));
} finally {
    $browser->close();
}
