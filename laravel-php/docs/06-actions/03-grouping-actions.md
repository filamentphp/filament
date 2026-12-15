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
use Filament\Schemas\Components\Button;
use Filament\Size;

ActionGroup::make('tools')
    ->label('Team tools')
    ->buttonGroup()
    ->actions([
        Action::make('help')
            ->icon(Heroicon::ArrowRight)
            ->trigger(Button::make()
                ->outlined()
                ->size(Size::Small)
                ->iconPosition(IconPosition::After)
                ->labeledFrom('md')
                ->badge('New')
                ->badgeColor('success')
                ->tooltip('View team help'))
            ->url('/help', shouldOpenInNewTab: true),
        Action::make('home')
            ->url('/'),
    ]);
```

The trigger objects in `Filament\Schemas\Components` hold the settings that only change how an action is drawn. `Button` takes `size()`, `outlined()`, `hiddenLabel()`, `iconSize()`, `iconPosition()`, `labeledFrom()`, `tooltip()`, `badge()` and `badgeColor()`. `Link` takes the same except `outlined()` and `labeledFrom()`. `IconButton` takes `size()`, `iconSize()`, `tooltip()`, `badge()` and `badgeColor()`, `Badge` takes `size()`, `iconSize()`, `iconPosition()` and `tooltip()`, and `DropdownItem` takes `iconSize()`, `tooltip()`, `badge()` and `badgeColor()`.

`size()` takes a `Filament\Size` case from `ExtraSmall` to `ExtraLarge`. `iconSize()` takes `IconSize::Small`, `Medium` or `Large`, and `iconPosition()` places the icon `Before` or `After` the label. `labeledFrom()` shows the label from a breakpoint, `'sm'` to `'2xl'`, and `hiddenLabel()` hides it at every width. Either way the label stays the button's accessible name, so keep it meaningful. `badgeColor()` colors the badge, which accepts numbers as well as text. Use `keyBindings(['ctrl+i'])` on the action for shortcuts and `extraAttributes(['data-testid' => 'invite'])` for additional attributes. The frontend filters attributes; don't rely on arbitrary HTML being applied.

Actions in a group's dropdown are always drawn as dropdown items. `button()` or `link()` on such an action has no effect, and a `trigger()` callback receives its `DropdownItem`. In a `buttonGroup()`, actions keep their own triggers.

A group's own trigger is an `IconButton` with a vertical ellipsis by default. `button()`, `link()` or `trigger()` change it the same way as an action's. Groups also take `label()`, `icon()`, `color()`, `hidden()` and `disabled()`.

Configure the dropdown with a `Dropdown` object, or a callback that customizes the current one. Place it with `placement()`, using a side and optional alignment such as `'top-start'` or `'bottom-end'`, or let it choose the side with more room with `autoPlacement()`. `width()` takes a `Filament\Width` case, `offset()` the gap from the trigger in pixels and `maxHeight()` one CSS length such as `'20rem'`. `extraAttributes()` adds attributes to the menu.

```php
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Dropdown;
use Filament\Schemas\Components\IconButton;
use Filament\Width;

ActionGroup::make('more')
    ->trigger(IconButton::make()->tooltip('More actions'))
    ->dropdown(static fn (Dropdown $dropdown): Dropdown => $dropdown
        ->placement('bottom-end')
        ->width(Width::ExtraSmall))
    ->actions([
        Action::make('edit')
            ->url('/edit'),
        ActionGroup::make('share')
            ->dropdown(false)
            ->actions([
                Action::make('copy')
                    ->url('/copy'),
                Action::make('email')
                    ->url('/email'),
            ]),
    ]);
```

A nested group with `dropdown(false)` shows its actions in the parent menu as a section between dividers, instead of a submenu.

<DynamicSetting language="php" methods="placement() width() size() outlined() hiddenLabel() iconSize() iconPosition() labeledFrom() badge() badgeColor() tooltip() openUrlInNewTab()" expressions="browser" />

Use `postToUrl()` for same-origin POST navigation instead of a GET link. Provide a `csrf-token` meta tag in your root view for Laravel's CSRF check. Authorize the destination route independently.
