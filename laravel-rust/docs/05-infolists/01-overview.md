---
title: Infolists
---

## Introduction

Infolists are a family of read-only entries you can add directly to an ordinary [schema](../schemas/overview), on a page or alongside fields in a [form](../forms/overview). You don't need a separate container. For example, use `TextEntry` to display a labelled value as plain text:

```rust
use filament::Page;
use filament::infolists::TextEntry;

Page::new("account")
    .schema([
        TextEntry::new("account_owner")
            .state("Ada Lovelace"),
    ])
```

`state()` sets the displayed value. The name supplies a label, here `Account owner`, and a path into [structured data](#reading-structured-data) or, if you opt in, [form state](#showing-a-form-summary).

An entry doesn't register a field, validate input or add anything to the submitted data. Fields you place inside a `TextEntry` still belong to the surrounding form. A [repeatable entry](repeatable-entry) displays a read-only schema for each item in a collection and doesn't allow fields inside its rows. An entry has no [component key](../schemas/overview#setting-component-keys) unless you set one with `key()`.

Authorize the user before returning data. A fixed `hidden(true)` or a server callback that hides the entry withholds its props and children. A [visibility expression](../schemas/overview#hiding-components) hides content **already sent to the browser**. Never use a browser expression or untrusted form state to protect a value, link or tooltip.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

## Reading structured data

Pass a JSON object or list to `subject()` on a `Schema` or component. Entries read their names from the nearest [subject](../forms/subjects), using dotted paths and zero-based list indices. Only the selected value is sent to the browser. Here the entry shows “Ada” with the label “Display name”:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use serde_json::json;

Schema::new([TextEntry::new("customer.contacts.0.display_name")])
    .subject(json!({
        "customer": { "contacts": [{ "display_name": "Ada" }] }
    }))
```

For request-specific data, use `Subject::of::<serde_json::Value>().resolve_using()` to [resolve and authorize a subject](../forms/subjects#resolving-and-authorizing-an-existing-record). Entries read the returned JSON in the same way. Callbacks can read the whole subject with `context.subject::<serde_json::Value>()?`.

Entry names can't contain empty or whitespace-only segments. The last segment of a name must produce a nonblank label, so `customer.___` is invalid. List indices are unsigned decimal numbers without leading zeros, such as `0` or `12`. A segment like `01` or `+1` misses a list item but can match a literal object key.

A `TextEntry` displays a string, number, boolean or `null`. Selecting an object or list fails the request. Select a scalar property, calculate a value or display a collection with `RepeatableEntry` instead.

Integers outside the range `-9007199254740991` to `9007199254740991` reach the browser as decimal strings so JavaScript doesn't round them. Rust callbacks still receive the original integer through `context.entry_state()`.

## Sharing a subject and nesting entries

Use `state_path()` on a section to read entries from a branch of an inherited JSON subject. Here the section displays the first contact's name and region beside their labels:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use filament::schemas::Section;
use serde_json::json;

let contact = Section::new("Primary contact")
    .state_path("contacts.0")
    .schema([
        TextEntry::new("name"),
        TextEntry::new("region"),
    ]);

Schema::new([
    Section::new("Account")
        .state_path("account")
        .schema([contact]),
])
    .subject(json!({
        "account": { "contacts": [{ "name": "Ada", "region": "West" }] }
    }))
    .inline_label(true)
```

Paths combine, so `name` reads `account.contacts.0.name`. A missing branch doesn't fall back to the root, a parent subject or form state. `state_path()` also [nests fields](../schemas/overview#nesting-state), without changing component keys. Use a dotted entry name instead if you only want to change what that entry reads.

Binding a subject on a component or schema starts a new lookup root. For example, if you set `subject(json!({ "name": "Bea" }))` on the primary contact section or its body schema, `name` reads `Bea` directly. The surrounding paths still apply to fields and [form previews](#showing-a-form-summary). Set `inline_label(false)` on a child schema or an individual entry to override an inherited `true`.

Named slots inherit the component's subject and settings, not those on its body schema. The slot name adds a path segment, so a `name` entry in the account section's header reads `account.header.name`. Each form starts with its own subject and settings, independent of the page.

[Repeater](../forms/repeater) items inherit the surrounding subject. Neither the repeater name nor the browser's item key selects a branch of that subject. To use a different subject per item, return a `Schema` with its own `subject()` from the repeater's `schema()` callback. Authorize each lookup independently of the item key and position. `deletable()` and `duplicable()` read that same item subject when displaying the buttons and handling the action.

## Setting a default or placeholder

Use `default()` to replace a missing value, `null`, an empty string or a string containing only Unicode whitespace. A blank default becomes `null`. Use `placeholder()` to show a hint when the value is still `null`:

```rust
use filament::infolists::TextEntry;
use serde_json::Value;

TextEntry::new("plan")
    .state(Value::Null)
    .default("Standard");

TextEntry::new("account_manager")
    .placeholder("Unassigned")
```

An explicit `state()` overrides the schema's source, even when it returns `Value::Null`. Filament only evaluates `default()` when needed. It preserves spaces around nonblank text and displays `0`, `"0"` and `false` without using the default. The placeholder never becomes part of the entry's state.

<DynamicSetting language="rust" methods="state() default()" expressions="browser" />

These callbacks return a `serde_json::Value`. A `default()` callback keeps the whole state calculation on the server, even if `state()` uses an [expression](../schemas/expressions). If a fixed value, JSON subject or `state()` callback supplies a blank value, the browser can still follow a `default()` expression.

> [!WARNING]
> Every branch of a browser expression must return a scalar or `null`. The browser receives **all branches and any fixed default**, even when the current value makes them unnecessary. Never put private information in them.

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

## Reading a subject

For a model or other Rust struct, bind a [subject](../forms/subjects#resolving-and-authorizing-an-existing-record) and read its properties in a `state()` callback. Only `serde_json::Value` supports automatic lookup by entry name. An entry doesn't load a record or follow a relationship.

For example, pass `customer_details()` a `Subject::of::<Customer>()` whose resolver authorizes access to both the customer and its contact before returning them. You can read a related property directly, or bind a child subject to give its callbacks their own scope:

```rust
use filament::infolists::TextEntry;
use filament::schemas::Section;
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
            TextEntry::new("name")
                .state(|context: Context| async move {
                    let customer = context.subject::<Customer>()?.or_abort(404)?;

                    Ok(json!(customer.name))
                }),
            TextEntry::new("primary_contact")
                .subject(contact)
                .state(|context: Context| async move {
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

Use `from_state(true)` on a schema to preview fields as the user edits them. You can also use `state()` and `default()` expressions without enabling `from_state()`. Both entries below update without a server request. The first shows `address.city` or “Unknown”. The second shows “Local” for York. For other cities its value is blank, so the default picks “Courier” for Bath or “Standard” elsewhere:

```rust
use filament::Schema;
use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::{Component, Section};

let preview = Schema::new([
    TextEntry::new("city")
        .default("Unknown"),
    TextEntry::new("delivery")
        .state(when(state("city").is("York"), "Local", ""))
        .default(when(state("city").is("Bath"), "Courier", "Standard")),
])
    .from_state(true);

Form::new("edit")
    .schema([
        Component::from(TextInput::new("address.city")),
        Section::new("Preview")
            .state_path("address")
            .schema(preview)
            .into(),
    ])
```

Both the entry and the `state("city")` expression use the full field path, including any slot or repeater item. A preview doesn't replace the subject in callbacks. Use `from_state(false)` on a child schema to read the subject again. Binding a new subject on a schema turns off inherited preview mode unless you also set `from_state(true)` on that schema, in either order. A component's `subject()` keeps the surrounding preview mode.

Only declared fields sent to the browser can supply a direct preview value. For a `TextEntry`, undeclared paths, record identifiers carried as repeater metadata, withheld fields, lists and objects count as missing. Filament never falls back to the subject. To [preview a repeater](repeatable-entry#previewing-a-repeater), use a `RepeatableEntry` with the same path.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `resolve_state()` treats a direct `from_state(true)` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `context.get("city")`.

If you call `resolve_state()` in those callbacks, an expression in `state()` or `default()` can read server-only fields. The same expression on a rendered entry reads those fields as `null`. Don't pass the callback result to the browser unless the user may see it.

The browser follows a direct field read or a `state()` expression with no default, a fixed default or a `default()` expression. Callbacks only run on the server. Presentation callbacks see the value, including any default, at render time. Make the fields your callbacks depend on [live](../forms/live-updates) to recalculate as the user edits them.

For example, calculate a summary with `context.get_string()`. The browser follows the label expression without waiting for the server:

```rust
use filament::Context;
use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::Component;
use serde_json::json;

Form::new("edit")
    .schema([
        Component::from(TextInput::new("city")
            .live(true)),
        TextEntry::new("summary")
            .state(|context: Context| async move {
                let city = context.get_string("city").unwrap_or_default();

                Ok(json!(format!("City: {city}")))
            })
            .label(when(state("city").is("York"), "Office", "Location"))
            .into(),
    ])
```

Only `city` is submitted. A value sent by the browser as `summary` does not become the entry's state.

## Presenting a value

The label comes from the last segment of the path. Override it with `label()`. Blank labels use the generated text. Use `hidden_label(true)` to hide the visible label while keeping the group's accessible name, or `inline_label(true)` to place a visible label beside the value. Align the value with `Alignment::Start` (the default), `Alignment::Center` or `Alignment::End`:

```rust
use filament::Alignment;
use filament::infolists::TextEntry;

TextEntry::new("count")
    .state(12)
    .label("Open invoices")
    .inline_label(true)
    .alignment(Alignment::End)
```

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() alignment()" expressions="browser" />

Use `tooltip()` for supplementary information, not essential instructions. In presentation callbacks, `context.state()` gives you the whole `FormState`. Use `context.entry_state()` to read the entry's resolved state, including any default, without calculating it again:

```rust
use filament::Context;
use filament::infolists::TextEntry;

TextEntry::new("invoice_number")
    .state(42)
    .tooltip(|context: Context| async move {
        Ok(format!("View invoice {}", context.entry_state()))
    })
    .url("/invoices/42")
    .open_url_in_new_tab(true)
```

<DynamicSetting language="rust" methods="tooltip() url() open_url_in_new_tab()" expressions="browser" />

The [UI](../../../ui/docs/07-infolists.md#presenting-a-value) links only the displayed value or placeholder, and only for relative or HTTP(S) URLs. Validate untrusted destinations, including allowed hosts, before returning a URL. An empty URL, tooltip or placeholder clears that setting.

## Adding content around an entry

Use `schema()` for content below the value and `slot()` for a named position:

```rust
use filament::infolists::TextEntry;
use filament::schemas::Text;

TextEntry::new("contact")
    .key("customer")
    .state("Ada")
    .slot("belowLabel", [Text::new("Primary contact")])
    .schema([Text::new("Available on weekdays.")])
```

<DynamicSetting language="rust" methods="schema() slot()" expressions="none" />

Use `aboveLabel`, `beforeLabel`, `afterLabel` and `belowLabel` around the label, or `aboveContent`, `beforeContent`, `afterContent` and `belowContent` around the value. The body follows `belowContent`. A slot adds its name to nested keys and state paths. Give entries distinct keys when they share a slot name under the same keyed ancestor.

## Reusing a value in other callbacks

Visibility, slot, body and sibling callbacks don't receive the displayed value through `context.entry_state()`. Instead, call `resolve_state(&context)` on a copy of the entry made before attaching those callbacks. For example, hide an absent plan and show a support note for a premium plan:

```rust
use filament::infolists::TextEntry;
use filament::schemas::{Component, Text};
use filament::{Context, Schema};
use serde_json::json;

let plan = TextEntry::new("plan");
let visibility = plan.clone();
let note = plan.clone();

Schema::new([
    plan
        .visible(move |context: Context| {
            let visibility = visibility.clone();

            async move { Ok(!visibility.resolve_state(&context).await?.is_null()) }
        })
        .slot("belowContent", move |context: Context| {
            let note = note.clone();

            async move {
                if note.resolve_state(&context).await? == "Premium" {
                    return Ok(vec![Component::from(Text::new("Priority support included"))]);
                }

                Ok(Vec::new())
            }
        }),
])
    .subject(json!({ "plan": "Premium" }))
```

Each explicit read recalculates the value and any needed default in the caller's context. It doesn't render the entry, bind its subject or check its visibility. Authorize access before reading a value, even if the entry itself is hidden. For presentation callbacks on the entry itself, use `context.entry_state()` to avoid repeating the calculation.

## Creating a custom entry

Pass a [custom component](../schemas/custom-components) to `Entry::custom()` to keep its type, methods, children and slots and add the common entry settings. For example, a `score` entry can send a numeric `maximum` alongside its value:

```rust
use filament::infolists::Entry;
use filament::schemas::CustomComponent;
use serde_json::json;

let score = CustomComponent::new("score", json!({ "maximum": 5 }));

Entry::custom("rating", score)
    .state(4)
```

The component's props callback can read `context.entry_state()` and return `Props` for extra settings that follow expressions. Don't reuse common entry prop names such as `state` and `label`. Register the [matching React renderer](../../../ui/docs/07-infolists.md#creating-a-custom-entry) using `EntryProps` and `Entry`.

To give `Score` its own builder, store the result of `Entry::custom()` in a `component: Entry` field and call `filament::entry_builders!(Score)` on your type. This adds the same entry and schema methods as `TextEntry`. In `From<Score> for Component`, call `score.component.props(json!({ "maximum": score.maximum })).into()` to apply the final setting. `props()` replaces the custom props while keeping the common entry settings.
