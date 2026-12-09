<?php

declare(strict_types=1);

// Started by chromium.php: launches Chrome, prints its profile directory and
// dies of a fatal error, which skips destructors.

use Pam\Browser\Browser;

require dirname(__DIR__).'/bootstrap.php';

$browser = Browser::launch();
fwrite(STDOUT, $browser->profileDirectory()."\n");
fflush(STDOUT);

ini_set('memory_limit', '64M');
$exhausted = str_repeat('x', 128 * 1024 * 1024);
