---
title: Infolists
---

## Introduction

Entries display read-only values in a [schema](../schemas/overview), on their own or alongside fields and layout components. To display a status or boolean, use an [icon entry](icon-entry). To display a swatch or palette, use a [color entry](color-entry). To display images, such as avatars, use an [image entry](image-entry). To display a collection or related records, or to preview a repeater, use a [repeatable entry](repeatable-entry). To display named values, such as metadata, use a [key-value entry](key-value-entry).

`TextEntry` displays a labelled value as plain text. Its name is a dot-separated path into the schema's JSON subject, with zero-based list indices:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use serde_json::json;

Schema::new([TextEntry::new("customer.contacts.0.display_name")])
    .subject(json!({
        "customer": { "contacts": [{ "display_name": "Ada" }] }
    }))
```

The entry displays “Ada” under “Display name”. When an entry needs a [component key](../schemas/overview#setting-component-keys), for example for slots, polling or lazy loading, it uses its name. Use `key()` to distinguish it from another component with the same key.

A segment such as `01` selects an object key, not a list item. `TextEntry::new()` panics on names with blank segments, or that generate a blank label, such as `___`.

An entry selects a string, number, boolean or `null`, or a [list of them](text-entry#listing-multiple-values), and selecting an object fails the request. Filament sends only that value to the browser, so authorize access before returning data.

Integers outside JavaScript's safe range reach the browser as strings, but callbacks receive the integer through `context.entry_state()`.

A fixed or callback `hidden()` or `visible()` keeps the entry out of the browser, but an expression only hides it there. Neither authorizes access to data.

<DynamicSetting language="rust" methods="hidden() visible()" expressions="browser" />

## Sharing a subject and nesting entries

To share a JSON value across a schema's components, use `subject()`. `state_path()` scopes a layout's entries and fields, and `inline_label(true)` on a schema puts labels beside values:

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

The paths combine, so the inner name reads `account.contacts.0.name`, “Ada”. Callbacks still receive the whole subject.

A new subject starts lookups at its root. A schema with its own subject reads from it, even inside a [form preview](#showing-entries-alongside-fields), unless you also call `from_state(true)` on that schema.

A slot adds its name to the path. A form starts fresh, even inside a section, so bind its subject on the form or its schema.

`inline_label(false)` overrides an inherited `true`. `without_subject()` clears the subject.

## Reading a resource record

Use `get_record_subject()` to share one authorized lookup across the entries in a schema. Declare [relationships](../tables/overview#displaying-data-from-relationships) on the resource and include the paths you need in its readable attributes:

```rust
use filament::Schema;
use filament::infolists::TextEntry;
use filament::resources::{Attribute, Resource};

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .relationships((Project::organization, Project::tasks))
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::budget),
            Attribute::new("organization.slug"),
            Attribute::new("tasks.title"),
        ])
}

fn details(projects: &Resource<Project, User>, id: u64) -> Schema {
    Schema::new([
        TextEntry::new("name"),
        TextEntry::new("organization.slug"),
        TextEntry::new("tasks.title"),
    ])
        .subject(projects.get_record_subject(id))
}
```

Register the resource on the page's panel. A missing or unauthorized record returns a 404. For [verified middleware access](../resources/overview#reading-records-with-a-verified-membership), use `get_record_subject_from_extension()` instead.

The first rendered entry that needs the record loads it. `tasks.title` lists the titles of the project's tasks in one lookup. A list holds one value per related record, including blank ones, so a [`state()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. `TextEntry` leaves blank items out.

Fixed values and entries reading form state don't load the record unless you request attributes with `requires()`. Entries inside a lazy schema wait until that schema loads.

### Loading attributes for a calculation

Use `requires()` to select the readable attributes a calculation needs. Read them as JSON through `context.subject::<Value>()`:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use serde_json::{Value, json};

use crate::models::Project;

TextEntry::new("funded")
    .requires([Project::budget])
    .state(|context: Context| async move {
        let project = context.subject::<Value>()?;

        Ok(json!(project.and_then(|record| record["budget"].as_i64()).map(|budget| budget > 0)))
    })
```

<DynamicSetting language="rust" methods="requires()" expressions="none" />

Without `requires()`, a state callback receives all readable attributes. Use `without_requires()` to restore that behavior.

## Setting defaults and placeholders

`state()` sets an entry's value instead of looking it up, without writing to the form. `default()` sets it when the state is missing or blank, and `placeholder()` displays text when there's still no value:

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

Even `state(Value::Null)` skips the lookup, and `0` and `false` count as values. Callbacks such as `tooltip()` read the value with `context.entry_state()`, including a default but not a placeholder.

<DynamicSetting language="rust" methods="state() default()" expressions="browser" />

<DynamicSetting language="rust" methods="placeholder() tooltip()" expressions="browser" />

`state()` and `default()` callbacks return a `serde_json::Value`.

## Reading a subject and related data

An entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. Each segment selects a key or list index of a `serde_json::Value` subject, and a missing path doesn't fall back to a parent subject or the form.

For a model or other struct, read its properties in a `state()` callback, since an entry doesn't load a record or follow a relationship. You may also bind a subject to a layout or entry with a resolver. Here `customer_details()` receives a `Subject::of::<Customer>()` whose resolver [authorizes access](../forms/subjects#resolving-and-authorizing-an-existing-record), and an entry shows the customer's contact:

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
        .resolve_using(|context| async move {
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

The entry's callbacks read the contact with `context.subject()` and the customer with `context.parent_subject()`, while siblings still see the customer. Load the related data you need in the resolver to avoid a query per entry.

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

A [repeater](../forms/repeater)'s items inherit the surrounding subject, so return a `Schema` with its own `subject()` from the repeater's `schema()` callback to display a different one per item. Item keys and form values come from the browser, so they don't prove access.

## Loading entry state lazily

Use `lazy_loaded_state()` to show the label immediately and load an expensive value when it scrolls into view:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use laravel::OrAbort;
use laravel::http::client;
use serde_json::Value;

TextEntry::new("score")
    .requires(["id"])
    .state(|context: Context| async move {
        let project = context.subject::<Value>()?.or_abort(404)?;
        let report: Value = client::get("https://reports.example.com/score")
            .query([("project", &project["id"])])
            .ensure_successful()
            .await?
            .json()?;

        Ok(report["score"].clone())
    })
    .lazy_loaded_state(true)
    .suffix("%")
```

Pass a callback to `lazy_loaded_state()` to defer the value only when it returns `true`. Use `lazy_loaded_state(false)` to load the value immediately and clear its group and result key.

<DynamicSetting language="rust" methods="lazy_loaded_state()" expressions="none" />

Each entry loads independently unless you group it. Users can retry a temporary failure without losing form edits, so loaders must only read data the user can access and never write to the form or database.

Use the subject instead of the deferred value for visibility, labels, actions, conditions, group names and keys. Outside the deferred render, `resolve_state()` returns `null`.

For [resource records](#reading-a-resource-record), declare the attributes your condition, label, group name or result key needs with `requires()`. Filament reads those attributes before loading the value.

### Grouping lazy-loaded entry state

To fetch several values in one request, pass clones of the same `LazyLoadedStateGroup` to each entry's `lazy_loaded_state_group()`. When the first entry comes into view, the group loads its mounted entries in the same page, form or dialog:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use filament::support::state::LazyLoadedStateGroup;
use laravel::OrAbort;
use laravel::http::client;
use serde_json::Value;

let metrics = LazyLoadedStateGroup::new("metrics")
    .state(|context: Context, _| async move {
        let project = context.subject::<Value>()?.or_abort(404)?;

        Ok(client::get("https://reports.example.com/metrics")
            .query([("project", &project["id"])])
            .ensure_successful()
            .await?
            .json::<Value>()?)
    });

TextEntry::new("score")
    .requires(["id"])
    .lazy_loaded_state_group(metrics.clone())
    .suffix("%");

TextEntry::new("rank")
    .requires(["id"])
    .lazy_loaded_state_group(metrics)
    .placeholder("Unranked")
```

Return raw values keyed by entry name, such as `{"score": 92, "rank": null}`. Filament skips individual `state()` callbacks and applies each entry's defaults and formatting. Missing or duplicate keys fail the load. `0`, `false` and `null` are valid results.

Filament checks access to each entry before calling the loader. It rejects the whole request if any entry is missing or no longer accessible, or if the group exceeds 500 entries.

The callback receives the first entry's context and a map of contexts keyed by result key. Use `subject()` to read each entry's record and `requires()` to select the attributes it needs.

Grouping enables lazy loading. You can set a condition with `lazy_loaded_state()` before or after setting the group. `without_lazy_loaded_state_group()` removes the group and keeps any condition you set.

### Grouping entries across records

Inside a [repeatable entry](repeatable-entry), use `lazy_loaded_state_key()` to give each project a unique result key. This key identifies a value in the response, independently of the entry's component key:

```rust
use std::collections::BTreeMap;

use filament::Context;
use filament::infolists::{RepeatableEntry, TextEntry};
use filament::support::state::LazyLoadedStateGroup;
use laravel::OrAbort;
use laravel::http::client;
use serde_json::Value;

let scores = LazyLoadedStateGroup::new("scores")
    .state(|_, records: BTreeMap<String, Context>| async move {
        let projects: Vec<_> = records.into_keys().map(|id| ("projects[]", id)).collect();

        Ok(client::get("https://reports.example.com/scores")
            .query(projects)
            .ensure_successful()
            .await?
            .json::<Value>()?)
    });

RepeatableEntry::new("projects")
    .schema([
        TextEntry::new("name"),
        TextEntry::new("score")
            .lazy_loaded_state_group(scores)
            .lazy_loaded_state_key(|context: Context| async move {
                let project = context.subject::<Value>()?.or_abort(404)?;

                match &project["id"] {
                    Value::String(id) => Ok(id.clone()),
                    Value::Number(id) => Ok(id.to_string()),
                    _ => Err(laravel::abort(404)),
                }
            }),
    ])
```

Return one score per project ID. `LazyLoadedStateGroup::new()` accepts a fixed name or a closure evaluated for each entry. `without_lazy_loaded_state_key()` restores the entry's name as its result key.

<DynamicSetting language="rust" methods="lazy_loaded_state_key()" expressions="none" />

For lists that can change between requests, use JSON items with an `id` or a unique result key for each record.

## Reusing a value in callbacks

`resolve_state(&context)` calculates an entry's value in the current scope, including its default. Here other callbacks use clones of the entry to hide an unassigned plan and add support instructions:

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

It doesn't render the entry, check its visibility or authorize access. Keep the calculation read-only, and use `context.entry_state()` instead in the entry's own presentation callbacks.

In a repeater's `deletable()` and `cloneable()` callbacks, `resolve_state(&context)` uses each item's schema settings.

## Presenting the value

`label()` replaces the label generated from the name's last segment. `hidden_label(true)` hides it visually but keeps it for screen readers, and `inline_label(true)` puts it beside the value:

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

To align the value, use `align_start()` (the default), `align_center()`, `align_end()`, `align_left()`, `align_right()`, `align_justify()` or `align_between()`, or pass an `Alignment` variant to `alignment()`. The shortcuts take no argument, so use `alignment()` for a callback or expression. `open_url_in_new_tab(true)` opens the link in a new tab, and `false` undoes any of these flags.

`url()` links the value or placeholder. The browser allows relative, HTTP(S), `mailto:` and `tel:` links. Check the destination before linking to user-provided URLs. Don't put essential information only in a tooltip.

<DynamicSetting language="rust" methods="label() hidden_label() inline_label() alignment() tooltip() url() open_url_in_new_tab()" expressions="browser" />

`tooltip()` shows only on a value. To show a tooltip on the placeholder, use `empty_tooltip()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("nickname")
    .placeholder("None")
    .empty_tooltip("Customers can add a nickname from their profile.")
```

<DynamicSetting language="rust" methods="empty_tooltip()" expressions="browser" />

### Running an action when an entry is clicked

Use `action()` to run an [action](../actions/overview) when a value is clicked. In a list, each value runs the same action unless it has a `url()`, which takes precedence:

```rust
use filament::actions::Action;
use filament::infolists::TextEntry;
use filament::schemas::Method;
use serde::de::IgnoredAny;

TextEntry::new("status")
    .action(Action::new("change_status").action(Method::write(
        |_, _: IgnoredAny| async { Ok("Changed") },
    )))
```

An entry's actions are keyed by its name, so give entries with the same name different `key()`s if both have actions.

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

Entries don't add form state, so they aren't validated or saved.

### Previewing the form's state

To preview what the user types without a server request, use `from_state(true)` on a schema:

```rust
use filament::forms::{Form, TextInput};
use filament::infolists::TextEntry;
use filament::schemas::Section;
use filament::Schema;
use serde_json::{Value, json};

let preview = Schema::new([
    TextEntry::new("city")
        .default("Unknown"),
])
    .from_state(true);

Form::new("edit")
    .subject(json!({ "address": { "city": "Bath" } }))
    .fill_using(|context| async move {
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

The first entry reads the subject and keeps showing “Bath”, while the preview follows the field. A preview reads only declared fields sent to the browser, never the subject, and treats lists and objects as missing.

In callbacks that build the schema or decide visibility, `resolve_state()` treats a `from_state(true)` lookup as missing, so read the form with `context.get("city")` instead. There, an expression in `state()` or `default()` can also read server-only fields, so don't send the result to the browser unless the user may see it.

### Calculating state in the browser

Expressions in `state()` and `default()` calculate a preview in the browser without `live()` or `from_state()`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```rust
use filament::expression::{state, when};
use filament::infolists::TextEntry;

TextEntry::new("delivery")
    .state(when(state("city").is("York"), Some("Local"), None))
    .default(when(state("city").is("Bath"), "Courier", "Standard"))
```

Every branch of a browser expression, and any fixed default it uses, reaches the browser, so keep private calculations in callbacks.

### Updating an entry from a live field

`state()` and `default()` callbacks run only on the server, so the entry updates when a [live field](../forms/live-updates) renders the form again. Here the label follows an expression in the browser, and the summary follows a callback:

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

Each entry slot accepts plain text, an [`HtmlString`](../schemas/primes#rendering-html), a component, a list of these, a `Schema` or a closure returning any of these:

```rust
use filament::Schema;
use filament::infolists::TextEntry;

TextEntry::new("contact")
    .key("contact")
    .state("Ada")
    .below_label("Primary contact")
    .after_content(Schema::end("Available on weekdays"))
```

To empty a slot, use its remover, such as `without_below_label()`.

The slots are `above_label()`, `before_label()`, `after_label()` and `below_label()` around the label, and `above_content()`, `before_content()`, `after_content()` and `below_content()` around the value. Components passed to `schema()` follow `below_content()`. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply, and fields in a slot still belong to the surrounding form.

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
