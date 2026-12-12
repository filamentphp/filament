---
title: Entries
---

## Introduction

Use an `Entry` to display a labelled value anywhere in a schema, including beside editable fields:

```rust
use filament::schema::Entry;

Entry::new("plan")
    .value("Standard")
```

An entry doesn't register a field, read form state by name, validate input or add anything to the submitted data. Fields you place inside an entry still belong to the surrounding form. The entry has no key unless you set one with `key()`.

Authorize the user before returning data. A fixed `hidden(true)` or a server callback that hides the entry withholds its props and children. A [visibility expression](overview#hiding-components) hides content **already sent to the browser**. Never use a browser expression or untrusted form state to protect a value, link or tooltip.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

## Reading structured data

Pass a JSON object or list to `data()`. The name is a dotted path into that data, with zero-based list indices. Only the selected value is sent to the browser. Here the entry shows “Ada” with the label “Display name”:

```rust
use filament::schema::Entry;
use serde_json::json;

Entry::new("customer.contacts.0.display_name")
    .data(json!({
        "customer": { "contacts": [{ "display_name": "Ada" }] }
    }))
```

An entry displays a string, number, boolean or `null`. Selecting an object or list fails the request. Select a scalar property or calculate a value instead.

Integers outside the range `-9007199254740991` to `9007199254740991` reach the browser as decimal strings so JavaScript doesn't round them. Rust callbacks still receive the original integer through `context.entry_value()`.

## Setting a default or placeholder

Use `default()` to replace a missing or `null` value. Use `placeholder()` to show a hint when the value is still `null`:

```rust
use filament::schema::Entry;
use serde_json::Value;

Entry::new("plan")
    .value(Value::Null)
    .default("Standard");

Entry::new("account_manager")
    .placeholder("Unassigned")
```

An explicit `value()` overrides `data()` in either order, even when it returns `Value::Null`. Filament only evaluates `default()` when needed. Zero, `false` and an empty string are values, so they use neither the default nor the placeholder. The placeholder never becomes the value.

<DynamicSetting language="rust" methods="data() value() default()" expressions="server" />

These callbacks return a `serde_json::Value`. The server evaluates their [expressions](expressions) when the entry renders.

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

## Reading a subject

Bind a [subject](../forms/subjects#resolving-and-authorizing-an-existing-record) to a section to share an authorized object. Read its typed properties in `value()` rather than serializing the object. The entry name doesn't load a record or follow a relationship.

For example, pass `customer_details()` a `Subject::of::<Customer>()` whose resolver authorizes access to both the customer and its contact before returning them. You can read a related property directly, or bind a child subject to give its callbacks their own scope:

```rust
use filament::schema::{Entry, Section};
use filament::{Context, Subject};
use laravel::OrAbort;
use serde_json::json;

struct Customer {
    name: String,
    contact: Contact,
}

#[derive(Clone)]
struct Contact {
    name: String,
}

pub fn customer_details(customer: Subject) -> Section {
    let contact = Subject::of::<Contact>()
        .resolve_using(|context: Context| async move {
            let customer = context.subject::<Customer>()?.or_abort(404)?;

            Ok(customer.contact.clone())
        });

    Section::new("Customer")
        .subject(customer)
        .schema([
            Entry::new("name")
                .value(|context: Context| async move {
                    let customer = context.subject::<Customer>()?.or_abort(404)?;

                    Ok(json!(customer.name))
                }),
            Entry::new("primary_contact")
                .subject(contact)
                .value(|context: Context| async move {
                    let contact = context.subject::<Contact>()?.or_abort(404)?;

                    Ok(json!(contact.name))
                })
                .tooltip(|context: Context| async move {
                    let customer = context.parent_subject::<Customer>()?.or_abort(404)?;

                    Ok(format!("Contact for {}", customer.name))
                }),
        ])
}
```

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

The resolver sees the inherited customer. The nested entry sees the contact and its immediate parent, while siblings still see the customer. You can also bind a subject inside a [repeater](../forms/repeater) item. Scope and authorize each lookup: an item key or submitted ID is not permission to read that record. Each form starts a separate subject scope.

## Showing a form summary

Read editable fields explicitly with `context.get()` or `context.get_string()`. Make the field [live](../forms/live-updates) to recalculate the value on the server as the user edits it. The browser follows the label expression without waiting for the server:

```rust
use filament::Context;
use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::schema::{Component, Entry};
use serde_json::json;

Form::new("edit")
    .schema([
        Component::from(TextInput::new("city")
            .live(true)),
        Entry::new("summary")
            .value(|context: Context| async move {
                let city = context.get_string("city").unwrap_or_default();

                Ok(json!(format!("City: {city}")))
            })
            .label(when(state("city").is("York"), "Office", "Location"))
            .into(),
    ])
```

Only `city` is submitted. A value sent by the browser as `summary` does not become the entry's value.

## Presenting a value

The label comes from the last segment of the path. Override it with `label()`. Blank labels use the generated text. Use `hidden_label(true)` to hide the visible label while keeping the group's accessible name, or `inline_label(true)` to place a visible label beside the value. Align the value with `Alignment::Start` (the default), `Alignment::Center` or `Alignment::End`:

```rust
use filament::forms::Alignment;
use filament::schema::Entry;

Entry::new("count")
    .value(12)
    .label("Open invoices")
    .inline_label(true)
    .alignment(Alignment::End)
```

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() alignment()" expressions="browser" />

Use `tooltip()` for supplementary information, not essential instructions. In presentation callbacks, `context.entry_value()` returns a reference to the resolved value, including any default, without calculating it again:

```rust
use filament::Context;
use filament::schema::Entry;

Entry::new("invoice_number")
    .value(42)
    .tooltip(|context: Context| async move {
        Ok(format!("View invoice {}", context.entry_value()))
    })
    .url("/invoices/42")
    .open_url_in_new_tab(true)
```

<DynamicSetting language="rust" methods="tooltip() url() open_url_in_new_tab()" expressions="browser" />

The [UI](../../../ui/docs/07-entries.md#presenting-a-value) links only the displayed value or placeholder, and only for relative or HTTP(S) URLs. Validate untrusted destinations, including allowed hosts, before returning a URL. An empty URL, tooltip or placeholder clears that setting.

## Adding content around an entry

Use `schema()` for content below the value and `slot()` for a named position:

```rust
use filament::schema::{Entry, Text};

Entry::new("contact")
    .key("customer")
    .value("Ada")
    .slot("belowLabel", [Text::new("Primary contact")])
    .schema([Text::new("Available on weekdays.")])
```

<DynamicSetting language="rust" methods="schema() slot()" expressions="none" />

Use `aboveLabel`, `beforeLabel`, `afterLabel` and `belowLabel` around the label, or `aboveContent`, `beforeContent`, `afterContent` and `belowContent` around the value. The body follows `belowContent`. A slot adds its name to nested keys and state paths. Give entries distinct keys when they share a slot name under the same keyed ancestor.

## Creating a custom entry

Pass a [custom component](custom-components) to `Entry::custom()` to keep its type, methods, children and slots and add the common entry settings. For example, a `score` entry can send a numeric `maximum` alongside its value:

```rust
use filament::schema::{CustomComponent, Entry};
use serde_json::json;

let score = CustomComponent::new("score", json!({ "maximum": 5 }));

Entry::custom("rating", score)
    .value(4)
```

The component's props callback can read `context.entry_value()` and return `Props` for extra settings that follow expressions. Don't reuse common entry prop names. Register the [matching React renderer](../../../ui/docs/07-entries.md#creating-a-custom-entry) using `EntryProps` and `Entry`.
