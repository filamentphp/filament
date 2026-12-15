---
title: Infolists
---

## Introduction

An infolist displays read-only entries in an ordinary [schema](../schemas/overview). You can place entries alongside fields and layout components or use them on their own. You don't need a form or a separate infolist wrapper.

Use a [repeatable entry](repeatable-entry) to display a collection or related records, or to preview an editable repeater.

Use `TextEntry` to display a labelled value as plain text. For example, show the first contact's name from a JSON subject:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use serde_json::json;

Schema::new([TextEntry::new("customer.contacts.0.display_name")])
    .subject(json!({
        "customer": { "contacts": [{ "display_name": "Ada" }] }
    }))
```

The entry displays “Ada” under “Display name”. Its name is a dot-separated lookup path with zero-based list indices, not a field name or a component key. Use `key()` separately when you need to [address the entry](../schemas/overview#setting-component-keys).

Use `0`, `1`, `2` and so on for list indices. A segment such as `01` or `+1` can select a literal object key, but not a list item. Entry names must not contain empty or whitespace-only segments. `TextEntry::new()` also panics for names like `___` or `profile.---` that would generate a blank label.

Authorize access before returning data. Filament sends the resolved value, not the source JSON or struct. Select a string, number, boolean or `null`, or a [list of them](text-entry#listing-multiple-values). Selecting an entire object fails the request.

Filament sends integers outside JavaScript's safe range (±9,007,199,254,740,991) as decimal strings so the browser preserves every digit. Rust callbacks still receive the integer through `context.entry_state()`.

With a fixed setting or server callback, `hidden()` and `visible()` can withhold the entry's props and children. They do not authorize data access. An expression-hidden entry still reaches the browser, including links and child schemas. Every branch of a browser expression is visible to the user.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

## Sharing a subject and nesting entries

Use `subject()` on a schema to share a JSON value across its components. Use `state_path()` on a layout to scope its entries and fields. Set `inline_label(true)` on a schema to put labels beside values by default:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use filament::schemas::Section;
use serde_json::json;

Schema::new([
    Section::new("Account")
        .state_path("account")
        .schema((
            TextEntry::new("name"),
            Section::new("Primary contact")
                .state_path("contacts.0")
                .schema([
                    TextEntry::new("name"),
                    TextEntry::new("city")
                        .inline_label(false),
                ]),
        )),
])
    .subject(json!({
        "account": { "name": "Acme", "contacts": [{ "name": "Ada", "city": "Bath" }] }
    }))
    .inline_label(true)
```

The outer name is “Acme”. The inner name is “Ada” because the paths combine to `account.contacts.0.name`. The callbacks still receive the whole subject. A state path does not change component keys, and binding a subject does not fill fields.

Binding a new subject starts lookups at its root. A schema with its own subject reads from it by default, even inside a [form preview](#showing-entries-alongside-fields). Set `from_state(true)` on that same schema to preview fields instead, in either order. A component's `subject()` keeps the surrounding preview mode. Use `from_state(false)` on a child schema to read from the subject again.

Named slots add their name to the path and inherit their owner's settings independently of its body schema. A form starts fresh, even inside a section. Configure the form or its schema to bind a subject there.

Use `inline_label(false)` on a child schema or individual entry to override an inherited `true`. `without_subject()` clears the subject.

## Setting defaults and placeholders

Use `state()` to override the schema's source for one entry. This sets what the entry displays without writing to the form. If the state is missing, `null`, empty or only Unicode whitespace, `default()` supplies the entry's state. A blank default resolves to `null`. Use `placeholder()` to display a hint when the state is still `null`:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use serde_json::Value;

TextEntry::new("plan")
    .state(Value::Null)
    .default("Standard")
    .tooltip(|context: Context| async move {
        Ok(format!("Current plan: {}", context.entry_state().as_str().unwrap_or_default()))
    });

TextEntry::new("account_manager")
    .placeholder("Unassigned")
```

Even `state(Value::Null)` skips the schema lookup. Zero, `"0"` and `false` keep their values and do not trigger the default or placeholder. Nonblank text keeps its surrounding spaces. Filament evaluates a default callback only when needed. Presentation callbacks such as `tooltip()` read the resolved state with `context.entry_state()`, including a default but never a placeholder.

<DynamicSetting language="rust" methods="state() default()" expressions="browser" />

<DynamicSetting language="rust" methods="placeholder() tooltip()" expressions="browser" />

`state()` and `default()` callbacks return a `serde_json::Value`.

## Reading a subject and related data

By default, the entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. A missing path does not fall back to a parent subject or form state.

Only a `serde_json::Value` subject supports lookup by entry name. Each segment selects a literal object key or list index. For a model or other Rust struct, read its properties in a `state()` callback. An entry doesn't load a record or follow a relationship.

For example, pass `customer_details()` a `Subject::of::<Customer>()` whose resolver [authorizes access](../forms/subjects#resolving-and-authorizing-an-existing-record) to the customer. Bind its contact to a nested entry, checking access before returning it:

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

The nested resolver receives the customer. Once it returns, the entry's `context.subject()` is the contact and `context.parent_subject()` is the customer, while siblings still see the customer. Load the related data you need in the resolver to avoid a query per entry.

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

An ordinary [repeater](../forms/repeater) inherits the surrounding subject. Its item keys address form state only. To display a different subject per item, return a `Schema` with its own `subject()` from the repeater's `schema()` callback. Do not use browser-supplied item keys or form values as proof of access.

## Reusing a value in callbacks

Call `resolve_state(&context)` to calculate an entry's value in the current scope, including its default. Clone the entry before attaching callbacks that read it. For example, hide an unassigned plan and add support instructions for a particular plan:

```rust
use filament::infolists::TextEntry;
use filament::schemas::{Component, Text};
use filament::{Context, Schema};
use serde_json::json;

let plan = TextEntry::new("plan");
let visibility = plan.clone();
let support = plan.clone();
let prompt = plan.clone();

Schema::new((
    plan
        .visible(move |context: Context| {
            let visibility = visibility.clone();

            async move { Ok(!visibility.resolve_state(&context).await?.is_null()) }
        })
        .below_content(move |context: Context| {
            let support = support.clone();

            async move {
                if support.resolve_state(&context).await? == "Enterprise" {
                    return Ok(vec![Component::from(Text::new("Contact your dedicated support team."))]);
                }

                Ok(Vec::new())
            }
        }),
    Text::new("Choose a plan to continue.")
        .visible(move |context: Context| {
            let prompt = prompt.clone();

            async move { Ok(prompt.resolve_state(&context).await?.is_null()) }
        }),
))
    .subject(json!({ "plan": "Enterprise" }))
```

This works in visibility, body, slot and sibling callbacks without rendering the entry or creating a field. Each explicit call repeats the calculation in the caller's scope. It does not resolve another component's subject, check its visibility or authorize access. Keep calculations read-only. In presentation callbacks use `context.entry_state()` instead to reuse the value already calculated for rendering.

In a repeater's `deletable()` and `duplicable()` callbacks, `resolve_state(&context)` uses the individual item's schema settings both when displaying the controls and when checking a requested operation.

## Presenting the value

Use `label()` to override the label generated from the last path segment. A blank label restores the generated one. Use `hidden_label(true)` to hide it visually while keeping an accessible name. Use `inline_label(true)` to place a visible label beside the value:

```rust
use filament::infolists::TextEntry;

TextEntry::new("account_owner")
    .state("Ada")
    .label("Owner")
    .inline_label(true)
    .align_end()
    .tooltip("View profile")
    .url("/people/42")
    .open_url_in_new_tab(true)
```

Use `align_start()` (the default), `align_center()`, `align_end()`, `align_left()`, `align_right()`, `align_justify()` or `align_between()`, or pass an `Alignment` variant to `alignment()`. The shortcuts take no argument, so use `alignment()` for a callback or expression. Pass `false` to undo any of the flags. Keep essential information visible rather than relying on a tooltip.

Only the value or placeholder becomes a link. The UI limits links to relative and HTTP(S) URLs. Validate destinations in your application, including which hosts are allowed. Setting a URL, tooltip or placeholder to `""` clears it.

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() alignment() tooltip() url() open_url_in_new_tab()" expressions="browser" />

Use `empty_tooltip()` to show a different tooltip while the entry shows its placeholder. Without one, the entry keeps its `tooltip()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("nickname")
    .placeholder("None")
    .empty_tooltip("Customers can add a nickname from their profile.")
```

<DynamicSetting language="rust" methods="empty_tooltip()" expressions="browser" />

### Running an action when an entry is clicked

Pass an [action](../actions/overview) to `action()` to run it when the value is clicked. The value becomes the action's button, and a `url()` takes precedence:

```rust
use filament::Context;
use filament::actions::Action;
use filament::infolists::TextEntry;
use filament::schemas::Method;
use serde::de::IgnoredAny;

TextEntry::new("status")
    .action(Action::new("change_status").action(Method::write(
        |_: Context, _: IgnoredAny| async { Ok("Changed") },
    )))
```

An entry without a `key()` keys its actions by its name, so two entries with the same name need different keys to both have actions.

## Adding a hint to an entry

You may show a hint beside an entry's label using the `hint()` method. Add an icon with `hint_icon()` and its tooltip with `hint_icon_tooltip()`, change the color of the hint and its icon with `hint_color()`, and add actions with `hint_action()`. Each `hint_action()` call adds another action:

```rust
use filament::actions::Action;
use filament::infolists::TextEntry;
use filament::{Color, Heroicon};

TextEntry::new("email")
    .hint("Verified")
    .hint_icon(Heroicon::CheckBadge)
    .hint_icon_tooltip("Verified on sign up")
    .hint_color(Color::Success)
    .hint_action(Action::new("resend"))
```

<DynamicSetting language="rust" methods="hint() hint_icon() hint_icon_tooltip() hint_color()" expressions="browser" />

## Adding helper text to an entry

You may set the text shown under an entry's value using the `helper_text()` method. Pass empty text to show none:

```rust
use filament::infolists::TextEntry;

TextEntry::new("plan")
    .helper_text("Renews every month.")
```

<DynamicSetting language="rust" methods="helper_text()" expressions="browser" />

## Showing entries alongside fields

An entry does not create form state, validate, submit or save a value. Use `from_state(true)` on a schema to preview edits without a server request. Here the first entry keeps showing “Bath” while the preview follows the field:

```rust
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::Section;
use filament::{Context, Schema};
use serde_json::{Value, json};

let preview = Schema::new([
    TextEntry::new("city")
        .default("Unknown"),
])
    .from_state(true);

Form::new("edit")
    .subject(json!({ "address": { "city": "Bath" } }))
    .fill_using(|context: Context| async move {
        Ok(context.subject::<Value>()?.map(|subject| json!({ "address": subject["address"] })))
    })
    .schema([
        Section::new("Address")
            .state_path("address")
            .schema((
                TextEntry::new("city")
                    .label("Original city"),
                TextInput::new("city"),
                Section::new("Preview")
                    .schema(preview),
            )),
    ])
```

Both entries read `address.city`. The first reads the subject, and the second reads the current form state. In a repeater, a preview reads the current item. Only declared fields sent to the browser can supply a direct preview value. Undeclared paths, record identifiers carried as repeater metadata, withheld fields, lists and objects count as missing. Filament never falls back to a subject.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `resolve_state()` treats a direct `from_state(true)` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `context.get("city")`.

If you call `resolve_state()` in those callbacks, an expression in `state()` or `default()` can read server-only fields. The same expression on a rendered entry reads those fields as `null`. Don't pass the callback result to the browser unless the user may see it.

Use expressions in `state()` and `default()` to calculate a preview without `live()` or `from_state()`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```rust
use filament::expression::{state, when};
use filament::infolists::TextEntry;

TextEntry::new("delivery")
    .state(when(state("city").is("York"), Some("Local"), None))
    .default(when(state("city").is("Bath"), "Courier", "Standard"))
```

The browser also follows a default expression when a direct state read is blank or the server supplies a blank value. **Every branch of a browser expression and any fixed default it uses reach the browser**, even when the field already has a value. Keep private calculations in callbacks.

A `default()` callback keeps the entire value server-side so Filament calls it only when needed. A `state()` callback also runs only on the server. Here the label follows an expression in the browser, while the summary updates when the [live field](../forms/live-updates) triggers a server render:

```rust
use filament::Context;
use filament::expression::{state, when};
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use serde_json::json;

Form::new("edit")
    .schema((
        TextInput::new("city")
            .live(true),
        TextEntry::new("summary")
            .state(|context: Context| async move {
                let city = context.get_string("city").unwrap_or_default();

                Ok(json!(format!("City: {city}")))
            })
            .label(when(state("city").is("York"), "Office", "Location")),
    ))
```

## Adding extra content to an entry

Entries contain many "slots" where you can insert content. Each one accepts a list of components, a schema or a server callback:

```rust
use filament::infolists::TextEntry;
use filament::schemas::Text;

TextEntry::new("contact")
    .key("contact")
    .state("Ada")
    .below_label([Text::new("Primary contact")])
    .after_content([Text::new("Available on weekdays")])
```

Use `above_label()`, `before_label()`, `after_label()` and `below_label()` around the label, or `above_content()`, `before_content()`, `after_content()` and `below_content()` around the value. Components passed to `schema()` follow the `below_content()` slot. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply. Fields you place in a slot still belong to the surrounding form.

<DynamicSetting language="rust" methods="above_label() below_label() before_label() after_label() above_content() below_content() before_content() after_content()" expressions="none" />

## Adding extra HTML attributes to an entry

You may pass extra HTML attributes to the element around an entry's value using the `extra_attributes()` method. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```rust
use filament::infolists::TextEntry;

TextEntry::new("slug")
    .extra_attributes([("title", "URL slug")])
```

Calling `extra_attributes()` again replaces the previous attributes. Use `merge_extra_attributes()` to add to them instead.

<DynamicSetting language="rust" methods="extra_attributes()" expressions="none" />

### Adding extra HTML attributes to the entry wrapper

You may pass extra HTML attributes to the wrapper around the entry's label and content using the `extra_entry_wrapper_attributes()` method, which also has a merging variant, `merge_extra_entry_wrapper_attributes()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("slug")
    .extra_entry_wrapper_attributes([("class", "components-locked")])
```

<DynamicSetting language="rust" methods="extra_entry_wrapper_attributes()" expressions="none" />
