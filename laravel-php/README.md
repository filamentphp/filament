# Filament for Laravel PHP

This is the experimental Inertia-based Laravel PHP implementation of Filament, alongside Laravel Rust, Laravel Go, and the shared React frontend in `ui/`. The Livewire-based implementation is in `packages/`. Nothing here is published, and no compatibility policy is implied.

## Starting development

The development baseline is PHP 8.4, Composer 2.8+, Laravel 13, Node.js from the repository's `.node-version`, and Inertia 3. Composer and npm lockfiles pin the working dependencies. PHP needs curl, DOM/XML, mbstring, and PDO SQLite in addition to Laravel's standard extensions.

From the repository root in an Amp orb:

```bash
.agents/toolchain laravel-php
.agents/demo prepare laravel-php
.agents/demo start laravel-php
bin/check laravel-php
```

`laravel-php` selects `laravel-php/demo`; `php` selects the Livewire-based demo. The `laravel-rust` and `laravel-go` demos can run alongside it. Set `FILAMENT_ORB_DEMOS=laravel-php` to select this demo on orb wake, or include it in a comma-separated list. Fresh orb setup prepares its dependencies without starting it.

Outside an orb, with the prerequisites installed:

```bash
composer --working-dir=laravel-php/filament install
composer --working-dir=laravel-php/demo install
cp laravel-php/demo/.env.example laravel-php/demo/.env # First setup only
php laravel-php/demo/artisan key:generate
touch laravel-php/demo/database/database.sqlite
npm --prefix laravel-php/demo ci
npm --prefix laravel-php/demo run build
php laravel-php/demo/artisan serve
```

For frontend hot reload, run `npm run dev` in `laravel-php/demo` alongside the Laravel server. The Filament Vite plugin copies and watches `../../ui`; the demo does not fork the frontend or need a published npm package. Restart an orb demo with `.agents/demo restart laravel-php` after changing assets. Application CSS loads through the Blade root, never a React import.

## Working in the package

- `filament/` contains `filament/laravel` (`Filament`), an auto-discovered service provider and an HTTP test harness. The demo depends on it through Composer's local path repository.
- `demo/` contains a minimal Laravel application, a development landing page and an `/admin` panel; `/up` is Laravel's health endpoint. Session-backed examples need no authentication. The Projects editor stores a session-owned project, its tasks and an optional brief in SQLite. Clearing the brief's summary deletes it unless its application policy locks deletion. It is not a production starter.
- `../ui/` owns frontend components, themes, the page resolver, and the wire contract. The demo uses the same Inertia, React, UI SDK, Vite Plus, TypeScript and Tailwind dependency baseline as the other Inertia-based Filament demos.
- `bin/check laravel-php` installs locked dependencies, validates and audits Composer manifests, runs package and demo HTTP tests, runs PHPStan, and type-checks, lints and builds the frontend. Native persistence tests currently use SQLite; other database engines have not been verified.
- Format PHP with `composer --working-dir=laravel-php/filament cs` and `composer --working-dir=laravel-php/demo cs`; format the frontend with `npm --prefix laravel-php/demo run check:fix`. CI applies formatting after merge, as it does for Laravel Rust and Laravel Go.

The demo starts from `laravel/laravel` v13.11.0's entry points and configuration. It omits the welcome screen, user model, auth scaffolding, default migrations, queue tooling, and unused application configuration. It adds Inertia middleware, the shared UI build pipeline and project/task migrations. Run `php artisan migrate` in the demo before opening Projects.

## Keeping the scope experimental

`filament/laravel` and its `Filament` namespace are development names and can change before publishing. This package uses a separate Composer installation from the Livewire-based implementation; coexistence in one application is not supported by this experimental implementation. PHP 8.4 / Laravel 13 is a development baseline, not a released support matrix.

Panels, pages, theme selection and presentation schemas are implemented using Laravel routes, middleware, the application container and the shared Inertia frontend. See [panels](docs/02-panels/01-overview.md), [pages](docs/02-panels/02-pages.md), [themes](docs/02-panels/03-themes.md) and [schemas](docs/03-schemas/01-overview.md) for supported usage. Built-in Section and Text components and custom components share keys, visibility and request callbacks.

Forms, text inputs and selects support array fills/submissions, native Laravel validation, callbacks, live hooks, dynamic sections, partial rendering and component server methods. See [forms](docs/04-forms/01-overview.md), [text inputs](docs/04-forms/02-text-input.md), [selects](docs/04-forms/03-select.md) and [live updates](docs/04-forms/05-live-updates.md). The Settings and Publishing demos save to the visitor's session. Selects support fixed, callback and expression options, disabled options, multiple selection, local filtering and server search with validated chosen values. Package tests discover every shared HTTP conformance case and validate responses against the shared JSON Schema.

Browser [expressions](docs/03-schemas/02-expressions.md) use `Filament\Expression` to evaluate the same rules on the server and locally as the user types, including custom component props. Compare values with `is()` or `isNot()` and combine boolean expressions with immutable `and()` and `or()` chains. The settings demo shows a phone field when the support email is blank, without a live request.

Nested [repeaters](docs/04-forms/04-repeater.md) support data-only item lists, add/delete/duplicate/reorder, scoped callbacks, validation and processing limits. The Teams demo saves nested teams and members to the visitor's session. Passive [model binding](docs/04-forms/06-model-binding.md) supplies native object context without implicit writes. Opt-in [Eloquent persistence](docs/04-forms/07-persistence.md) infers attributes from submitted fields and saves owned has-one/has-many relationships configured on schema components, with authorization, one native transaction and after-commit continuation. Relationship repeaters automatically preserve separate `_record` selectors and disable duplication. Belongs-to, many-to-many and automatic Select relationship integration remain outside the implemented baseline. Publishing names and release support remain future decisions.

This covers the current implemented Laravel Rust and Laravel Go capability baseline, with native PHP APIs rather than identical method signatures. It does not implement the whole [specification](../specification/README.md): resources, tables, actions and notifications remain outside this baseline. The whole-implementation performance gate remains open; passing conformance and native tests does not establish production capacity or release readiness.
