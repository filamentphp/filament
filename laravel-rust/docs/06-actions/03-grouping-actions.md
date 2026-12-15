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
use filament::Heroicon;
use filament::actions::{Action, ActionGroup, ActionGroupItem, ActionSize};
use filament::IconPosition;

let help = Action::new("help")
    .size(ActionSize::Sm)
    .outlined(true)
    .badge("New")
    .icon(Heroicon::ArrowRight)
    .icon_position(IconPosition::After)
    .labeled_from(ActionSize::Md)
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

Use `button_group(true)` for adjacent buttons instead. Set `icon()` and `color()` on the group to style the trigger. `hidden()` and `disabled()` apply to the group and its children. On individual actions, use `key_bindings(["mod+i"])` for shortcuts and `extra_attributes([("data-testid", "invite")])` for additional attributes. Use `post_to_url(true)` for a POST destination instead of following a link. Authorize the destination itself.

<DynamicSetting language="rust" methods="size() outlined() badge() icon_position() labeled_from() tooltip() open_url_in_new_tab() post_to_url() key_bindings() extra_attributes() button_group()" expressions="browser" />
