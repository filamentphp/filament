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
use filament::schemas::Breakpoint;
use filament::{Color, Heroicon, IconPosition, Size};

let help = Action::new("help")
    .size(Size::Small)
    .outlined(true)
    .badge("New")
    .badge_color(Color::Success)
    .icon(Heroicon::ArrowRight)
    .icon_position(IconPosition::After)
    .labeled_from(Breakpoint::Md)
    .tooltip("View team help")
    .url("/help")
    .open_url_in_new_tab(true);

let more = ActionGroup::new("more")
    .actions([Action::new("home")
        .url("/")]);

ActionGroup::new("tools")
    .label("Team tools")
    .actions([ActionGroupItem::from(help), more.into()])
```

`size()` takes a `Size` from `ExtraSmall` to `ExtraLarge`. `icon_size()` takes `IconSize::Small`, `Medium` or `Large`. `labeled_from()` shows the label from a `Breakpoint`, `Sm` to `TwoXl`, and `hidden_label(true)` hides it at every width. Either way the label stays the button's accessible name, so keep it meaningful. `badge_color()` colors the badge.

Use `button_group(true)` for adjacent buttons instead. Set `icon()` and `color()` on the group to style the trigger. `hidden()` and `disabled()` apply to the group and its children. On individual actions, use `key_bindings(["mod+i"])` for shortcuts and `extra_attributes([("data-testid", "invite")])` for additional attributes. Use `post_to_url(true)` for a POST destination instead of following a link. Authorize the destination itself.

<DynamicSetting language="rust" methods="size() outlined() hidden_label() badge() badge_color() icon_size() icon_position() labeled_from() tooltip() open_url_in_new_tab() post_to_url() key_bindings() extra_attributes() button_group()" expressions="browser" />
