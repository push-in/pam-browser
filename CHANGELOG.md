# Changelog

All notable changes to PAM Browser will be documented here.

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
