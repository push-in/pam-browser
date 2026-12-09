<?php

declare(strict_types=1);

// Run with stock PHP (no PAM runtime): BrowserProcess speaks CDP over the
// pipe there too, through NativePipeStream, and opens no debugging port.

use Pam\Browser\Chromium\BrowserProcess;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Connection;
use Pam\Browser\Transport\NativePipeStream;

require dirname(__DIR__).'/bootstrap.php';

if (class_exists(\Pam\Stream\Streams::class)) {
    throw new RuntimeException('This gate is for stock PHP; under PAM, run tests/integration/chromium.php.');
}

$process = BrowserProcess::launch(new LaunchOptions(maxMessageBytes: 64 * 1024 * 1024));
$profile = $process->userDataDirectory;
try {
    $transport = $process->pipeTransport() ?? throw new RuntimeException('No CDP pipe.');
    $stream = (new ReflectionProperty($transport, 'stream'))->getValue($transport);
    if (!$stream instanceof NativePipeStream) {
        throw new RuntimeException('Stock PHP did not get the native pipe stream.');
    }
    if ($process->webSocketUrl !== null || is_file($profile.'/DevToolsActivePort')) {
        throw new RuntimeException('The browser exposed a debugging port.');
    }
    $connection = new Connection($transport);
    $product = $connection->command('Browser.getVersion')['product'] ?? null;
    $target = $connection->command('Target.createTarget', ['url' => 'about:blank'])['targetId'] ?? null;
    $session = $connection->command('Target.attachToTarget', ['targetId' => $target, 'flatten' => true])['sessionId'] ?? null;
    if (!is_string($product) || !is_string($session)) {
        throw new RuntimeException('Browser.getVersion or Target.attachToTarget failed over the pipe.');
    }
    $value = $connection->command('Runtime.evaluate', [
        'expression' => '"z".repeat(20 * 1024 * 1024).length',
        'returnByValue' => true,
    ], $session)['result']['value'] ?? null;
    $big = $connection->command('Runtime.evaluate', [
        'expression' => '"z".repeat(20 * 1024 * 1024)',
        'returnByValue' => true,
    ], $session)['result']['value'] ?? null;
    if ($value !== 20 * 1024 * 1024 || !is_string($big) || strlen($big) !== $value) {
        throw new RuntimeException('A 20 MiB result did not arrive whole over the native pipe.');
    }
} finally {
    $process->close();
}

clearstatcache();
if (is_dir($profile)) {
    throw new RuntimeException('The temporary profile outlived close().');
}

fwrite(STDOUT, sprintf("PAM Browser drove %s over its CDP pipe on stock PHP %s (no debugging port) and received a 20 MiB message.\n", $product, PHP_VERSION));
