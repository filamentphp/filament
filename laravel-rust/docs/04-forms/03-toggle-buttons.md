---
title: Toggle buttons
---

## Introduction

Toggle buttons let the user choose one option, or several, from a group of buttons. Pass the values and their labels to `options()`:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
```

<DynamicSetting language="rust" methods="options()" expressions="browser" />

By default, the field stores one selected option. Pressing that option again clears the field to `null`.

With `required(true)`, a single choice works like a radio group. Once the user selects an option, they can replace it with another but not clear it, and the arrow keys move between options.

Use [`multiple(true)`](#selecting-multiple-buttons) to store more than one option. A required multiple choice can still be emptied while editing, but it fails validation on submit.

You may also use [HTML labels](select#using-html-in-option-labels) or an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser). Options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), you may use a fixed list or a callback to submit numbers, booleans or an [enum's variants](#using-an-enum-for-the-options). Before submission, validation rules, callbacks and expressions read the value as text.

Options from expressions submit strings.

Choosing **Normal** submits the integer `0`:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("priority")
    .options([
        (0, "Normal"),
        (1, "High"),
    ])
```

## Using an enum for the options

Pass an [enum's](../resources/enums#using-an-enum-for-options) `VARIANTS` to `options()` to submit the chosen variant. Each button uses the variant's label, color and icon from `filament::HasLabel`:

```rust
use filament::forms::ToggleButtons;
use filament::{Color, HasLabel, Heroicon};
use laravel::Enum;
use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum ShippingStatus {
    AwaitingPickup,
    Shipped,
}

impl HasLabel for ShippingStatus {
    fn color(&self) -> Option<Color> {
        matches!(self, Self::Shipped).then_some(Color::Success)
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Shipped).then(|| Heroicon::Truck.into())
    }
}

ToggleButtons::new("status")
    .options(ShippingStatus::VARIANTS)
```

When you build the field [from an attribute](../resources/attributes#building-components-from-attributes) with `ToggleButtons::from_attribute()`, it uses the attribute's options. Settings on the component override them.

## Changing the color of option buttons

Use `colors()` to set the [color](../schemas/primes#coloring-text) of each button. Use the same keys as in `options()`, as text:

```rust
use filament::Color;
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .colors([
        ("draft", Color::Info),
        ("scheduled", Color::Warning),
        ("published", Color::Success),
    ])
```

<DynamicSetting language="rust" methods="colors()" expressions="none" />

A callback returns a `BTreeMap<String, Color>`. A selected button uses its color, or `Color::Primary` if it has none. Unselected buttons are gray. A nonempty `colors()` map replaces an enum's colors.

## Adding icons to option buttons

Use `icons()` to show an [icon](../../../ui/docs/10-icons.md) in each button. Use the same keys as in `options()`, as text:

```rust
use filament::Heroicon;
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .icons([
        ("draft", Heroicon::OutlinedPencil),
        ("scheduled", Heroicon::OutlinedClock),
        ("published", Heroicon::OutlinedCheckCircle),
    ])
```

<DynamicSetting language="rust" methods="icons()" expressions="none" />

A callback returns a `BTreeMap<String, String>`. A nonempty `icons()` map replaces an enum's icons.

To show only the icons, use `hidden_button_labels(true)`. Screen readers still read each option's label:

```rust
use filament::Heroicon;
use filament::forms::ToggleButtons;

ToggleButtons::new("alignment")
    .options([
        ("start", "Align start"),
        ("center", "Align center"),
        ("end", "Align end"),
    ])
    .icons([
        ("start", Heroicon::OutlinedBars3BottomLeft),
        ("center", Heroicon::OutlinedBars3),
        ("end", Heroicon::OutlinedBars3BottomRight),
    ])
    .hidden_button_labels(true)
```

<DynamicSetting language="rust" methods="hidden_button_labels()" expressions="browser" />

## Adding tooltips to option buttons

Use `tooltips()` to show a plain text tooltip on each button. Use the same keys as in `options()`, as text:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .tooltips([
        ("draft", "Set as a draft before publishing."),
        ("scheduled", "Schedule publishing on a specific date."),
        ("published", "Publish now."),
    ])
```

<DynamicSetting language="rust" methods="tooltips()" expressions="none" />

A [disabled option](#disabling-specific-options) with a tooltip can still be focused, so the user can read why it's unavailable.

## Changing the button size

Use `size()` to change the size of every button. The default is `Size::Medium`:

```rust
use filament::Size;
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .size(Size::Small)
```

<DynamicSetting language="rust" methods="size()" expressions="browser" />

## Setting boolean options

Use `boolean()` for **Yes** and **No** options in green and red, with check and cross icons. The form submits `true`, `false` or `null` if neither option is selected. When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**.

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("feedback")
    .label("Like this post?")
    .boolean()
```

Call `colors()` or `icons()` after `boolean()` to replace its colors or icons. You may customize either label with `boolean_true_label()` or `boolean_false_label()`:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("feedback")
    .label("Like this post?")
    .boolean()
    .boolean_true_label("Absolutely!")
    .boolean_false_label("Not at all!")
```

## Positioning the options inline with each other

Use `inline(true)` to display the buttons side by side:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("feedback")
    .label("Like this post?")
    .boolean()
    .inline(true)
```

<DynamicSetting language="rust" methods="inline()" expressions="browser" />

## Grouping option buttons

Use `grouped(true)` to join the buttons into one compact row:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("feedback")
    .label("Like this post?")
    .boolean()
    .grouped(true)
```

<DynamicSetting language="rust" methods="grouped()" expressions="browser" />

## Filling the container's width

By default, each button is only as wide as it needs to be. Use `full_width(true)` to stretch the buttons across the field, whether they're stacked, inline or grouped:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("feedback")
    .label("Like this post?")
    .boolean()
    .inline(true)
    .full_width(true)
```

<DynamicSetting language="rust" methods="full_width()" expressions="browser" />

## Selecting multiple buttons

Use `multiple(true)` to let the user select several options. The form submits a list of the selected values:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("technologies")
    .multiple(true)
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
```

<DynamicSetting language="rust" methods="multiple()" expressions="none" />

If you save the values in a model, use a JSON column:

```rust
use laravel::db::Json;
use laravel::model::model;

#[model]
pub struct App {
    pub id: u64,
    pub technologies: Json<Vec<String>>,
}
```

## Arranging options in columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint pairs to arrange the buttons in a responsive grid. By default, the buttons run down each column. Use `grid_direction(GridDirection::Row)` to list them across each row instead:

```rust
use filament::GridDirection;
use filament::forms::ToggleButtons;
use filament::schemas::Breakpoint;

ToggleButtons::new("technologies")
    .multiple(true)
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .columns([(Breakpoint::Md, 2)])
    .grid_direction(GridDirection::Row)
```

<DynamicSetting language="rust" methods="grid_direction()" expressions="browser" />

Use `without_grid_direction()` to restore the default. Inline and grouped buttons don't use columns.

## Disabling specific options

Use `disable_option_when()` to disable an option based on its value or plain-text label:

```rust
use filament::forms::ToggleButtons;

ToggleButtons::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .disable_option_when(|_, value, _| async move { Ok(value == "published") })
```

<DynamicSetting language="rust" methods="disable_option_when() merge_disable_option_when()" expressions="none" />

Use `merge_disable_option_when()` to add another condition instead of replacing the previous one. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options, whatever the buttons show. Inside a callback, use `enabled_options(&context).await?` to get their labels keyed by value.

## Preventing duplicate choices in a repeater

Use [`disable_options_when_selected_in_sibling_repeater_items()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`fix_indistinct_state(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live(true)`.

```rust
use filament::forms::{Repeater, ToggleButtons};

Repeater::new("members")
    .schema([ToggleButtons::new("role")
        .options([("owner", "Owner"), ("billing", "Billing contact")])
        .disable_options_when_selected_in_sibling_repeater_items()])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />
