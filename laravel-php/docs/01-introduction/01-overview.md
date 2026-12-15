---
title: Overview
---

## Introduction

Filament for Laravel PHP lets you build admin panels for [Laravel](https://laravel.com) applications. You describe each page in PHP, as a tree of components such as sections, forms and fields, and Filament renders it with React through [Inertia](https://inertiajs.com):

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;

Panel::make('admin')
    ->pages([
        Page::make('settings')
            ->title('Settings')
            ->schema([
                Form::make('settings')
                    ->schema([
                        TextInput::make('site_name')
                            ->required(),
                    ]),
            ]),
    ])
    ->register();
```

> [!WARNING]
> The Inertia-based implementation of Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees.

To set up Filament, visit the [installation guide](02-installation.md), then build your first page with the [quickstart](03-quickstart.md).

## Panels and pages

A [panel](../02-panels/01-overview.md) is a set of pages under one path, such as `/admin`, with its own navigation and [theme](../02-panels/03-themes.md). Each [page](../02-panels/02-pages.md) has a title and a schema: the components that make up its content.

## Schemas

A [schema](../03-schemas/01-overview.md) is a list of components. Layout components, such as [sections](../03-schemas/02-sections.md), hold other components, and content components, such as [text](../03-schemas/03-primes.md), show something. You can build your own [custom components](../03-schemas/04-custom-components.md) with a React component and a PHP class.

## Forms

A [form](../04-forms/01-overview.md) holds fields, such as a [text input](../04-forms/02-text-input.md), a [select](../04-forms/03-select.md) or a [repeater](../04-forms/04-repeater.md). It loads values, validates them and passes them to your submit handler. Fields can follow each other's values with [expressions](../03-schemas/05-expressions.md) or [live updates](../04-forms/05-live-updates.md). You may also build [custom fields](../04-forms/06-custom-fields.md).

## Infolists

An [infolist](../05-infolists/01-overview.md) displays read-only values. Add `TextEntry::make()` for a single value or a [repeatable entry](../05-infolists/02-repeatable-entry.md) for a collection. Use entries directly in a page's schema or to [preview form values](../05-infolists/01-overview.md#showing-entries-alongside-fields) without adding fields to the submission.

## Actions

An [action](../06-actions/01-overview.md) is a button or link in a schema. It can run a server callback, ask for confirmation or open a [modal](../06-actions/02-modals.md) that collects input.

## Checking the setup at startup

When you register a panel, Filament checks its configuration and reports any problems before adding routes. The [panels documentation](../02-panels/01-overview.md#checking-the-panels-setup) explains what it checks.

## Writing the frontend

Filament's React components are the `@filament-hq/ui` package. The [UI documentation](../../../ui/docs/01-overview.md) covers that package, the props each component receives, and how to write the React half of a custom component.
