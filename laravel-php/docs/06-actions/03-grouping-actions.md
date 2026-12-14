---
title: Grouping actions
---

## Introduction

Use a keyed `ActionGroup` to show several actions together in a dropdown:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\ActionGroup;

ActionGroup::make('tools')
    ->label('Team tools')
    ->schema([
        Action::make('help')
            ->url('/help'),
        Action::make('home')
            ->url('/'),
    ]);
```

## Grouping and styling actions

Use a keyed `ActionGroup` for a dropdown, or call `buttonGroup()` to display the actions together. Its `schema()` can contain only actions and other action groups. The group key becomes part of each child's address, not its state path.

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\ActionGroup;

ActionGroup::make('tools')
    ->label('Team tools')
    ->buttonGroup()
    ->schema([
        Action::make('help')
            ->outlined()
            ->size('sm')
            ->icon(Heroicon::ArrowRight)
            ->iconPosition('after')
            ->labeledFrom('md')
            ->badge('New')
            ->tooltip('View team help')
            ->url('/help')
            ->openUrlInNewTab(),
        Action::make('home')
            ->url('/'),
    ]);
```

`size()` and `labeledFrom()` accept `sm`, `md` or `lg`. Keep a meaningful label when showing just an icon below a breakpoint. Use `keyBindings(['ctrl+i'])` for shortcuts and `extraAttributes(['data-testid' => 'invite'])` for additional attributes. The frontend filters attributes; don't rely on arbitrary HTML being applied. Groups also accept `label()`, `icon()`, `color()`, `hidden()` and `disabled()`.

<DynamicSetting language="php" methods="outlined() badge() tooltip()" expressions="browser" />

Use `postToUrl()` for same-origin POST navigation instead of a GET link. Provide a `csrf-token` meta tag in your root view for Laravel's CSRF check. Authorize the destination route independently.
