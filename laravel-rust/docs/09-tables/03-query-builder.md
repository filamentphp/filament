---
title: Query builder
---

## Introduction

Add `QueryBuilder` to an existing table's `filters()` to let users combine rules with AND and OR. For example, they can find projects whose name contains “migration” or whose status starts with “open”:

```rust
use filament::query_builder::TextConstraint;
use filament::resources::filters::QueryBuilder;

use crate::models::Project;

let filter: QueryBuilder = QueryBuilder::new()
    .constraints([
        TextConstraint::new(Project::name),
        TextConstraint::new(Project::status),
    ]);
```

Each constraint must target an attribute the caller can view without a record on this table or API list. Filament omits unavailable constraints and rejects submitted rules that use them.

Use direct attributes only. Relationship paths such as `owner.name` and JSON paths such as `metadata->code` aren't supported.

Users can add, edit, clone and delete rules and nested groups. **Apply filters** updates the results and shows a summary of the applied rules. Removing the indicator clears the whole query.

## Inferring constraints from attributes

Omit `constraints()` to offer text constraints for readable model attributes with a known string type and no options. Pass typed columns such as `Project::name` so Filament can recognize `String` and `Option<String>`:

```rust
use filament::resources::filters::QueryBuilder;
use filament::tables::{Table, TextColumn};

use crate::models::Project;

Table::new()
    .columns([TextColumn::new(Project::name)])
    .filters([QueryBuilder::new()])
```

Use `constraints()` to replace inference, including for columns declared by name alone. To use an [attribute](../resources/attributes)'s label and view rules, pass its enum variant to `TextConstraint::from_attribute()`.

## Using text constraints

Users can check whether the text contains, starts with, ends with or equals a value, or choose the opposite of each operator. Filament trims the search text and treats `%` and `_` literally.

Search text can't contain null bytes or produce a pattern longer than 50,000 bytes after escaping and adding wildcards.

Inferred text constraints also offer **Is blank** and **Is filled**. Use `nullable(true)` to add these operators to an explicit constraint. Blank means `null` or an empty string, so `0` counts as filled:

```rust
use filament::query_builder::{Constraint, TextConstraint};

let name: Constraint = TextConstraint::new("name")
    .nullable(true);
```

`nullable()` also accepts a callback receiving the caller.

## Limiting the size of the rule tree

By default, Filament allows 50 rules across all groups and 5 levels of groups, counting the outer group as level 1. The server rejects queries that exceed either limit:

```rust
use filament::resources::filters::QueryBuilder;

let filter: QueryBuilder = QueryBuilder::new()
    .max_rules(10)
    .max_nesting_depth(2);
```

Both limits accept a callback receiving the caller. Use `without_max_rules()` or `without_max_nesting_depth()` to restore the corresponding default.

## Grouping constraints

Use `group()` to group constraints in the picker:

```rust
use filament::query_builder::TextConstraint;
use filament::resources::filters::QueryBuilder;

use crate::models::Project;

let filter: QueryBuilder = QueryBuilder::new()
    .constraints([
        TextConstraint::new(Project::name)
            .group("Project"),
        TextConstraint::new(Project::status)
            .group("Project"),
    ]);
```

## Customizing constraint names and labels

The constraint's name identifies it in submitted rules. Use `attribute()` when it differs from the column, `label()` to change the picker label and `attribute_label()` to change the label in summaries:

```rust
use filament::query_builder::{Constraint, TextConstraint};

use crate::models::Project;

let title: Constraint = TextConstraint::new("title")
    .attribute(Project::name)
    .label("Project title")
    .attribute_label("Title");
```

`attribute()` also accepts a callback receiving the caller and returning a field name or typed column. Use `without_attribute()` to target the constraint's own name again.

`attribute_label()` also accepts a callback receiving the caller and an `&OperatorContext` for each applied rule. Use `without_attribute_label()` to restore the picker label in summaries.

<DynamicSetting language="rust" methods="label()" expressions="server" />

## Customizing the constraint icon

Use `icon()` to change the constraint's icon:

```rust
use filament::Heroicon;
use filament::query_builder::{Constraint, TextConstraint};

use crate::models::Project;

let name: Constraint = TextConstraint::new(Project::name)
    .icon(Heroicon::DocumentText);
```

Use `without_icon()` to remove the icon.

<DynamicSetting language="rust" methods="icon()" expressions="server" />

## Overriding the default operators

Use `operators()` to replace the available operators. Use `push_operators()` to append operators or `unshift_operators()` to put them first:

```rust
use filament::query_builder::{Constraint, EqualsOperator, OperatorContext, StartsWithOperator, TextConstraint};

use crate::models::{Project, User};

let status: Constraint<User> = TextConstraint::new(Project::status)
    .operators([
        EqualsOperator::new(),
        StartsWithOperator::new()
            .label(|_: &User, rule: &OperatorContext| {
                if rule.is_inverse { "Does not begin with" } else { "Begins with" }.to_owned()
            }),
    ]);
```

Use `hidden()` or `visible()` on an operator to control whether users can select it or submit it. Each accepts a boolean or a callback receiving the caller.

## Creating custom constraints and operators

Use `operators()` on a `Constraint` to define its operators. Use `form()` to collect settings with [filter fields](filters#using-a-custom-filter-form), `query()` to apply the rule and `summary()` to describe it in the indicator:

```rust
use filament::forms::TextInput;
use filament::query_builder::{Constraint, Operator, OperatorContext};

use crate::models::{Project, User};

fn status() -> Constraint<User> {
    Constraint::new(Project::status)
        .operators([
            Operator::new("matches")
                .label(|_: &User, rule: &OperatorContext| {
                    if rule.is_inverse { "Does not match" } else { "Matches" }.to_owned()
                })
                .form([
                    TextInput::new("value")
                        .required(true)
                        .trim(true),
                ])
                .query(|_, column, rule| {
                    let matches = column.eq(rule.settings["value"].as_str().unwrap());
                    if rule.is_inverse { !matches } else { matches }
                })
                .summary(|_: &User, rule: &OperatorContext| {
                    let comparison = if rule.is_inverse { "does not match" } else { "matches" };
                    format!("Status {comparison} {}", rule.settings["value"].as_str().unwrap())
                }),
        ])
}
```

Both directions use the same settings form. `column` is the qualified column expression and `rule.settings` contains the validated form values. `rule.constraint`, `rule.attribute` and `rule.operator` identify the constraint, resolved field and operator.

Use `without_form()` to remove the settings form and `without_summary()` to restore the operator's default summary.

<DynamicSetting language="rust" methods="form()" expressions="none" />

An operator's `base_query()` replaces its `query()` for that rule and returns a scoped model builder instead of a condition.

Use `without_query()` or `without_base_query()` to remove the respective callback.

When adding `IsFilledOperator` to a custom constraint on a numeric column, use `cast_to_string(true)` so zero counts as filled:

```rust
use filament::query_builder::{Constraint, IsFilledOperator};

use crate::models::Project;

let budget: Constraint = Constraint::new(Project::budget)
    .operators([
        IsFilledOperator::new()
            .cast_to_string(true),
    ]);
```

## Passing rules to the API

Declare the attributes and filter on the [resource list](../resources/overview#filtering-and-sorting-a-list) you expose through the [API](../resources/api):

```rust
use filament::resources::{Attribute, RecordList, Resource};
use filament::resources::filters::QueryBuilder;

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::status),
        ])
        .list(RecordList::new()
            .filters([QueryBuilder::new()]))
        .api(true)
}
```

Send the following JSON as the URL-encoded value of `filter[queryBuilder]`. Each group needs a `boolean` of `and` or `or` and a non-empty `rules` array:

```json
{
    "boolean": "or",
    "rules": [
        { "constraint": "name", "operator": "contains", "settings": { "text": "migration" } },
        { "constraint": "status", "operator": "startsWith", "settings": { "text": "open" } }
    ]
}
```

The text operators are `contains`, `startsWith`, `endsWith` and `equals`. Append `.inverse` to negate an operator. `isFilled` and `isFilled.inverse` (blank) take no settings.

The OpenAPI parameter's `x-constraints` lists the constraints and operator names available to the caller, without the `.inverse` suffix.

With `paginate()`, pass the group as a `serde_json::Value` to `.filter("queryBuilder", group)`. To change the filter name, use `QueryBuilder::named("search")` and send `filter[search]` instead.

## Filtering other data sources

For [your own records](overview#supplying-your-own-records), define constraints explicitly and apply `options.filters["queryBuilder"]` in `records()`. Filament passes the same groups with validated settings and adds the resolved `attribute` to each rule. It doesn't run the operators' database callbacks.
