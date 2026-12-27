---
title: Quickstart
---

## Introduction

This guide builds a settings page with a form that loads the site's name and support email, validates changes and saves them. It assumes you've [installed Filament](installation) and that your application already lets users sign in.

## Building the settings page

Create `app/Filament/Pages/Settings.php`. In `configureContent()`, add the settings form to the page's [schema](../schemas/overview):

```php
namespace App\Filament\Pages;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Schema;
use Illuminate\Support\Facades\Cache;

class Settings extends Page
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema
            ->components([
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
            ]);
    }
}
```

The form's `fillUsing()` loads the saved settings, and `submitUsing()` saves the validated values. Each field's name matches a key in those values. Use durable storage for settings you can't afford to lose from the cache.

## Registering the settings page

Replace the panel in your `FilamentServiceProvider` with this one. `pages()` replaces the default dashboard, and the `auth` middleware requires users to sign in:

```php
use App\Filament\Pages\Settings;
use Filament\Panel;

Panel::make('admin')
    ->middleware(['auth'])
    ->pages([Settings::class])
    ->register();
```

> [!WARNING]
> Every signed-in user can change these settings. To limit them to administrators, [check the user's permissions](../security/authorizing-users).

## Trying the form

Sign in and visit `/admin/settings`. Submit the form without a site name, and Filament shows an error under the field without saving. Enter a name and submit again. Filament saves the settings, with `null` for an empty support email, and loads them back into the form.

## Next steps

- Add more [fields](../forms/overview#adding-fields), or group them in [sections](../schemas/sections).
- Make fields follow each other's values with [expressions](../schemas/expressions).
- Load and save Eloquent records with [persistence](../forms/persistence).
