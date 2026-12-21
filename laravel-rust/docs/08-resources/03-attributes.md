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
    country: String,
    city: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum OrderAttribute {
    Total,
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
            Self::Country => Attribute::new(Order::country),
            Self::City => Attribute::new(Order::city)
                .depends_on([Order::country])
                .searchable(true),
        }
    }
}
```

With `laravel::Enum` in scope, use `OrderAttribute::VARIANTS` to list the fields. Each `rules()` call adds rules. `authorize_view()` and `authorize_update()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions and validate input.** Defining attributes doesn't configure components or replace `filament::resources::Attribute` in the [resource API](api).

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
