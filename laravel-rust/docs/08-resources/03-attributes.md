---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings struct or data object in a separate enum. Derive `laravel::Enum` and implement `filament::Attributes`. To use model columns, enable Filament's `database` feature and a Laravel database driver:

```rust
use filament::{Attribute, Attributes};
use laravel::auth::Access;
use laravel::model::model;
use laravel::validation::Rule;

#[model]
struct Order {
    id: u64,
    total: i64,
    status: String,
    notes: String,
    country: String,
    city: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
pub enum OrderAttribute {
    Total,
    Status,
    Notes,
    Country,
    City,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Total => Attribute::new(Order::total)
                .label("Order total")
                .rules([Rule::required(), Rule::min_value(0)])
                .authorize_update(Access::deny("Change the line items instead."))
                .sortable(true)
                .description("Amount in cents"),
            Self::Status => Attribute::new(Order::status)
                .options([("pending", "Pending"), ("paid", "Paid")]),
            Self::Notes => Attribute::new(Order::notes)
                .label("Delivery notes")
                .rules([Rule::max_length(500)]),
            Self::Country => Attribute::new(Order::country),
            Self::City => Attribute::new(Order::city)
                .depends_on([Order::country])
                .searchable(true),
        }
    }
}
```

With `laravel::Enum` in scope, use `OrderAttribute::VARIANTS` to list the fields. Each `rules()` call adds rules. `authorize_view()` and `authorize_update()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions, including on components built from attributes.** Defining attributes doesn't replace `filament::resources::Attribute` in the [resource API](api).

<DynamicSetting language="rust" methods="label() options()" expressions="server" />

<DynamicSetting language="rust" methods="rules() sortable() searchable() description() authorize_view() authorize_update()" expressions="none" />

## Inferring field types and options

A model column preserves its typed persistence binding, even when the database column has another name. For settings and data objects, pass a field reference instead:

```rust
use filament::Attribute;

struct Settings {
    default_country: Option<String>,
}

fn default_country() -> Attribute {
    Attribute::field("default_country", |settings: &Settings| &settings.default_country)
}
```

Use `value_type()` and `is_nullable()` to inspect the field. Passing just a name, such as `Attribute::new("total")`, leaves the type unknown.

Filament infers choices for cloneable, serializable Laravel enums that implement `filament::HasLabel`. For a custom field type or an enum without labels, implement `filament::AttributeType`, for example `impl filament::AttributeType for Priority {}`.

Use `options()` to override inferred choices or `without_options()` to restore inference.

## Building components from attributes

Pass a variant to `from_attribute()` to build a field, table column, infolist entry, text filter or select filter with the attribute's field name and settings:

```rust
use filament::forms::{TextInput, Textarea};
use filament::infolists::TextEntry;
use filament::resources::filters::SelectFilter;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

TextInput::from_attribute(OrderAttribute::Total);

Textarea::from_attribute(OrderAttribute::Notes)
    .autosize(true);

Table::new()
    .columns([TextColumn::from_attribute(OrderAttribute::Total)])
    .filters([SelectFilter::from_attribute(OrderAttribute::Status)]);

TextEntry::from_attribute(OrderAttribute::Total);
```

Fields get the attribute's label and rules, and selects and radios get its options, including inferred ones. Callbacks run for each request, as they do when you pass them to the component yourself.

Columns and entries get the attribute's label, and columns are sortable when the attribute's `sortable()` is `true`. A sorting callback isn't copied, so call `sortable()` on the column instead.

Text filters get only the attribute's field name, and select filters also get its options when they're a fixed list of string or integer values without groups, leaving out disabled options. Options callbacks and expressions aren't copied, so call `options()` on the filter instead.

A [named condition](../tables/filters) isn't one attribute, so `Filter` has no `from_attribute()`. A model column keeps its typed binding, as it does when you pass it to `new()`, and `new()` never reads an attribute, even one with the same name.

### Overriding an attribute for one component

Methods you call after `from_attribute()` replace the attribute's setting for that component only. `rules()` and rule methods such as `max_value()` add to the attribute's rules:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

Action::new("refund")
    .schema([
        TextInput::from_attribute(OrderAttribute::Total)
            .label("Refund amount")
            .max_value(100),
    ]);

Table::new()
    .columns([
        TextColumn::from_attribute(OrderAttribute::Total)
            .label("Amount"),
    ]);
```

### Finding the attribute a component was built from

`attribute_case()` returns the attribute that `from_attribute()` built from the variant, or `None` for a component built with `new()`. A field returns it from `base()`:

```rust
use filament::Attribute;
use filament::forms::{Field, TextInput};

use crate::attributes::OrderAttribute;

let total = TextInput::from_attribute(OrderAttribute::Total);

total.base().attribute_case().map(Attribute::name); // Some("total")
```
