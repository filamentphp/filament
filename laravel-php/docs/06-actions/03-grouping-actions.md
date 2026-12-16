---
title: Grouping actions
---

## Introduction

Use `ActionGroup` to display several actions in a dropdown. Give the group a unique key and pass its actions to `actions()`:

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

You may nest groups inside other groups. The group key prefixes each action's key, such as `tools.help`.

Actions and groups read the surrounding form state. Configure columns, spacing, slots, state paths, relationships and state update hooks on the surrounding layout. Use `subject()` on the group to share a [subject](../forms/subjects) with its actions.

## Displaying a group of buttons

Use `buttonGroup()` to display adjacent buttons instead of a dropdown. Each action keeps its own trigger:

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

## Customizing the group trigger style

By default, the dropdown opens from an icon button with a vertical ellipsis. Use `button()`, `link()` or `trigger()` to [change the trigger](overview#choosing-a-trigger-style).

Actions inside a dropdown always use `DropdownItem`. To customize an item, pass a callback to the action's `trigger()` method.

### Choosing trigger settings

| Trigger | Settings |
| --- | --- |
| `Button` | `size()`, `outlined()`, `hiddenLabel()`, `iconSize()`, `iconPosition()`, `labeledFrom()`, `tooltip()`, `badge()`, `badgeColor()` |
| `Link` | `size()`, `hiddenLabel()`, `iconSize()`, `iconPosition()`, `tooltip()`, `badge()`, `badgeColor()` |
| `IconButton` | `size()`, `iconSize()`, `tooltip()`, `badge()`, `badgeColor()` |
| `Badge` | `size()`, `iconSize()`, `iconPosition()`, `tooltip()` |
| `DropdownItem` | `iconSize()`, `tooltip()`, `badge()`, `badgeColor()` |

Use `labeledFrom('md')` to show the label from the medium breakpoint, or `hiddenLabel()` to hide it at every width. The label remains the button's accessible name.

`badge()` on an action selects the badge trigger. On a button, `badge('New')` adds a badge beside the label. Use `badgeColor()` to set its color.

## Setting the placement of the dropdown

Pass a `Dropdown` to `dropdown()` or use a callback to customize the current dropdown. Use `placement()` to choose a side and alignment, or `autoPlacement()` to choose the side with more room:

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

## Adding dividers between actions

Use `dropdown(false)` on a nested group to display its actions between dividers instead of in a submenu.

## Setting the width of the dropdown

Pass a `Width` to `width()` on the dropdown. `offset()` sets the gap from the trigger in pixels, and `maxHeight()` accepts a CSS length such as `20rem`.

Use `extraAttributes()` on the group to add HTML attributes to the trigger or on the dropdown to add them to the menu. These settings also apply to nested dropdowns.

<DynamicSetting language="php" methods="placement() width() size() outlined() hiddenLabel() iconSize() iconPosition() labeledFrom() badge() badgeColor() tooltip() openUrlInNewTab()" expressions="browser" />
