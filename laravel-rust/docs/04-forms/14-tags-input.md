---
title: Tags input
---

## Introduction

The tags input lets you enter a list of tags. It submits them as a list of strings:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
```

Users press Enter to add the typed tag, and focus leaving the field adds it too. The browser trims each tag it adds, and ignores blank tags and tags already in the list.

You may fill it with a list of strings. Numbers become text, and other items are left out.

### Saving to a model

If you save the tags in a model, use a JSON column:

```rust
use laravel::db::Json;
use laravel::model::model;

#[model]
pub struct Post {
    pub id: u64,
    pub tags: Json<Vec<String>>,
}
```

## Comma-separated tags

You may store the tags in one separated string instead of a list. Pass the separator to `separator()`:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .separator(",")
```

The field splits a filled string by the separator, leaving out blank tags, and joins the tags after validation.

<DynamicSetting language="rust" methods="separator()" expressions="none" />

## Autocompleting tag suggestions

Pass a list of suggestions to `suggestions()` to offer them while the user types. The field doesn't suggest tags already added:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .suggestions([
        "tailwindcss",
        "react",
        "laravel",
        "inertia",
    ])
```

Users can still add tags that aren't suggested.

<DynamicSetting language="rust" methods="suggestions()" expressions="browser" />

## Defining split keys

Enter always adds a tag. Pass other keys to `split_keys()` to add one with them too, named as [`KeyboardEvent.key`](https://developer.mozilla.org/en-US/docs/Web/API/KeyboardEvent/key) names them, such as `Tab` or `" "`:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .split_keys(["Tab", " "])
```

Tab moves focus on as usual when nothing is typed. Pasting text splits it into tags by the single-character split keys, or adds it as one tag when there are none.

<DynamicSetting language="rust" methods="split_keys()" expressions="browser" />

## Adding a prefix and suffix to individual tags

Use `tag_prefix()` or `tag_suffix()` to show text before or after each tag without changing the field's state:

```rust
use filament::forms::TagsInput;

TagsInput::new("percentages")
    .tag_suffix("%")
```

<DynamicSetting language="rust" methods="tag_prefix() tag_suffix()" expressions="browser" />

## Reordering tags

Use `reorderable()` to let users drag tags into a new order, or move them with the keyboard: Space picks up the focused tag, the arrow keys move it, then Space drops it or Escape cancels:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .reorderable(true)
```

Pass `false` to turn reordering off.

<DynamicSetting language="rust" methods="reorderable()" expressions="browser" />

## Changing the color of tags

Pass a [color](../schemas/primes#coloring-text) to `color()` to change the tags' color. They use `Color::Primary` by default:

```rust
use filament::forms::TagsInput;
use filament::Color;

TagsInput::new("tags")
    .color(Color::Danger)
```

<DynamicSetting language="rust" methods="color()" expressions="browser" />

## Making the field read-only

Use `read_only()` to show the tags without letting users add, remove or reorder them:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .read_only(true)
```

A read-only field is still focusable and submitted. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

## Trimming whitespace

Use `trim()` to trim whitespace from the beginning and end of each tag:

```rust
use filament::forms::TagsInput;

TagsInput::new("tags")
    .trim(true)
```

Filament [strips characters](text-input#stripping-characters), then trims each tag, then validates the result. Tags left blank are removed, and with `separator()`, cleanup happens before joining. This cleans filled values and other requests the browser didn't send, since the browser already trims what users type. `context.get()` in the field's [`submit_using()`](overview#changing-a-fields-submitted-value) callback returns the tags before cleanup.

<DynamicSetting language="rust" methods="trim()" expressions="none" />

## Customizing the loading placeholder

Pass trusted HTML to `loading_placeholder()` to show it while the tags input loads, in place of its tags and placeholder:

```rust
use filament::forms::TagsInput;
use filament::HtmlString;

TagsInput::new("tags")
    .loading_placeholder(HtmlString::new("<span>Loading tags…</span>"))
```

Keep the HTML decorative and noninteractive. Without it, the field shows the tags and placeholder while it loads.

<DynamicSetting language="rust" methods="loading_placeholder()" expressions="none" />

## Tags validation

As well as all rules listed in [validating fields](overview#validating-fields), you may validate each tag by passing rules to `nested_recursive_rules()`:

```rust
use filament::forms::TagsInput;
use laravel::validation::Rule;

TagsInput::new("tags")
    .nested_recursive_rules([
        Rule::min_length(3),
        Rule::max_length(255),
    ])
```

The field shows the first failing tag's message. Set a tag rule's message with Laravel Rust's `.message()`, such as `Rule::max_length(30).message("Keep each tag under 30 characters.")`; the field's `validation_messages()` don't reach tag rules. Use `nested_recursive_rule()` to add one rule at a time. To apply rules only when a condition holds, pass a closure that returns them from the `Context`, or none:

```rust
use filament::forms::TagsInput;
use filament::Context;
use laravel::validation::Rule;

TagsInput::new("tags")
    .nested_recursive_rules(|context: Context| async move {
        Ok(if context.get_string("mode").as_deref() == Some("strict") {
            vec![Rule::alpha()]
        } else {
            Vec::new()
        })
    })
```
