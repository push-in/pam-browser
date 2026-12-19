<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-browser: A typed Chrome DevTools Protocol client for PHP on PAM. No Node.js, no Puppeteer.">
</picture>

**Drive Chrome and Chromium from typed PHP, straight over the DevTools Protocol.**<br>
PAM supervises the browser process and speaks CDP over the browser's own pipe, which no other process can reach. Node.js, npm, Puppeteer and Playwright are never installed.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-browser?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-browser)
[![Latest release](https://img.shields.io/github/v/release/push-in/pam-browser?label=release&color=e3a008)](https://github.com/push-in/pam-browser/releases/latest)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![License](https://img.shields.io/github/license/push-in/pam-browser?color=1f6feb)](LICENSE)

[Documentation](https://pamphp.com/packages/browser/) · [Install](#install) · [Quick example](#quick-example) · [What it covers](#what-it-covers) · [Docs](#docs) · [Issues](https://github.com/push-in/pam-browser/issues)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

Create a PAM project and add the browser client:

```sh
pam init my-app --template raw
cd my-app
pam composer require pushinbr/pam-browser
```

Install Chrome or Chromium separately on the host. PAM Browser supervises that external process and speaks CDP directly; no Node.js or browser-automation wrapper is installed. New to PAM? Start with the [PAM introduction](https://pamphp.com/introduction/).

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Quick example

Launch Chromium, evaluate JavaScript in a page and receive data back in PHP through a binding. Save it as `browser.php` and run `pam browser.php`.

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Pam\Browser\Browser;

$browser = Browser::launch();
try {
    $product = $browser->version()['product'] ?? 'unknown';

    $page = $browser->newPage('data:text/html,<title>PAM Browser</title>');
    echo $page->evaluate('document.title'), "\n"; // PAM Browser

    $page->exposeBinding('fromPage', static function (mixed $payload): void {
        var_dump($payload); // ['bridge' => 'ready']
    });
    $page->evaluate('globalThis.fromPage(JSON.stringify({bridge: "ready"}))');
    $page->pump(1.0);

    printf("Connected to %s, target %s\n", $product, $page->targetId);
} finally {
    $browser->close();
}
```

Adapted from [`tests/integration/chromium.php`](tests/integration/chromium.php), the live Chromium gate. `Browser::launch()` accepts `Pam\Browser\Chromium\LaunchOptions` (executable, user data directory for a persistent profile, headless, timeout, extra arguments, and the [debugging port](#cdp-pipe) only when a tool must attach from outside).

<a id="platform-support"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Platform support

| Platform | Support | Notes |
| --- | --- | --- |
| PAM runtime host | Chrome or Chromium installed | Found on `PATH` (`google-chrome-stable`, `google-chrome`, `chromium`, `chromium-browser`, `chrome`), or set `PAM_CHROME_PATH` / `LaunchOptions::executable` |
| PHP | 8.5+ | From `composer.json`. `BrowserProcess` and its CDP pipe also run on stock PHP; `WebSocketTransport::connect()` without a connector needs the PAM runtime |

<a id="what-it-covers"></a>
## <picture><img src=".github/assets/icons/browser.svg" width="22" height="22" alt=""></picture> What it covers

| Layer | Classes |
| --- | --- |
| Protocol codec and event routing | `Protocol\Command`, `Protocol\Response`, `Protocol\Event`, `Connection` (`command`, `on`, `waitForEvent`, `pump`) |
| CDP transports | `Transport\PipeTransport` (the browser's pipe, the default), `Transport\WebSocketTransport` and `WebSocket\FrameCodec` (a debugging port; no third-party WebSocket dependency) |
| Supervised Chrome/Chromium lifecycle | `Chromium\BrowserProcess`, `Chromium\LaunchOptions`, `Chromium\ExecutableLocator`, persistent profiles |
| Browser and pages | `Browser` (`launch`, `version`, `newPage`, `createTarget`, `close`), `Page` (`navigate`, `evaluate`, `waitForFunction`, `exposeBinding`, `addScriptOnNewDocument`, `captureScreenshot`, `setUserAgent`, `authenticate`, `serveDocument`, `captureDocument`) |

The browser itself remains an external Chrome/Chromium process. JavaScript may be evaluated inside a page, while the application API and orchestration remain strictly typed PHP. PAM Browser is the browser boundary used by [PAM WhatsApp Web](https://github.com/push-in/pam-whatsapp-web).

<a id="limits"></a>
### Message size and memory

The pages you open decide how large Chrome's CDP messages get: a `console.log()` of a long string, a big request body, a full-page screenshot. PAM Browser keeps them from taking the PHP process down:

- **Message limit.** `PipeTransport` and `WebSocketTransport::connect()` take `maxPayloadBytes` (16 MiB by default); for a browser you launch, `new LaunchOptions(maxMessageBytes: …)` sets it, for example to receive full-page screenshots or PDFs of tall pages. A message over it is discarded as it arrives, without being buffered, and `receive()` throws `Exception\MessageTooLarge` once; the connection stays usable. The limit is also lowered while PHP's `memory_limit` has no room to decode a message that large (about 3 bytes per message byte), so a big message ends in `MessageTooLarge` instead of a fatal "Allowed memory size exhausted" error.
- **What `Connection` does with it.** A command whose response was dropped throws `MessageTooLarge` (its `commandId()`, `bytes`, `limit` and first bytes in `prefix`); a dropped event reaches no listener and is skipped.
- **Event queue.** `waitForEvent()` also finds events that arrived before it was called, from a queue limited to 256 events per method and to `Connection::DEFAULT_MAX_QUEUED_EVENT_BYTES` (8 MiB) of decoded events; the oldest go first. An event larger than the budget still reaches the listeners. `new Connection($transport, maxQueuedEventBytes: 0)` keeps no events, for clients that only use listeners.
- **Unpaired surrogates.** A JavaScript string may hold half of a UTF-16 surrogate pair (`'a\uD800b'`). Chrome sends it as the JSON escape `\ud800`, which PHP's `json_decode()` refuses. PAM Browser decodes it as U+FFFD, the replacement character: `$page->evaluate("'a\\uD800b'")` returns `"a\u{FFFD}b"`, and console events and binding payloads get the same. A page that logs such strings no longer fails the calls of other tabs on the same connection.
- **Framing errors** (a masked server frame, an unknown opcode, a broken fragment sequence) close a WebSocket connection: later calls throw instead of repeating the same error. On the pipe, a message ends at its NUL byte, and a browser that closes the pipe closes the transport.

<a id="cdp-pipe"></a>
### The CDP pipe

`Browser::launch()` starts Chrome with `--remote-debugging-pipe`: the browser reads CDP from its file descriptor 3 and writes to its descriptor 4, two pipes that only the PHP process that launched it holds. No port is opened and no `DevToolsActivePort` file is written. The live gate checks that no process of the browser listens on TCP. In the PAM runtime the pipes are non-blocking PAM streams; on stock PHP, `BrowserProcess` drives them with `stream_select()` (`Transport\NativePipeStream`), so tools that launch Chrome outside PAM, such as PAM Crawl Browser, get the pipe too (`composer test:integration:php` checks it).

A debugging port has no authentication and is open to the whole host: any local account, or a process that shares the loopback (a sidecar in the same pod), can find it and drive the browser as your application's user, opening `file://` pages, saving downloads and reading the cookies of the sites it is logged into. `new LaunchOptions(remoteDebuggingPort: true)` still opens one on 127.0.0.1, for tools that must attach from outside; use it only on a host that runs nothing else. Extra `arguments` cannot choose the transport: `--remote-debugging-*` switches are refused.

<a id="launch-failures"></a>
### When Chrome does not start

A browser that exits, or closes its pipe, before CDP is up makes `Browser::launch()` throw `BrowserException` with how it ended (`exit code 1`, or `terminated by signal 6 (SIGABRT)`) and the end of what it wrote to stderr: the last 20 lines or 2 KiB, whichever is shorter, without terminal control sequences. The same tail comes with a launch timeout. Chrome's stderr goes to a private temporary file (mode 0600, unlinked on Linux and macOS as soon as it is open, closed by `close()`), never to a pipe that could fill up and block the browser. Treat the message as a log line, not as something to show to end users: a crashing browser can print the URL it was loading.

Chrome starts with `--log-level=3`, which keeps only fatal errors such as the sandbox's. At Chrome's own level, a page can make it log an ERROR line per failed TLS handshake, in a loop, into a file that lives as long as the browser (hundreds of KB in a few seconds, measured by the live gate). If you pass your own `--log-level` or `--enable-logging`, PAM Browser leaves the level to you. When a launch fails without a word on stderr, the message suggests `--log-level=0`, which brings back errors such as a missing display. With `--enable-logging=stderr`, Chrome's whole log goes into that temporary file and grows for the whole session: in a long-running process, write it elsewhere with `--log-file=...`.

**`FATAL: setuid_sandbox_host.cc` / `No usable sandbox`.** Chrome's sandbox needs unprivileged user namespaces or its SUID helper (`chrome-sandbox`, owned by root, mode 4755). Containers, root accounts and Ubuntu 24.04 (which can block user namespaces for binaries without an AppArmor profile) often have neither, and Chrome aborts before CDP. The exception says so. Enable one of them, or pass `--no-sandbox`:

```php
Browser::launch(new LaunchOptions(arguments: ['--no-sandbox']));
```

PAM Browser never turns the sandbox off on its own: without it, a compromised renderer runs with your application's rights, so keep `--no-sandbox` for pages you trust or for a container that is itself the boundary.

<a id="verification"></a>
## <picture><img src=".github/assets/icons/flask.svg" width="22" height="22" alt=""></picture> Verification

```sh
pam composer analyse           # PHPStan level 9
pam composer test              # PHPUnit
pam composer test:integration  # live Chromium gate: pam tests/integration/chromium.php
```

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [PAM introduction](https://pamphp.com/introduction/)
- [Packages overview](https://pamphp.com/packages/overview/)
- [Changelog](CHANGELOG.md)
- [Report an issue](https://github.com/push-in/pam-browser/issues)

<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-browser/issues)</sub>

<p align="center"><sub><a href="LICENSE">Apache License 2.0</a> · Made in Brazil by Pushin</sub></p>
