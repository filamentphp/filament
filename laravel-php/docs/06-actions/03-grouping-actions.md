---
title: Grouping actions
---

## Introduction

Use a keyed `ActionGroup` to show several actions together in a dropdown:

```php
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

ActionGroup::make('tools')
    ->label('Team tools')
    ->actions([
        Action::make('help')
            ->url('/help'),
        Action::make('home')
            ->url('/'),
    ]);
```

## Grouping and styling actions

Use a keyed `ActionGroup` for a dropdown, or call `buttonGroup()` to display the actions together. Its `actions()` can contain only actions and other action groups. The group key becomes part of each child's address, not its state path.

```php
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Size;

ActionGroup::make('tools')
    ->label('Team tools')
    ->buttonGroup()
    ->actions([
        Action::make('help')
            ->outlined()
            ->size(Size::Small)
            ->icon(Heroicon::ArrowRight)
            ->iconPosition(IconPosition::After)
            ->labeledFrom('md')
            ->badge('New')
            ->badgeColor('success')
            ->tooltip('View team help')
            ->url('/help', shouldOpenInNewTab: true),
        Action::make('home')
            ->url('/'),
    ]);
```

`size()` takes a `Filament\Size` case from `ExtraSmall` to `ExtraLarge`. `iconSize()` takes `IconSize::Small`, `Medium` or `Large`, and `iconPosition()` places the icon `Before` or `After` the label. `labeledFrom()` shows the label from a breakpoint, `'sm'` to `'2xl'`, and `hiddenLabel()` hides it at every width. Either way the label stays the button's accessible name, so keep it meaningful. `badgeColor()` colors the badge, which accepts numbers as well as text. Use `keyBindings(['ctrl+i'])` for shortcuts and `extraAttributes(['data-testid' => 'invite'])` for additional attributes. The frontend filters attributes; don't rely on arbitrary HTML being applied. Groups also accept `label()`, `icon()`, `color()`, `hidden()` and `disabled()`.

<DynamicSetting language="php" methods="size() outlined() hiddenLabel() iconSize() iconPosition() labeledFrom() badge() badgeColor() tooltip() openUrlInNewTab()" expressions="browser" />

Use `postToUrl()` for same-origin POST navigation instead of a GET link. Provide a `csrf-token` meta tag in your root view for Laravel's CSRF check. Authorize the destination route independently.
