# Running checks locally

Run commands from the repository root in Bash. Use the Node.js version in [`.node-version`](.node-version) and npm. For browser tests on a fresh Linux machine, install Chromium's system libraries with `npx playwright install --with-deps chromium` after installing the root npm dependencies.

## Classic (`packages/`)

Use PHP 8.4 and Composer 2 for local development. After cloning or updating dependencies:

```bash
composer install
bin/patch-pest-browser
npm ci --ignore-scripts
npx playwright install chromium
npm run build
node tests/js/build-renderers.js
```

Run `composer test` for SQLite (parallel and serial tests) and PHPStan. Run `npm run test:js` for JavaScript. To run a single test file:

```bash
vendor/bin/pest tests/src/Forms/Components/FileUploadTest.php
```

Browser tests use built assets. After editing JavaScript or CSS, rebuild with `npm run build` and `node tests/js/build-renderers.js`. Run `composer cs` to format the code.

For another database, run both groups, for example `composer test:mysql` and `composer test:serial:mysql`. `composer test:all-databases` requires SQLite, MySQL, MariaDB, PostgreSQL and SQL Server. Check the `phpunit.*.xml` files for connection settings. Use disposable test databases.

## Laravel PHP, Laravel Rust, Laravel Go and the shared UI

Choose the directory you changed. The `bin/check` commands use Python 3.11+ and SQLite by default. Each backend checks its package, and the UI check runs the shared browser tests and validates the generated schema. None of them reads a demo. `bin/check demo laravel-php`, `bin/check demo laravel-rust` and `bin/check demo laravel-go` check each demo application separately, with the same `--install` and `--db` options. They also need Node.js and npm.

| Directory | Additional prerequisites | First run or lockfile change |
| --- | --- | --- |
| `laravel-php` | PHP 8.4, Composer 2, SQLite | `bin/check laravel-php --install` |
| `laravel-rust` | [Rust toolchain](laravel-rust/rust-toolchain.toml), cargo-deny (see [version](.agents/toolchain)) | `bin/check laravel-rust --install` |
| `laravel-go` | [Go toolchain](laravel-go/filament/go.mod), C compiler for the race detector | `bin/check laravel-go --install` |
| `ui` | Chromium (installed by the command) | `bin/check ui --install` |

Omit `--install` on subsequent runs. Use `bin/check --help` for options. To reproduce a failed step, run the command printed after `==>` in the directory shown. For a shorter feedback loop, run just the affected tests:

```bash
composer --working-dir=laravel-php/filament test -- --filter=ConformanceTest
(cd laravel-rust/filament && cargo test --locked --all-features --test conformance)
(cd laravel-go/filament && go test -run TestEveryConformanceCasePasses)
node --test ui/tests/browser/uploads.test.mjs
```

Rust and Go also accept `--db mysql`, `--db mariadb` or `--db pgsql` to run just the tests. Create a database named `testing` on `127.0.0.1` and set `DB_PASSWORD`. Use `root` on port 3306 for MySQL or 3307 for MariaDB, or `postgres` on port 5432 for PostgreSQL.

See [shared conformance cases](conformance/README.md) for the HTTP fixtures, schema generation and Teams browser tests.

## Documentation

`bin/check docs` checks the guides under `laravel-*/docs` and `ui/docs` with Python alone. To compile examples without running the package tests, use `bin/check laravel-rust --examples-only`, for example. Add `--install` on a fresh checkout. See [checking examples](bin/docs/README.md#checking-examples) for individual files.
