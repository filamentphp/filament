---
title: Quickstart
---

## Introduction

Once you've [installed Filament](02-installation.md), you can replace the empty dashboard with a settings page. You'll build a form that loads the site name and support email, validates changes and saves them. This example assumes your application already lets users sign in.

## Building the settings page

In `app/Providers/FilamentServiceProvider.php`, replace the panel registration in `boot()` with the following code. Put the `use` statements at the top of the file.

> [!WARNING]
> This example lets every signed-in user change the same site settings. If only administrators should have access, [add authorization middleware](../02-panels/01-overview.md#protecting-a-panel) before using it in your application.

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\Facades\Cache;

Panel::make('admin')
    ->middleware(['auth'])
    ->pages([
        Page::make('settings')
            ->title('Settings')
            ->schema([
                Form::make('settings')
                    ->fillUsing(static fn (): array => Cache::get('site.settings', []))
                    ->schema([
                        TextInput::make('site_name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('support_email')
                            ->email(),
                    ])
                    ->submitUsing(static function (array $data): void {
                        Cache::forever('site.settings', $data);
                    }),
            ]),
    ])
    ->register();
```

The panel's `pages()` method replaces the default dashboard. Each [page](../02-panels/02-pages.md) has a [schema](../03-schemas/01-overview.md), the list of components that make up its content. Here the page contains one form, and the form's own schema contains two text inputs.

## Loading and saving the settings

Sign in and visit `/admin/settings`. The form calls `fillUsing()` to load the settings. Each field's name matches a key in the returned array. The first time you visit, the cache is empty, so both inputs are blank.

Try submitting without a site name. Filament shows the validation error under the field and skips `submitUsing()`. Enter a name, leave the optional email blank and submit again. This time `submitUsing()` receives the validated array, including `null` for `support_email`. The form calls `fillUsing()` again to show the saved values.

The cache keeps the example short. Cache entries can be evicted or cleared. Use durable storage for settings you cannot afford to lose.

## Continuing with Filament

- Add more [fields](../04-forms/01-overview.md) or group them in [sections](../03-schemas/02-sections.md).
- Make fields follow each other's values with [expressions](../03-schemas/05-expressions.md).
- Load and save records with [Eloquent persistence](../04-forms/08-persistence.md).
