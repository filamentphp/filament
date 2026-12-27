---
name: testing-php
description: Writes and runs Filament PHP tests with Pest, Pest Browser, accessibility checks, and test databases. Use when planning verification, adding or changing tests, running tests, or validating asynchronous JavaScript changes in Filament PHP (`packages/`, `tests/`). Not for Neo (`laravel-php/`, `laravel-rust/`, `laravel-go/`, `ui/`).
---

# Testing Filament

## Choosing coverage

- Add tests only for frontend or backend behavior changes, including bug fixes. Verify styling-only changes, refactors and documentation with existing tests and, for styling, visual inspection.
- Keep a regression test when it covers supported behavior that existing tests miss and fails without the fix, even when the fix restores intended behavior. Prefer extending existing tests over adding duplicate coverage.
- Keep inexpensive non-browser coverage of supported configuration and rendering: setters, getters, `Closure` evaluation and successful rendering.
- Cover frontend behavior changes with Pest Browser tests using `visit()`.
- For asynchronous JavaScript changes, exercise out-of-order completion, failure or cancellation, and destruction with pending work, using the real integration where mocked callbacks would hide its contract. This validation doesn't need to become permanent tests.

## Organizing tests

- Put a test in the file for the component or feature that owns the behavior. When several components gain the same behavior independently, test each in its own file; test a base class only for behavior it implements.
- Keep each test to one behavior, and split scenarios only when combining them would obscure it or create order-dependent state.
- Read the file before inserting a test. Place it beside related coverage, in an existing `describe()` group where one fits, with common scenarios before edge cases. Don't default to the top of the file.
- Before adding a browser test, look for one with the same route and setup. Combine related assertions into one test on the same page; visit again only when the test needs a reset.

## Testing browser behavior

- Use native Pest Browser / Playwright interactions with semantic selectors or `data-testid` hooks. Don't inspect framework internals, replace component methods, simulate private lifecycle calls or wait on private markup such as NProgress. Use custom JavaScript only for public integration setup or facts native APIs can't express.
- Don't assert translated copy, CSS classes, inline styles, incidental HTML or computed styling unless that output is the behavior under test, and don't use them as readiness checks.
- Wait for observable readiness or outcomes, never fixed delays; server-rendered presence or an enabled state doesn't prove readiness. Perform each interaction once: no replaying actions inside polling assertions and no whole-test retries.
- If a test can't stay durable without coupling to the implementation, remove the assertion or scenario and its exclusive fixtures, and report the lost coverage. Don't force results, weaken outcomes or add test-only production APIs.
- Run behavior scenarios once, not once per theme, unless the theme changes the behavior.
- Run `assertNoAccessibilityIssues()` in light mode and on the page returned by `inDarkMode()`, for representative distinct states such as open popups, errors and disabled controls, not every interaction. Reuse existing coverage instead of repeating equivalent whole-document scans or setup. Report accessibility limitations caused by dependencies rather than suppressing them.

## Running tests

Run from the repository root:

```bash
composer test              # All tests (SQLite, the serial group and PHPStan)
composer test:sqlite       # SQLite
composer test:mysql        # MySQL
composer test:mariadb      # MariaDB
composer test:pgsql        # PostgreSQL
composer test:sqlsrv       # SQL Server
composer test:serial:mysql # The `serial` group (generator commands and JS renderer browser tests), which the commands above exclude (also :sqlite, :mariadb, :pgsql, :sqlsrv)
composer test:phpstan      # PHPStan

vendor/bin/pest tests/src/Forms/Components/FileUploadTest.php
vendor/bin/pest --filter="can use \`maxSize\(\)\` and fails validation"
```

Browser tests load the built `dist/` assets: after changing JS or CSS, run `npm run build` (or `npm run build:js` for JS-only changes) and `node tests/js/build-renderers.js`. `npm run test:js` runs the JavaScript unit tests.

In Amp orbs, only SQLite runs by default. Start another database with `.agents/database start mysql|mariadb|pgsql|sqlsrv` before its tests, and stop it with `.agents/database stop <database>` afterwards. Volumes persist across stops.
