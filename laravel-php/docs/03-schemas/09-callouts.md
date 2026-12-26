---
title: Callouts
---

## Introduction

Use a callout to highlight information next to the content it concerns:

```php
use Filament\Schemas\Components\Callout;

Callout::make('Scheduled maintenance')
    ->description('Save your work before the update starts at 10 PM.')
    ->info();
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). You can replace the heading with `heading()` or omit it with `Callout::make()`.

<DynamicSetting language="php" methods="make() heading() description()" expressions="browser" />

## Using status variants

Use `info()`, `success()`, `warning()` or `danger()` to set a default color, icon and screen reader label. You can also pass the status name to `status()`.

To keep the status but remove the background tint, use `color(null)`:

```php
use Filament\Schemas\Components\Callout;

Callout::make('Storage almost full')
    ->warning()
    ->color(null);
```

<DynamicSetting language="php" methods="status()" expressions="browser" />

## Customizing the color and icon

Use `color()` to set the background and `icon()` to replace the default icon. The icon uses the status color or, without a status, the callout color. You can override it with `iconColor()` and set `iconSize()` to `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```php
use Filament\Color;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Schemas\Components\Callout;

Callout::make('Press ? to see all keyboard shortcuts')
    ->color(Color::Indigo)
    ->icon(Heroicon::OutlinedLightBulb)
    ->iconColor(Color::Primary)
    ->iconSize(IconSize::Medium);
```

<DynamicSetting language="php" methods="color() icon() iconColor() iconSize()" expressions="browser" />

## Adding footer and control actions

Use `actions()` or `footerActions()` to add [actions](../actions/overview) below the text. Use `controlActions()` to add actions in the top corner. Each call appends actions to the ones already registered:

```php
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Heroicon;
use Filament\Schemas\Components\Callout;

Callout::make('Your trial ends tomorrow')
    ->warning()
    ->actions([
        Action::make('comparePlans')
            ->url('/plans'),
    ])
    ->footerActionsAlignment(Alignment::End)
    ->controlActions([
        Action::make('help')
            ->icon(Heroicon::QuestionMarkCircle)
            ->iconButton()
            ->url('/help/billing'),
    ]);
```

Footer actions default to small links aligned to the start. Control actions default to small buttons. Both use the same authorization checks as any other action.

You can include closures in the action lists to return an action or a list of actions for the current request.

<DynamicSetting language="php" methods="footerActionsAlignment()" expressions="server" />

## Adding custom footer and control content

Use `footer()` or `controls()` to replace the corresponding actions with text, components or a `Schema` with its own alignment:

```php
use Filament\Actions\Action;
use Filament\Schema;
use Filament\Schemas\Components\Callout;

Callout::make('Backup complete')
    ->success()
    ->footer(Schema::between([
        'Saved at 10:30 AM',
        Action::make('viewBackups')
            ->url('/admin/backups'),
    ]))
    ->controls('2 GB');
```

Each slot adds `footer` or `controls` to child keys and state paths. Give sibling callouts with slots distinct keys. Use `footer(null)` or `controls(null)` to remove a slot.

<DynamicSetting language="php" methods="footer() controls()" expressions="none" />

## Announcing dynamically revealed callouts

Status variants don't make static instructions a live region. When an action reveals feedback, use `role="status"` to announce it politely, or `role="alert"` for an urgent message:

```php
use Filament\Schemas\Components\Callout;

Callout::make('Changes saved')
    ->success()
    ->extraAttributes(['role' => 'status']);
```
