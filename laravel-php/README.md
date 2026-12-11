# Filament for Laravel PHP

Filament for Laravel PHP builds admin panels with Laravel, Inertia and React. This implementation is experimental and unpublished, with no compatibility guarantees.

## Starting development

The development baseline is PHP 8.4, Composer 2.8+, Laravel 13, Node.js from the repository's `.node-version`, and Inertia 3. Composer and npm lockfiles pin the working dependencies. PHP needs curl, DOM/XML, mbstring, and PDO SQLite in addition to Laravel's standard extensions.

From the repository root in an Amp orb:

```bash
.agents/toolchain laravel-php
.agents/demo prepare laravel-php
.agents/demo start laravel-php
bin/check laravel-php
```

`laravel-php` selects `laravel-php/demo`. Set `FILAMENT_ORB_DEMOS=laravel-php` to start this demo on orb wake, or include it in a comma-separated list of demos. Fresh orb setup prepares its dependencies without starting it.

Outside an orb, with the prerequisites installed:

```bash
composer --working-dir=laravel-php/filament install
composer --working-dir=laravel-php/demo install
cp laravel-php/demo/.env.example laravel-php/demo/.env # First setup only
php laravel-php/demo/artisan key:generate
touch laravel-php/demo/database/database.sqlite
php laravel-php/demo/artisan migrate
npm --prefix laravel-php/demo ci
npm --prefix laravel-php/demo run build
php laravel-php/demo/artisan serve
```

For frontend hot reload, run `npm run dev` in `laravel-php/demo` alongside the Laravel server. The Filament Vite plugin copies and watches `../../ui`; the demo does not fork the frontend or need a published npm package. Restart an orb demo with `.agents/demo restart laravel-php` after changing assets. Application CSS loads through the Blade root, never a React import.

## Working in the package

- `filament/` contains the `filament/laravel` Composer package, its auto-discovered service provider and HTTP tests. The demo uses it through a local path repository.
- `demo/` contains a Laravel application with an `/admin` panel and examples that need no login. Projects, tasks and optional briefs are stored in SQLite and scoped to the visitor's session. Clearing a brief's summary deletes it unless the demo's policy prevents deletion. The demo is not a production starter.
- `../ui/` contains the shared React components, themes, page resolver and frontend contract.
- `bin/check laravel-php` installs locked dependencies, validates and audits Composer manifests, runs package and demo HTTP tests, runs PHPStan, and type-checks, lints and builds the frontend. Native persistence tests currently use SQLite; other database engines have not been verified.
- Format PHP with `composer --working-dir=laravel-php/filament cs` and `composer --working-dir=laravel-php/demo cs`; format the frontend with `npm --prefix laravel-php/demo run check:fix`.

The demo does not include authentication scaffolding. Add your application's authentication and authorization before using these examples with real data.

## Keeping the scope experimental

`filament/laravel` and its `Filament` namespace are development names and can change before publishing. Keep this package's Composer installation separate from the repository root. PHP 8.4 / Laravel 13 is a development baseline, not a released support matrix.

Resources, tables, actions, notifications, belongs-to and many-to-many persistence, and automatic Select relationship integration are not implemented. Passing tests does not establish production capacity or release readiness.

## Exploring the documentation

- [Panels](docs/02-panels/01-overview.md), [pages](docs/02-panels/02-pages.md) and [themes](docs/02-panels/03-themes.md) cover routing, access control and styling.
- [Schemas](docs/03-schemas/01-overview.md) cover layouts, Section headers and footers, text and custom components. [Expressions](docs/03-schemas/02-expressions.md) update settings in the browser without a request.
- [Forms](docs/04-forms/01-overview.md), [text inputs](docs/04-forms/02-text-input.md) and [selects](docs/04-forms/03-select.md) cover filling, validation and submission. [Live updates](docs/04-forms/05-live-updates.md) run server callbacks and hooks as fields change.
- [Repeaters](docs/04-forms/04-repeater.md) cover nested item lists, dynamic item fields, duplication and ordering.
- [Subjects](docs/04-forms/06-subjects.md) supply PHP objects to callbacks without saving them. [Eloquent persistence](docs/04-forms/07-persistence.md) loads and saves attributes and owned has-one/has-many relationships, including related row ordering.
