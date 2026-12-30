---
title: Empty states
---

## Introduction

Use an empty state to explain why there's no content to show and what the user can do next. An empty state requires a heading and may have a description, an [icon](#adding-an-icon-to-the-empty-state) and a [footer](#inserting-actions-and-other-components-in-the-footer-of-an-empty-state):

```php
use Filament\Schemas\Components\EmptyState;

EmptyState::make('No projects yet')
    ->description('Create your first project to start organizing tasks.');
```

You can replace the heading using `heading()`. The heading and description accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="php" methods="make() heading() description()" expressions="browser" />

## Adding an icon to the empty state

Use `icon()` to display an icon above the heading. The icon uses the primary color by default. You can change its color using `iconColor()` and set `iconSize()` to `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```php
use Filament\Color;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Schemas\Components\EmptyState;

EmptyState::make('No projects yet')
    ->icon(Heroicon::OutlinedFolderOpen)
    ->iconColor(Color::Indigo)
    ->iconSize(IconSize::Medium);
```

<DynamicSetting language="php" methods="icon() iconColor() iconSize()" expressions="browser" />

## Inserting actions and other components in the footer of an empty state

An empty state accepts child components only in its footer. Pass [actions](../actions/overview), text or other components to `footer()`, or pass a `Schema` to control their layout:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Schemas\Components\EmptyState;

EmptyState::make('No projects yet')
    ->footer([
        Action::make('createProject')
            ->icon(Heroicon::Plus)
            ->url('/admin/projects/create'),
    ]);
```

Actions in the footer use the same authorization checks as other actions. Use `footer(null)` to remove the footer.

The footer adds a level to the keys and state paths of its fields, so a field named `note` has the state path `footer.note`. Give empty states distinct keys when they share a parent.

<DynamicSetting language="php" methods="footer()" expressions="none" />

## Making the empty state compact

Use `compact()` to reduce the padding and place the icon beside the text:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\EmptyState;

EmptyState::make('No files attached')
    ->icon(Heroicon::OutlinedPhoto)
    ->compact();
```

<DynamicSetting language="php" methods="compact()" expressions="browser" />

## Removing the empty state container

Use `contained(false)` to remove the background, border and shadow, for example when the empty state is inside a section:

```php
use Filament\Schemas\Components\EmptyState;

EmptyState::make('No recent activity')
    ->contained(false);
```

<DynamicSetting language="php" methods="contained()" expressions="browser" />

## Changing the heading level

The heading inherits the [schema's heading level](layouts#setting-the-starting-heading-level). Use `headingLevel()` to override it without changing the appearance:

```php
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\HeadingLevel;

EmptyState::make('No recent activity')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="headingLevel()" expressions="browser" />
