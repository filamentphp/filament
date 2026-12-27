# AGENTS.md

This repository holds two implementations of Filament.

**Filament Classic** is the full-stack UI framework for Laravel built with Livewire in `packages/`. It provides admin panels, forms, tables, notifications, actions, infolists, and widgets as composable packages. The [Classic](#classic) section below applies only to it.

**Filament Neo** is the internal name for the unreleased, experimental Inertia + React implementations in `laravel-php/`, `laravel-rust/`, and `laravel-go/`, which share the frontend in `ui/`. User-facing documentation and package-source comments call it Filament, or Filament for Laravel PHP, Laravel Rust or Laravel Go when naming an implementation. Neo is only for internal tooling, CI and agent guidance, and unqualified language names mean the languages themselves. Classic's public API, capabilities and docs are Neo's baseline: features land in Laravel PHP first, then Laravel Rust and Laravel Go. Neo has no compatibility guarantees and doesn't use Classic's Livewire, Alpine or deprecation conventions. It isn't production-ready: the whole-Neo performance gate is still open, and passing the shared conformance suite doesn't change that. `specification/` describes intended capabilities, not what is implemented. Each Neo subtree has its own `AGENTS.md`.

## Task-specific Skills

Load the relevant skill before doing its work. If your agent cannot load skills, read the linked `SKILL.md` directly.

- **Classic tests**: [testing-php](.agents/skills/testing-php/SKILL.md) when planning verification, adding or changing tests, running tests, or validating asynchronous JavaScript changes.
- **Classic docs**: [writing-php-docs](.agents/skills/writing-php-docs/SKILL.md) when adding, editing, or reviewing developer documentation, and [capturing-php-screenshots](.agents/skills/capturing-php-screenshots/SKILL.md) for documentation screenshots.
- **Classic APIs**: [designing-php-apis](.agents/skills/designing-php-apis/SKILL.md) when adding or renaming public APIs, or planning deprecations.
- **Neo features and APIs**: [designing-neo-apis](.agents/skills/designing-neo-apis/SKILL.md) when building, porting or reviewing a Neo feature.
- **Neo docs**: [writing-neo-docs](.agents/skills/writing-neo-docs/SKILL.md) for any change to Neo's public API, behaviour or documentation.
- **Neo security**: [reviewing-neo-security](.agents/skills/reviewing-neo-security/SKILL.md) when asked for a security review.
- **Neo specification**: [maintaining-the-specification](.agents/skills/maintaining-the-specification/SKILL.md) when editing `specification/`.

## Demos in Amp Orbs

Orbs have four demos, each with its own portal: Classic (`../repos/demo`, selector `php`) and Neo for Laravel PHP (`laravel-php/demo`), Laravel Rust (`laravel-rust/demo`), and Laravel Go (`laravel-go/demo`). Neo selectors match their directory names. All use SQLite. Only the demos in `FILAMENT_ORB_DEMOS` (default `php`) start on wake.

Classic and Neo share the PHP/Composer installer, `.agents/toolchain laravel-php`. Their dependency installs, checks, and demos stay separate.

```bash
.agents/demo prepare laravel-php                         # Prepare the Neo Laravel PHP demo
.agents/demo start laravel-php laravel-rust laravel-go   # Start demos and print their portal URLs
.agents/demo restart laravel-rust                        # Rebuild and restart a Neo demo after code or asset changes
.agents/demo stop laravel-php laravel-rust laravel-go    # Stop demos
```

`.agents/demo start storybook` runs the Storybook of Neo's shared components in `ui/storybook` with its own portal.

Do not run `amp orb services ensure`; it starts every demo. Restarting the Classic demo doesn't rebuild assets: run `npm run build` in this repository, then `php artisan filament:assets && npm run build` in `../repos/demo`, then `.agents/demo restart php`.

## Naming Conventions

These apply to all PHP in the repository, including Neo.


- **Never use abbreviated variable names.** Use `$exception`, `$component`, `$response`, `$configuration`, `$record`, and `$livewire`, not `$e`, `$comp`, `$res`, `$cfg`, `$rec`, or `$lw`. Universally understood abbreviations like `$id` and `$url` are allowed.
- Use backticks for code references in Pest test names, with `()` for methods: `` it('can use `aspectRatio()` to force image cropping') ``.
- Use backticks for code references in comments: `` // Uses `evaluate()` to resolve the `Closure` ``.

## Classic

### Testing and Documentation Requirements

**Introduce new tests only for actual frontend or backend behavior changes, including bug fixes.** Do not introduce new tests for styling-only changes, behavior-preserving refactors, documentation, or other non-behavior changes. Verify those changes using existing tests and, for styling, visual inspection. Retain regression tests that cover supported behavior missed by existing tests and fail without the fix, even when the fix restores intended behavior. For frontend behavior changes, add browser tests using Pest Browser. Load `testing-php` before planning or performing verification.

**Update documentation for developer-facing features and changes to supported usage** in the owning page under `docs/` or `packages/{package}/docs/`. Automatic styling, layout, interaction changes, fixes restoring intended behavior, and implementation details need documentation only when they change how developers configure, use, extend, or integrate Filament, or introduce consequential compatibility or accessibility limitations. A change visible to end users alone does not require documentation.

### Development Commands

Run from the repository root:

```bash
composer test              # Run all tests (SQLite, the serial group and PHPStan)
composer test:sqlite       # Run tests with SQLite
composer test:phpstan      # Run PHPStan static analysis
composer cs                # Run all code style fixes (Rector + Pint + Prettier)

npm run build              # Build all JS and CSS
npm run build-demo         # Build, then publish to ../demo and the docs app (expects ../demo and a checkout named ../filament)

vendor/bin/pest tests/src/Forms/Components/FileUploadTest.php
```

Database-specific commands and startup instructions are in `testing-php`. The demo uses SQLite.

### Coding Patterns

#### Fluent API

Components use `make()` and fluent chainable methods. Nullable properties have nullable setters so they can be undone. Properties and setters share a name; getters use `get` and `evaluate()` for `Closure` support:

```php
protected string | Closure | null $placeholder = null;

public function placeholder(string | Closure | null $placeholder): static
{
    $this->placeholder = $placeholder;

    return $this;
}

public function getPlaceholder(): ?string
{
    return $this->evaluate($this->placeholder);
}
```

#### Boolean Methods

Boolean properties use an `is`/`has`/`should`/`can` prefix (`are` for plurals), default to the behavior's default (usually `false`, or `null` to inherit), and support `Closure`. Setters use the verb form, default their argument to `true`, and accept `false` to undo. Getters cast to `bool`, or return `?bool` uncast when `null` means inherit:

```php
protected bool | Closure $isDisabled = false;

public function disabled(bool | Closure $condition = true): static
{
    $this->isDisabled = $condition;

    return $this;
}

public function isDisabled(): bool
{
    return (bool) $this->evaluate($this->isDisabled);
}
```

#### Other PHP Conventions

- In new code, use `static fn` when the closure doesn't use `$this`.
- Use `app()` instead of `new` to allow users to bind custom implementations.
- Do not use `final` or `readonly` classes; users need to extend Filament classes.
- Traits in `Concerns/` use `Can*` for capabilities, `Has*` for properties, `InteractsWith*` for integrations and `BelongsTo*` for ownership. Interfaces belong in `Contracts/`.
- Add PHPDoc only for type information beyond native PHP types, `@deprecated`, and `@internal` on public methods that aren't public API ("Never call or override this method. It is not part of the public API and may change in minor and patch releases.").
- Keep old public methods used in docs and deprecate them as `designing-php-apis` describes.

### JavaScript

#### Organization

Use `components/` for eager and lazy Alpine factories, `stores/` for Alpine stores, `utilities/` for shared helpers and composition, and `components/<feature>/` for feature-private internals. Register eager components in `index.js`. A lazy component needs an entry in `bin/build.js` and `AlpineComponent::make()` in its package's service provider. Keep side-effect modules, Alpine plugins and public JS classes beside `index.js`. Use kebab-case filenames and explicit `.js` extensions on relative JavaScript imports. Follow the owning package's frontend naming convention; check registration and markup usage before renaming existing names.

#### Lifecycle Cleanup

- Alpine components and directives must release resources they own in `destroy()` or `cleanup()`, including listeners on surviving ancestors or global objects, observers, animation loops, and third-party instances. Retain the same callback reference when adding and removing listeners. Listeners attached only to removed subtree elements do not need separate cleanup.
- Guard asynchronous initialization and callbacks when they could create surviving resources or cause observable stale behavior after destruction. After asynchronous work, verify the owner and target are still current; saved document positions alone do not establish identity. Verify third-party completion, failure, cancellation, and teardown contracts against their implementation when necessary, and use their real teardown API.
- Balance processing-start/finish signals exactly once per operation, including failure, cancellation, and destruction. For batches, restore busy/editable state only after every task settles; preserve the original state.
- Do not add cleanup solely for short-lived timers; cancel or guard them when their callback could still cause stale behavior after destruction.

### CSS Hook Classes

**Never use Tailwind classes directly in Blade views.** Put them in CSS files using `@apply`:

```css
.fi-fo-field {
    @apply grid gap-y-2;
}
```

Use the `fi-` prefix with package codes (`fi-fo-` forms, `fi-ta-` tables, `fi-ac-` actions, etc.). Shared support components and the panel layout use `fi-` and the component name (`fi-btn`, `fi-sidebar`). Hook abbreviations include `btn`, `col`, `ctn`, and `wrp`.

### Repository Map

Core packages: **support** → **schemas** → **forms**, **infolists**, **tables**, **actions**, **notifications**, **widgets** → **panels**.

Other packages include query-builder, upgrade, spatie-laravel-media-library-plugin, spatie-laravel-settings-plugin, spatie-laravel-tags-plugin, spatie-laravel-google-fonts-plugin, and spark-billing-provider.

- **Resources**: `packages/panels/src/Resources/` (Eloquent CRUD interfaces)
- **Pages**: `packages/panels/src/Pages/` (Livewire page components)
- **Schema components**: `packages/schemas/src/Components/`
- **Actions**: `packages/actions/src/` (modal-based operations)
- **Panel configuration**: `packages/panels/src/Panel.php`
- **Tests**: `tests/src/{Forms,Tables,Actions,Panels}/`
- **Docs**: `docs/` and `packages/{package}/docs/`
- **Views**: `packages/{package}/resources/views/`
- **CSS**: `packages/{package}/resources/css/`
- **Translations**: `packages/{package}/resources/lang/{locale}/`
