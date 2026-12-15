---
title: Quickstart
---

## Introduction

This guide builds a settings page with a form that loads the site's name and support email, validates changes and saves them. It assumes you've [installed Filament](installation) and that your application already lets users sign in.

## Building the settings page

Replace the panel in your `FilamentServiceProvider` with one that has a settings page:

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
            ->content([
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

The `auth` middleware requires users to sign in. The panel's pages replace its default dashboard. The form's `fillUsing()` loads the saved settings, and `submitUsing()` saves the validated values. Each field's name matches a key in those values.

> [!WARNING]
> Every signed-in user can change these settings. To limit them to administrators, [check the user's permissions](../security/authorizing-users).

The cache keeps this example short, but it can lose entries. Use durable storage for settings you can't afford to lose.

## Trying the form

Sign in and visit `/admin/settings`. Submit the form without a site name, and Filament shows an error under the field without saving. Enter a name and submit again. Filament saves the settings, with `null` for an empty support email, and loads them back into the form.

## Next steps

- Add more [fields](../forms/overview#adding-fields), or group them in [sections](../schemas/sections).
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Load and save Eloquent records with [persistence](../forms/persistence).
