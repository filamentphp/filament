---
title: Overview
---

## Introduction

A schema is the list of components inside a page or another component. Laravel PHP currently provides `Section` and `Text`, and supports custom components through the same base class:

```php
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;

Section::make('Welcome')
    ->description('Everything you need to run the site.')
    ->schema([
        Text::make('Choose a page from the navigation to get started.'),
    ]);
```

Sections accept `heading()` and nullable `description()` settings; an empty description is sent as `null`. Text accepts `content()`. Content is plain text and is escaped by React, not rendered as HTML.

## Resolving settings from the request

Content, headings, descriptions, visibility and child schemas may use callbacks. Each callback receives one `Context` containing the current native Laravel request:

```php
use Filament\Laravel\Context;
use Filament\Laravel\Schema\Text;

Text::make(static fn (Context $context): string => $context->request->user()->name);
```

Protect this example's panel with authentication middleware. Callbacks run when the page renders, not when the panel registers, and their resolved values are not cached between requests. There is no form state or browser expression support yet.

## Addressing components

Use `key()` to give a component an identity. Keys nest, but components without a key add nothing to their children's keys:

```php
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;

Section::make('Settings')
    ->key('settings')
    ->schema([
        Text::make('Site configuration')->key('summary'),
    ]);
```

The text's absolute key is `settings.summary`. Duplicate absolute keys are rejected. Keys identify components; they do not select application records or establish relationships.

## Hiding components

Use `hidden(true)` or `visible(false)` to hide a component, or pass a callback to either method. A hidden component keeps its place in the schema but sends no props or children. Its content and child-schema callbacks are not evaluated.

```php
use Filament\Laravel\Context;
use Filament\Laravel\Schema\Section;

Section::make('Administration')
    ->visible(static fn (Context $context): bool => $context->request->user()->can('access-admin'));
```

Your application must still authorize any data it loads. A visibility setting is not a general authorization policy.

## Resolving child schemas

The same `schema()` method accepts an array or a callback that builds a component's children from the current request. The last call replaces the previous configuration, including when you switch between arrays and callbacks:

```php
use Filament\Laravel\Context;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;

Section::make('Account')
    ->schema(static fn (Context $context): array => [
        Text::make($context->request->user()->name),
    ]);
```

Duplicate keys in a dynamic schema fail the request. Callbacks should only read data; this presentation API does not provide a submission or write lifecycle.

## Building custom components

Extend `Component`, return the frontend type from `getType()`, and return its props from `getProps()`. Filament owns the key, visibility and child schema for built-in and custom components alike:

```php
use Filament\Laravel\Context;
use Filament\Laravel\Schema\Component;

class StatusCard extends Component
{
    public function getType(): string
    {
        return 'status-card';
    }

    public function getProps(Context $context): array
    {
        return ['status' => 'Ready'];
    }
}
```

Resolve your component through Laravel's container, for example `app(StatusCard::class)->key('status')`, then add it to a schema. Register its React renderer through the [shared frontend component registry](../../../ui/docs/02-pages-and-schemas.md). Custom server methods and fields are not implemented in Laravel PHP yet.
