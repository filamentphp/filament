---
title: Pages
---

## Introduction

A page is served at its panel's path followed by its slug, such as `/admin/settings`. Add pages to a panel with [`pages()`](overview).

Use `content()` to compose a page from [schema components](../schemas/overview):

```php
use Filament\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Page::make('dashboard')
    ->content([
        Section::make('Welcome')
            ->description('Everything you need to run the site.')
            ->schema([
                Text::make('Choose a page from the navigation to get started.'),
            ]),
    ]);
```

Filament renders pages registered through `pages()` with `filament/Page`, so you don't need to write a React page.

To [set the layout](../schemas/layouts#grid-system), pass a `Schema` to `content()` instead of an array, such as `Schema::make()->columns(2)->components([...])`.

## Using a simple page

Use `SimplePage` to fill the screen without the panel navigation or page header. Add it alongside other pages in `pages()`:

```php
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\SimpleHeader;
use Filament\SimplePage;
use Filament\Width;

Panel::make('admin')
    ->pages([
        Page::make('dashboard'),
        SimplePage::make('welcome')
            ->content([
                Center::make()
                    ->maxWidth(Width::Medium)
                    ->schema([
                        SimpleHeader::make('Welcome to your workspace'),
                    ]),
            ]),
    ])
    ->register();
```

Simple pages use the same middleware, access checks, forms and actions as other pages. To link to a simple page from the panel navigation, call `registerNavigation()` on it.

The title sets the browser title. Instead of `heading()` and `subheading()`, use a [simple header](../schemas/layouts#adding-a-simple-header) and its child schema to place the heading and subheading.

You may also extend `SimplePage` and override `getContent()` just as you would on `Page`. Register [authentication pages](authentication) through `login()` and the other authentication methods instead of `pages()`.

## Submitting a form directly

Use `submitDirectly()` on a form to send its fields only when the user submits it. Filament validates the fields, applies their transformations and calls `submitUsing()` before redirecting to the same page with its query string:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;

Page::make('project-preferences')
    ->content([
        Form::make('preferences')
            ->submitDirectly()
            ->schema([
                TextInput::make('project_name')
                    ->required(),
            ])
            ->submitUsing(static function (array $data): void {
                session()->put('project_name', $data['project_name']);
            }),
    ]);
```

You may place multiple direct and ordinary forms on the same page. If validation fails, Filament returns the errors without flashing the directly submitted values to the session.

By default, Inertia sends only the first error per field after the redirect. To [show every validation message](../forms/validation#showing-every-validation-message) on a direct form, enable `showAllValidationMessages()` on the field and set `protected $withAllErrors = true;` in your `HandleInertiaRequests` middleware.

Only page forms support direct submission. Use ordinary forms in mounted surfaces such as modals.

Direct forms don't support live updates, component methods or submit action arguments. Use fixed options for selects. Use an ordinary form for model persistence, components with uploads and fields with item schemas, such as repeaters.

## Defining a page class

To define a page in its own class, extend `Page` and override its getters:

```php
namespace App\Filament\Pages;

use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

class Settings extends Page
{
    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function getContent(): Schema
    {
        return Schema::make()
            ->components([
                Section::make('Workspace')
                    ->schema([
                        Text::make('Configure your workspace.'),
                    ]),
            ]);
    }
}
```

Register the class name in `pages()`, alongside any page instances:

```php
use App\Filament\Pages\Settings;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->pages([
        Settings::class,
        Page::make('help'),
    ])
    ->register();
```

Filament resolves page classes through Laravel's container. You may also pass `Settings::make()` with fluent setters.

Registration reads the slug and content to add routes and check component keys, so keep them independent of the current request. Use [component callbacks](../forms/overview#field-callbacks) for content and visibility that depend on the request.

## Customizing the page title

The title shows in the browser tab, and is the default heading and [navigation label](navigation#customizing-the-page-navigation-label). It defaults to the slug as a headline, so `site-settings` becomes "Site Settings". To change it, use `title()`:

```php
use Filament\Page;

Page::make('settings')
    ->title('Site settings');
```

## Customizing the page URL

The slug is the first argument of `make()`. A page class defaults to its class name in kebab case, so `SiteSettings` becomes `site-settings`. To change it, override `getSlug()`:

```php
use Filament\Page;

class Settings extends Page
{
    public function getSlug(): string
    {
        return 'site-settings';
    }
}
```

## Customizing the page heading

On pages with a panel header, the heading defaults to the title. To change it, use `heading()`:

```php
use Filament\Page;

Page::make('dashboard')
    ->heading('Welcome back');
```

### Adding a page subheading

To add text below the heading, use `subheading()`:

```php
use Filament\Page;

Page::make('dashboard')
    ->subheading('Here is what changed since your last visit.');
```
