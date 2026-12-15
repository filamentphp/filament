---
title: Grouping actions
---

## Introduction

Use `ActionGroup` to display several actions in a dropdown. Give the group a unique key and pass its actions to `actions()`:

```rust
use filament::actions::{Action, ActionGroup};

ActionGroup::new("tools")
    .label("Team tools")
    .actions([
        Action::new("help")
            .url("/help"),
        Action::new("home")
            .url("/"),
    ])
```

You may nest groups inside other groups. The group key prefixes each action's key, such as `tools.help`.

Use `color()` to set the group's trigger color and `without_color()` to restore the default.

Actions and groups read the surrounding form state. Configure columns, spacing, slots, state paths, relationships and state update hooks on the surrounding layout.

Set `subject()` on the group to share a [subject](../forms/subjects) with its actions. An action can override it with `subject()` or clear it with `without_subject()`.

Use `surface("details", Modal::new())` on the group to register a [named surface](../schemas/custom-components#owning-separately-mounted-content) for a custom renderer. Remove it with `without_surface("details")`.

## Displaying a group of buttons

Use `button_group(true)` to display adjacent buttons instead of a dropdown. Each action keeps its own trigger:

```rust
use filament::actions::{Action, ActionGroup, ActionGroupItem};
use filament::schemas::{Breakpoint, Button};
use filament::{Color, Heroicon, IconPosition, Size};

let help = Action::new("help")
    .icon(Heroicon::ArrowRight)
    .trigger(Button::new()
        .size(Size::Small)
        .outlined(true)
        .badge("New")
        .badge_color(Color::Success)
        .icon_position(IconPosition::After)
        .labeled_from(Breakpoint::Md)
        .tooltip("View team help"))
    .url("/help")
    .open_url_in_new_tab(true);

let more = ActionGroup::new("more")
    .actions([Action::new("home")
        .url("/")]);

ActionGroup::new("tools")
    .label("Team tools")
    .button_group(true)
    .actions([ActionGroupItem::from(help), more.into()])
```

For a mix of actions and groups, convert the first item using `ActionGroupItem::from()` and the others using `.into()`.

## Customizing the group trigger style

By default, the dropdown opens from an icon button with a vertical ellipsis. Use `button()`, `link()` or `trigger()` to [change the trigger](overview#choosing-a-trigger-style).

Actions inside a dropdown always use `DropdownItem`. To customize an item, pass a callback to the action's `trigger()` method.

### Choosing trigger settings

| Trigger | Settings |
| --- | --- |
| `Button` | `size()`, `outlined()`, `hidden_label()`, `icon_size()`, `icon_position()`, `labeled_from()`, `tooltip()`, `badge()`, `badge_color()` |
| `Link` | `size()`, `hidden_label()`, `icon_size()`, `icon_position()`, `tooltip()`, `badge()`, `badge_color()` |
| `IconButton` | `size()`, `icon_size()`, `tooltip()`, `badge()`, `badge_color()` |
| `Badge` | `size()`, `icon_size()`, `icon_position()`, `tooltip()` |
| `DropdownItem` | `icon_size()`, `tooltip()`, `badge()`, `badge_color()` |

Use `labeled_from(Breakpoint::Md)` to show the label from the medium breakpoint, or `hidden_label(true)` to hide it at every width. The label remains the button's accessible name.

`badge()` on an action selects the badge trigger. On a button, `badge("New")` adds a badge beside the label. Use `badge_color()` to set its color.

## Setting the placement of the dropdown

Pass a `Dropdown` to `dropdown()` or use a callback to customize the current dropdown. Use `placement()` to choose a side and alignment, or `auto_placement()` to choose the side with more room:

```rust
use filament::Width;
use filament::actions::{Action, ActionGroup, ActionGroupItem};
use filament::schemas::{Dropdown, DropdownPlacement, IconButton};

ActionGroup::new("more")
    .trigger(IconButton::new().tooltip("More actions"))
    .dropdown(|dropdown: Dropdown| dropdown
        .placement(DropdownPlacement::BottomEnd)
        .width(Width::ExtraSmall))
    .actions([
        ActionGroupItem::from(Action::new("edit")
            .url("/edit")),
        ActionGroup::new("share")
            .without_dropdown()
            .actions([
                Action::new("copy")
                    .url("/copy"),
                Action::new("email")
                    .url("/email"),
            ])
            .into(),
    ])
```

## Adding dividers between actions

Use `without_dropdown()` on a nested group to display its actions between dividers instead of in a submenu.

## Setting the width of the dropdown

Pass a `Width` to `width()` on the dropdown. `offset()` sets the gap from the trigger in pixels, and `max_height()` accepts a CSS length such as `20rem`.

Use `extra_attributes()` on the group to add HTML attributes to the trigger or on the dropdown to add them to the menu. These settings also apply to nested dropdowns. Use `merge_extra_attributes()` to keep existing attributes.

<DynamicSetting language="rust" methods="placement() width() size() outlined() hidden_label() badge() badge_color() icon_size() icon_position() labeled_from() tooltip() open_url_in_new_tab() post_to_url() key_bindings() extra_attributes()" expressions="browser" />
