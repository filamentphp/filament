---
name: capturing-php-screenshots
description: Creates and regenerates Filament PHP documentation screenshots using the docs demo app and screenshot schema. Use when adding screenshot examples, changing screenshot definitions, or capturing images under docs-assets/screenshots/.
---

# Capturing Filament Screenshots

Screenshots are in `docs-assets/screenshots/`. All paths below are relative to the repository root unless stated otherwise.

## Adding examples

Add component examples to the appropriate Livewire component in `docs-assets/app/app/Livewire/` (e.g., `Schemas/Layout/SectionSchema.php`). Give each example a unique `->id()` for the selector:

```php
Group::make()
    ->id('myComponent')
    ->extraAttributes(['class' => 'p-16 max-w-2xl'])
    ->schema([
        // Your component here
    ]),
```

Use natural, realistic content, not test-like examples.

Add screenshot definitions to `docs-assets/screenshots/schema.js`:

```js
'schemas/layout/my-component/simple': {
    url: 'schemas/layout/section',
    selector: '#myComponent',
    viewport: { width: 1920, height: 640, deviceScaleFactor: 3 },
},
```

## Building assets

If you changed CSS or JS, build twice: `npm run build` from the repository root compiles the packages, then `npm run build` from `docs-assets/app` bundles them into the docs app. Skipping the second build captures stale styles. Then run `php artisan filament:assets` from `docs-assets/app` to publish the compiled JS and panel CSS that its pages load. If you changed the Livewire demo or Blade views, also run `php artisan optimize:clear` from `docs-assets/app`.

## Preparing the app

Run `php artisan migrate:fresh --seed && php artisan storage:link` from `docs-assets/app`. This resets the docs app's database, so never point it at real data. Seeding also copies the file upload demos' sample images to the `public` disk.

## Generating screenshots

Run from `docs-assets/screenshots`:

```bash
export PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true
export PUPPETEER_EXECUTABLE_PATH=$(which chromium)
node script.js --parallel "tables/*" # Add =N to --parallel for a specific worker count
```

Prefer `--parallel`. It starts its own servers on ports 8001+, each restoring a freshly seeded database before every page load, because many demos change data when they mount. Entries with the `configure` option, which writes `docs-assets/app/app/Providers/Filament/configure.php`, run serially afterwards. Add `--force` to replace images that changed by less than 0.1% of pixels; otherwise they're kept.

For serial capture, start the docs app on port 8000 (the script expects `http://127.0.0.1:8000`), then run `node script.js "schemas/layout/my-component/*"`. In Amp orbs, use a supervised service, started from the repository root:

```bash
amp orb service start filament-docs --cwd "$PWD/docs-assets/app" --port 8000 --command 'php artisan serve --host=0.0.0.0 --port=8000'
```

In serial mode, a demo that truncates tables can make later entries 404 until you reseed.

Entries that share a URL, viewport and theme are captured from one page load. Give an entry a `before` callback if it needs its own page load, such as when its demo changes state on render. Animations, transitions and the caret are disabled during capture.

## Using screenshots in docs

Screenshots are generated in `images/light/` and `images/dark/` under `docs-assets/screenshots/`. Inspect the generated images in both themes before using them.

```mdx
<AutoScreenshot name="schemas/layout/my-component/simple" alt="Description" />
```
