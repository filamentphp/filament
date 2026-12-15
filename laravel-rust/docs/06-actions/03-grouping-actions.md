---
title: Grouping actions
---

## Introduction

Use `ActionGroup` to show several actions in a dropdown:

```rust
use filament::actions::{Action, ActionGroup};

ActionGroup::new("more")
    .actions([Action::new("home")
        .url("/")])
```

## Grouping and styling actions

Use `ActionGroup` for a dropdown. Its key prefixes each child's address. Its `actions()` accepts only actions and groups. For a mixed list, convert the first item using `ActionGroupItem::from()` and the rest using `.into()`:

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
    .actions([ActionGroupItem::from(help), more.into()])
```

The trigger types in `filament::schemas` hold the settings that only change how an action is drawn. `Button` takes `size()`, `outlined()`, `hidden_label()`, `icon_size()`, `icon_position()`, `labeled_from()`, `tooltip()`, `badge()` and `badge_color()`. `Link` takes the same except `outlined()` and `labeled_from()`. `IconButton` takes `size()`, `icon_size()`, `tooltip()`, `badge()` and `badge_color()`, `Badge` takes `size()`, `icon_size()`, `icon_position()` and `tooltip()`, and `DropdownItem` takes `icon_size()`, `tooltip()`, `badge()` and `badge_color()`.

`size()` takes a `Size` from `ExtraSmall` to `ExtraLarge`. `icon_size()` takes `IconSize::Small`, `Medium` or `Large`, and `icon_position()` places the icon `Before` or `After` the label. `labeled_from()` shows the label from a `Breakpoint`, `Sm` to `TwoXl`, and `hidden_label(true)` hides it at every width. Either way the label stays the button's accessible name, so keep it meaningful. `badge_color()` colors the badge.

Use `button_group(true)` for adjacent buttons instead. `hidden()` and `disabled()` apply to the group and its children. On individual actions, use `key_bindings(["mod+i"])` for shortcuts and `extra_attributes([("data-testid", "invite")])` for additional attributes. Use `post_to_url(true)` for a POST destination instead of following a link. Authorize the destination itself.

Actions in a group's dropdown are always drawn as dropdown items. `button()` or `link()` on such an action has no effect, and a `trigger()` callback receives its `DropdownItem`. In a `button_group(true)`, actions keep their own triggers.

A group's own trigger is an `IconButton` with a vertical ellipsis by default. `button()`, `link()` or `trigger()` change it the same way as an action's. Groups also take `label()`, `icon()`, `color()`, `hidden()` and `disabled()`.

Configure the dropdown with a `Dropdown`, or a closure that customizes the current one. Place it with `placement()`, using a `DropdownPlacement` side and optional alignment such as `TopStart` or `BottomEnd`, or let it choose the side with more room with `auto_placement()`. `width()` takes a `Width`, `offset()` the gap from the trigger in pixels and `max_height()` one CSS length such as `"20rem"`. `extra_attributes()` adds attributes to the menu, and `merge_extra_attributes()` adds to those set before.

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

A nested group with `without_dropdown()` shows its actions in the parent menu as a section between dividers, instead of a submenu.

<DynamicSetting language="rust" methods="placement() width() size() outlined() hidden_label() badge() badge_color() icon_size() icon_position() labeled_from() tooltip() open_url_in_new_tab() post_to_url() key_bindings() extra_attributes()" expressions="browser" />
