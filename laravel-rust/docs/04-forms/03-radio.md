---
title: Radio
---

## Introduction

A radio group lets the user choose one option from a list. Pass the values and their labels to `options()`:

```rust
use filament::forms::Radio;

Radio::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
```

<DynamicSetting language="rust" methods="options()" expressions="browser" />

The form submits `null` when nothing is selected. Use `required(true)` to require a choice.

You may also use [HTML labels](select#using-html-in-option-labels) or an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser). Radio options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), you may use a fixed list or a callback to submit numbers, booleans or an [enum's variants](select#using-an-enum-for-the-options). Before submission, validation rules, callbacks and expressions read the value as text.

Options from expressions submit strings.

Choosing **Normal** submits the integer `0`:

```rust
use filament::forms::Radio;

Radio::new("priority")
    .options([
        (0, "Normal"),
        (1, "High"),
    ])
```

To select **Normal** by default, use `default(0)`. A default of `false` selects the option with value `"false"`, or `"0"` when using the [`boolean()` shortcut](#setting-boolean-options).

## Setting option descriptions

When you [use an enum for options](../resources/enums#using-an-enum-for-options), Filament shows each variant's description. A nonempty `descriptions()` map replaces all the enum's descriptions.

Use `descriptions()` to show supporting text below each label. Use the same keys as in `options()`:

```rust
use filament::forms::Radio;

Radio::new("status")
    .options([
        ("draft", "Draft"),
        ("scheduled", "Scheduled"),
        ("published", "Published"),
    ])
    .descriptions([
        ("draft", "Only visible to editors."),
        ("scheduled", "Visible from the publication date."),
        ("published", "Visible to everyone."),
    ])
```

<DynamicSetting language="rust" methods="descriptions()" expressions="browser" />

A callback or expression returns a `BTreeMap<String, SelectOptionLabel>`. To read a description in a callback, use `radio.description("draft", &context).await?` or check for one with `radio.has_description("draft", &context).await?`.

### Using HTML in option descriptions

To format a description, use `HtmlString`. Escape user input before including it in HTML.

```rust
use filament::forms::Radio;
use filament::HtmlString;

Radio::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .descriptions([("draft", HtmlString::new("Only visible to <strong>editors</strong>."))])
```

## Displaying options as cards

Use `cards(true)` to give each option its own selectable card:

```rust
use filament::forms::Radio;

Radio::new("changes")
    .options([("mine", "Keep my changes"), ("saved", "Use the saved version")])
    .cards(true)
```

<DynamicSetting language="rust" methods="cards()" expressions="browser" />

## Positioning the options inline with each other

Use `inline(true)` to display the options side by side:

```rust
use filament::forms::Radio;

Radio::new("feedback")
    .label("Like this post?")
    .boolean()
    .inline(true)
```

<DynamicSetting language="rust" methods="inline()" expressions="browser" />

## Arranging options in columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint pairs to arrange options in a responsive grid. By default, the options run down each column. Use `grid_direction(GridDirection::Row)` to list them across each row instead:

```rust
use filament::forms::Radio;
use filament::schemas::Breakpoint;
use filament::GridDirection;

Radio::new("delivery")
    .options([
        ("pickup", "Pickup"),
        ("standard", "Standard"),
        ("express", "Express"),
        ("overnight", "Overnight"),
    ])
    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
    .grid_direction(GridDirection::Row)
```

<DynamicSetting language="rust" methods="grid_direction()" expressions="browser" />

Use `without_grid_direction()` to restore the default. `inline(true)` takes precedence over the grid.

## Disabling specific options

Use `disable_option_when()` to disable an option based on its value or plain-text label:

```rust
use filament::forms::Radio;

Radio::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .disable_option_when(|_, value, _| async move { Ok(value == "published") })
```

<DynamicSetting language="rust" methods="disable_option_when() merge_disable_option_when()" expressions="none" />

Use `merge_disable_option_when()` to add another condition instead of replacing the previous one. Pass `true` to `disable_option_when()` to disable all options or `false` to clear the conditions.

When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options. Inside a callback, use `enabled_options(&context).await?` to get their labels keyed by value:

```rust
use filament::Context;
use filament::forms::Radio;

let delivery = Radio::new("delivery")
    .options([("pickup", "Pickup"), ("standard", "Standard")]);

delivery.clone()
    .helper_text(move |context: Context| {
        let delivery = delivery.clone();

        async move {
            let count = delivery.enabled_options(&context).await?.len();

            Ok(format!("{count} delivery methods available."))
        }
    })
```

## Setting boolean options

Use `boolean()` for **Yes** and **No** options. The form submits `true`, `false` or `null` if neither option is selected. When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**.

```rust
use filament::forms::Radio;

Radio::new("notify")
    .boolean()
```

You may customize either label with `boolean_true_label()` or `boolean_false_label()`:

```rust
use filament::forms::Radio;

Radio::new("notify")
    .boolean()
    .boolean_true_label("Send a notification")
    .boolean_false_label("Skip notification")
```

## Preventing duplicate choices in a repeater

Use [`disable_options_when_selected_in_sibling_repeater_items()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`fix_indistinct_state(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live(true)`.

```rust
use filament::forms::{Radio, Repeater};

Repeater::new("members")
    .schema([Radio::new("role")
        .options([("owner", "Owner"), ("billing", "Billing contact")])
        .disable_options_when_selected_in_sibling_repeater_items()])
```

<DynamicSetting language="rust" methods="fix_indistinct_state()" expressions="none" />

If the same choice is made in several items in one update, the last change wins. Use `fix_indistinct_state(false)` to turn off automatic clearing and the distinct validation it enables.
