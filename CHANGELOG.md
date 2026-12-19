# Changelog

All notable changes to PAM Browser will be documented here.

## Unreleased

### Fixed

- A JavaScript string with an unpaired UTF-16 surrogate (`'x\uD800'`) no
  longer breaks the connection. Chrome sends it as the valid JSON escape
  `"\ud800"`, which PHP refuses (`JSON_ERROR_UTF16`), so `Connection` threw
  "Received malformed JSON from CDP." for the call in progress. Since the
  events of every tab share one connection, a page that logged such a string
  made the calls of other tabs fail (100 of 100 evaluate calls in a test).
  Responses, events and `exposeBinding()` payloads now decode each unpaired
  surrogate escape as U+FFFD: `$page->evaluate("'a\\uD800b'")` returns
  `"a\u{FFFD}b"`. The repair runs only when `json_decode()` fails with
  `JSON_ERROR_UTF16`; other malformed JSON still throws.

## 1.1.2 - 2026-12-10

### Fixed

- A browser that exits before exposing CDP says why. Its stderr, which went
  to `/dev/null`, now goes to a private temporary file (0600, unlinked as soon
  as it is open on Linux and macOS, closed with the process), and the
  `BrowserException` of a failed launch carries the last 20 lines or 2 KiB of
  it, whichever is shorter, without terminal control sequences. That covers
  "exited before exposing CDP", "closed its CDP pipe without exiting", an
  unanswered `Browser.getVersion` and the launch timeouts, on the pipe and on
  the debugging port.
- A browser that closes its pipe before PAM Browser sends its first request
  (it failed at once) gets the same report, instead of "Writing to the CDP
  pipe failed: the browser closed it."
- Chrome starts with `--log-level=3` (fatal errors only), unless
  `LaunchOptions::$arguments` sets `--log-level` or `--enable-logging`. At
  Chrome's default level, a page can make it write an ERROR line per failed
  TLS handshake in a loop (hundreds of KB in five seconds) into the stderr
  file, which lasts as long as the browser. Fatal errors, such as the
  sandbox's, still reach the exception. A failure with nothing on stderr
  suggests `--log-level=0`.
- A browser killed by a signal is reported as `terminated by signal 6
  (SIGABRT)` instead of `exit code -1`.
- When Chrome's sandbox cannot start (`setuid_sandbox_host`, `No usable
  sandbox`), the message explains that it needs unprivileged user namespaces
  or the SUID helper, and that `--no-sandbox` goes in `LaunchOptions::$arguments`
  where neither is available. PAM Browser does not turn the sandbox off by
  itself. This was the cause of PAM Crawl Browser's 26 failing tests, hidden
  behind "exit code -1". Thanks to @GhostmanBY, whose pull request #1 proposed
  keeping Chrome's output for diagnosis.

## 1.1.1 - 2026-12-10

### Fixed

- `WebSocketTransport` (the debugging port, `LaunchOptions::$remoteDebuggingPort`,
  or a remote endpoint) handles a failed Pong, a failed echo of the server's
  Close and a failed read the way 1.1.0 handles a failed `send()`: it closes
  the transport and throws `ProtocolException`, with the stream's error as the
  previous exception. A Pong written in part (the browser stopped reading and
  the write timed out) used to leave the transport open, and the next
  `send()` went out glued to the half frame. A failed read came out as a bare
  `RuntimeException`, which clients such as PAM Crawl Browser do not treat as
  a lost browser. The pipe transport already did this.
- A message over the byte limit passed to `WebSocketTransport::send()` throws
  `ProtocolException` without writing anything and leaves the connection
  usable. 1.1.0 closed the connection, although nothing had been written.

## 1.1.0 - 2026-12-09

### Security

- `Browser::launch()` speaks CDP over the browser's pipe
  (`--remote-debugging-pipe`, the new `Transport\PipeTransport`) instead of a
  debugging port on 127.0.0.1. The port had no authentication and is open to
  the whole host: any local account, or a process that shares the loopback (a
  sidecar in the same pod), could find it and drive the browser as the
  application's user, opening `file://` pages, saving downloads and reading the
  cookies and pages of the sites it was logged into, such as the persistent
  profiles of PAM Telegram Web and PAM WhatsApp Web. Only the PHP process that
  launched the browser holds the pipe. Code that uses `Browser` changes
  nothing.
- A PHP process killed outright (`SIGKILL`, the out-of-memory killer) no longer
  leaves Chrome running: the pipe closes with it, and Chrome quits on its own
  (measured: all of its processes gone 0.12 s after the kill; with the port,
  they kept running).

### Changed

- `LaunchOptions::$remoteDebuggingPort` (default `false`) opens the debugging
  port as before, for tools that must attach from outside. `BrowserProcess`
  follows it: without it, `BrowserProcess::$webSocketUrl` is `null` and
  `BrowserProcess::pipeTransport()` returns the transport, after the browser
  answered over it. Code that connected to `$webSocketUrl` itself passes
  `remoteDebuggingPort: true`.
- `LaunchOptions::$arguments` refuses `--remote-debugging-*` switches: they
  would open a port behind the default.
- On stock PHP, where `Pam\Stream` does not exist, `BrowserProcess` drives
  the pipe with `stream_select()` (the new `Transport\NativePipeStream`), so
  tools that launch Chrome outside the PAM runtime get the pipe as well.
- `LaunchOptions::$maxMessageBytes` (default 16 MiB, as before) sets the
  largest CDP message the launched browser's transport accepts, on the pipe
  and on the port. Before, a higher limit meant building your own
  `WebSocketTransport` from `$webSocketUrl`.
- `Exception\MessageTooLarge` speaks of a CDP message: both transports throw
  it, with the same 16 MiB default limit and `memory_limit` check.

### Fixed

- A `send()` that fails or times out halfway through a message closes the
  transport, on the pipe and on the WebSocket: part of the message could
  already be on the wire, and the next command would have been glued to it.
  The failure reaches the caller as a `ProtocolException` (still a
  `RuntimeException`, with the stream's error as the previous exception), so
  clients that treat it as a lost connection see it as one; later calls throw
  `ProtocolException` too. A failed read on the pipe closes it the same way.

### Upgrading

- `pushinbr/pam-crawl-browser` 0.1.5 and older read
  `BrowserProcess::$webSocketUrl`, which is now `null` by default, so this
  release conflicts with them: Composer keeps them on 1.0.4 until you update
  both (`composer update pushinbr/pam-browser pushinbr/pam-crawl-browser`).
  pam-crawl-browser 0.1.6 drives Chrome over the pipe.
- Code that launches with `BrowserProcess::launch()` and connects to
  `$webSocketUrl` itself has two options:
  - take the pipe: `$process->pipeTransport()` is a `Transport` the browser
    already answered on, ready for `new Connection($transport)` or your own
    CDP client;
  - or keep the port with `new LaunchOptions(remoteDebuggingPort: true)`, and
    accept that every local account can reach it.
- Code that passed `--remote-debugging-port` (or another
  `--remote-debugging-*` switch) in `LaunchOptions::$arguments` now gets a
  `BrowserException`; use `remoteDebuggingPort: true`.

## 1.0.4 - 2026-12-09

### Security

- A CDP message over the transport's byte limit no longer breaks the
  connection. Before, its frame was never consumed, so every later
  `receive()` threw the same error: any page that logged a long enough string
  disabled the client until it reconnected. The message is now discarded as it
  arrives, without being buffered, and `receive()` throws the new
  `Exception\MessageTooLarge` once; a fragmented message over the limit is
  discarded up to its final frame.
- The byte limit is lowered while `memory_limit` leaves no room to decode a
  message that large, so a page can no longer end the PHP process with a
  fatal out-of-memory error through a message just under the limit.
- `Connection` no longer keeps up to 256 events per method of any size for
  `waitForEvent()`: the queue now also has a memory budget
  (`Connection::DEFAULT_MAX_QUEUED_EVENT_BYTES`, 8 MiB, oldest events first),
  and an event larger than the budget only reaches the listeners. Before, 20
  `console.log()` calls of 10 MiB kept 200 MiB alive after they were handled.
  `new Connection($transport, maxQueuedEventBytes: 0)` keeps no events.
- A PHP fatal error (memory_limit, max_execution_time) no longer leaves Chrome
  running: destructors do not run after one, so `BrowserProcess` now also
  closes its browsers from a shutdown function, in the process that launched
  them (a forked child leaves its parent's browser alone).

### Fixed

- `close()` removes the temporary profile directory reliably. Chrome's helper
  processes can still write to it for a moment after the browser exits, and a
  single pass often left `Default/` behind in the system temporary directory.

### Changed

- `Connection::command()` throws `MessageTooLarge` when its own response was
  dropped, instead of waiting for its timeout; dropped events are skipped by
  `command()`, `pump()` and `waitForEvent()`.
- A WebSocket framing error closes the transport, so later calls report the
  closed connection instead of the same error.
- `FrameCodec::decodeHeader()` reads a frame header without its payload.

## 1.0.3 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 1.0.2 - 2026-12-02

- Correct the 1.0.0 changelog entry: it listed dialogs, downloads, PDFs,
  cookies, and browser contexts, which were never part of the public API.
  No code changes.

### Planned

Dialog handling, downloads, PDF printing, cookie management, and isolated
browser contexts are planned but not implemented yet.

## 1.0.1 - 2026-11-06

- Keep `close()` and the `Browser` destructor from throwing when the CDP
  connection is already gone, which caused a fatal error that hid the original
  failure and could leave the browser process running.

## 1.0.0 - 2026-08-24

- Add a typed PHP 8.5+ Chrome DevTools Protocol client for PAM.
- Add supervised Chrome and Chromium lifecycle management with persistent
  browser profiles.
- Add CDP targets, sessions, pages, JavaScript evaluation, bindings, network
  events, request interception, proxy authentication, and PNG screenshots.
- Add a PAM-native WebSocket transport without Node.js, Puppeteer, Playwright,
  or a third-party PHP WebSocket dependency.
- Avoid optional Ctype functions in PAM Embed and discard stale CDP endpoint
  markers before relaunching persistent Chromium profiles.
- Add PHPUnit, PHPStan level 9, protocol, lifecycle, and live Chromium gates.
