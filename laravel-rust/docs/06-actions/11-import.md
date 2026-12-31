---
title: Import action
---

## Importing records

Use `ImportAction` to let users upload a UTF-8 CSV file, match its headings to fields and import the rows in the background. Users can download an example CSV from the dialog.

Enable Filament's `database` feature and set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an [authenticated panel](../panels/authentication) with `can_access_panel()`. Use the default database connection for the imported model and action receipts.

Configure an asynchronous queue and run `cargo run -- queue:work`. The application and worker must share the default filesystem disk for imports and failed rows. Keep it private. If the default is `public`, Filament uses `local` instead.

The picker stores temporary uploads on the private `local` disk. Schedule [temporary file cleanup](../forms/upload-policies#cleaning-up-files) and set a retention policy for failed-row downloads.

## Creating an importer

Implement `Importer` for your model and return one `ImportColumn` for each field users may import. Set `User` to the panel's authenticated model. By default, each row creates a record:

```rust
use filament::actions::imports::{ImportColumn, Importer};
use laravel::validation::Rule;

use crate::models::{Project, User};

struct ProjectImporter;

impl Importer<Project> for ProjectImporter {
    type User = User;

    fn columns(&self) -> Vec<ImportColumn> {
        vec![
            ImportColumn::new(Project::name)
                .label("Project name")
                .required_mapping(true)
                .rules([Rule::required(), Rule::max_length(255)])
                .example("Launch"),
            ImportColumn::new(Project::budget)
                .integer(true)
                .required_mapping(true)
                .rules([Rule::required(), Rule::min_value(0)])
                .example(12000),
        ]
    }
}
```

## Adding the action to a page

Pass your importer to `importer()`. You don't need a resource or table:

```rust
use filament::actions::ImportAction;
use filament::actions::imports::Importer;
use filament::Page;

use crate::models::{Project, User};

fn projects(importer: impl Importer<Project, User = User>) -> Page {
    Page::new("projects")
        .content([
            ImportAction::new()
                .importer(importer),
        ])
}
```

Register `projects(ProjectImporter)` on your panel. On a [resource](../resources/overview) page or table for the importer's model, Filament automatically applies the resource's query and access rules. To use the same rules on a separate page, register the action on the resource and place it using `action()`:

```rust
use filament::actions::ImportAction;
use filament::actions::imports::Importer;
use filament::resources::Resource;
use filament::Page;

use crate::models::{Project, User};

fn projects(importer: impl Importer<Project, User = User>) -> laravel::Result<(Resource<Project, User>, Page)> {
    let import = ImportAction::new()
        .importer(importer);
    let projects = Resource::new(Project::query)
        .actions([&import]);
    let page = Page::new("projects")
        .content([projects.action("import")?]);

    Ok((projects, page))
}
```

Register the returned resource and page on the same panel. You can also pass `projects.action("import")?` to a table's `header_actions()`.

### Naming multiple import actions

The default action key is `import`. If you add multiple imports to the same page or resource, give each a unique key with `key("importProjects")` and use that key in `action()`.

## Matching CSV headings

Filament matches headings by name, label and any additional `guesses()`, ignoring case, spaces, hyphens and underscores. Users can change the matches before importing.

```rust
use filament::actions::imports::ImportColumn;

use crate::models::Project;

ImportColumn::new(Project::name)
    .label("Project name")
    .helper_text("Use the name on the contract.")
    .guesses(["Project", "Title"])
    .required_mapping(true);
```

`required_mapping(true)` requires the user to select a heading. Use `Rule::required()` to require a value in each row. Filament skips validation and filling for unmapped columns.

Use `required_mapping_for_new_records_only(true)` if users may update existing records without this column. A new record without the mapping fails individually.

<DynamicSetting language="rust" methods="label() helper_text() guesses() required_mapping() required_mapping_for_new_records_only()" expressions="server" />

### Providing example CSV data

Use `example_header()` to change a heading in the example file. Pass a single value to `example()` or one value per row to `examples()`:

```rust
use filament::actions::imports::ImportColumn;
use serde_json::json;

use crate::models::Project;

ImportColumn::new(Project::name)
    .example_header("Project")
    .guesses(["Project"])
    .examples(json!(["Launch", "Redesign"]));
```

<DynamicSetting language="rust" methods="example_header() example() examples()" expressions="server" />

## Building a column from an attribute

Use `from_attribute()` to inherit an [attribute](../resources/attributes)'s label, type, conditional validation rules and update restrictions. Explicit casts take precedence. `rules()` replaces earlier column rules, not the attribute's rules:

```rust
use filament::actions::imports::ImportColumn;
use laravel::validation::Rule;

use crate::attributes::OrderAttribute;

ImportColumn::from_attribute(OrderAttribute::Notes)
    .required_mapping(true)
    .rules([Rule::required()]);
```

`new("notes")` doesn't inherit attribute settings. A registered resource's update restrictions still apply.

## Casting and validating values

Filament trims values and converts blank cells to `null`. Use `boolean(true)`, `integer(true)` or `numeric(true)` to cast values before resolving or validating a record:

```rust
use filament::actions::imports::ImportColumn;
use laravel::validation::Rule;

ImportColumn::new("price")
    .numeric(true)
    .numeric_decimal_places(2)
    .rules([Rule::min_value(0)])
    .validation_attribute("unit price");
```

`integer(true)` rounds to the nearest integer without converting large identifiers to floats. Use `numeric(true)` for scientific notation.

Both casts accept amounts like `$1,234.50`. A malformed number like `12-34` fails the row before `resolve_record()` runs.

`boolean(true)` treats `0`, `false`, `no`, `n` and `off` as false.

Use `ignore_blank_state(true)` to keep an existing value when a cell is blank. The blank value still goes through validation.

<DynamicSetting language="rust" methods="boolean() integer() numeric() numeric_decimal_places() ignore_blank_state() validation_attribute()" expressions="server" />

<DynamicSetting language="rust" methods="rules()" expressions="none" />

Use `cast_state_using()` to change a value after the built-in cast. The callback receives the context, cast value and original cell:

```rust
use filament::actions::imports::ImportColumn;
use serde_json::json;

ImportColumn::new("stock")
    .integer(true)
    .cast_state_using(|_, value, _| async move {
        Ok(if value.is_null() { json!(0) } else { value })
    });
```

### Validating an enum

`r#enum()` validates option keys, not their labels. Fixed options also provide example values unless you set `example()` or `examples()`:

```rust
use filament::actions::imports::ImportColumn;
use filament::forms::SelectOption;

ImportColumn::new("status")
    .r#enum([
        SelectOption::new("pending", "Pending"),
        SelectOption::new("paid", "Paid"),
    ]);
```

You may also pass a [callback](../forms/overview#field-callbacks) or a server-side [expression](../schemas/expressions) to `r#enum()`. Filament doesn't evaluate these for the example CSV.

### Handling multiple values in a cell

`multiple()` splits a cell on the given separator. Filament casts each item and removes blank items before applying `nested_recursive_rules()` to each value:

```rust
use filament::actions::imports::ImportColumn;
use laravel::validation::Rule;

ImportColumn::new("ratings")
    .multiple("|")
    .integer(true)
    .nested_recursive_rules([Rule::min_value(1), Rule::max_value(5)]);
```

<DynamicSetting language="rust" methods="multiple()" expressions="server" />

<DynamicSetting language="rust" methods="nested_recursive_rules()" expressions="none" />

## Importing relationships

`relationship()` looks up a `BelongsTo` record by its owner key. Use `relationship_resolve_using()` to match another field or any of several fields:

```rust
use filament::actions::imports::ImportColumn;

use crate::models::{Organization, Project};

ImportColumn::new(Project::sponsor_id)
    .relationship(Project::sponsor)
    .relationship_resolve_using(Organization::slug);
```

A blank cell clears an optional relationship unless you use `ignore_blank_state(true)`. A missing match fails the row. For a custom lookup, pass a callback that receives the context and value and returns an optional model or a list of models. Filament checks the result against the scoped relationship.

Use `multiple()` for a `BelongsToMany` relationship. Filament attaches missing records without detaching existing ones or replacing pivot values:

```rust
use filament::actions::imports::ImportColumn;

use crate::models::{Post, Tag};

ImportColumn::new("tags")
    .multiple("|")
    .relationship(Post::tags)
    .relationship_resolve_using(Tag::name);
```

## Updating existing records

Override `resolve_record()` to return `ImportRecord::Update(record)`, `ImportRecord::Create` or `ImportRecord::Skip`. It runs after casting but before validation. Skipped rows aren't validated.

Use `row.query()` to keep the current tenant and resource scopes. Check for a blank identifier before querying so it can't match another record with a blank identifier.

This example matches projects by name and skips missing projects unless the `createMissing` [option](#passing-options-to-the-importer) is enabled:

```rust
use filament::actions::imports::{ImportColumn, ImportRecord, ImportRow, Importer};
use laravel::validation::Rule;
use serde_json::Value;

use crate::models::{Project, User};

struct ProjectImporter;

impl Importer<Project> for ProjectImporter {
    type User = User;

    fn columns(&self) -> Vec<ImportColumn> {
        vec![
            ImportColumn::new(Project::name)
                .required_mapping(true)
                .rules([Rule::required()]),
            ImportColumn::new(Project::budget)
                .integer(true)
                .required_mapping(true)
                .rules([Rule::required(), Rule::min_value(0)]),
        ]
    }

    async fn resolve_record(&self, row: &ImportRow<Project>) -> laravel::Result<ImportRecord<Project>> {
        let Some(name) = row.data["name"].as_str() else {
            return Ok(ImportRecord::Skip);
        };
        let project = row.query()
            .filter(Project::name.eq(name))
            .first()
            .await?;

        Ok(match project {
            Some(project) => ImportRecord::Update(project),
            None if row.options().get("createMissing").and_then(Value::as_bool) == Some(true) => ImportRecord::Create,
            None => ImportRecord::Skip,
        })
    }
}
```

`row.data` contains the mapped, cast values keyed by importer column name. `row.original_data()` contains the raw cells keyed by CSV heading, including unmapped columns.

Filament locks and checks the selected record again before updating it. If access is denied, the row fails instead of creating a record.

## Passing options to the importer

Return extra fields from `options_form_components()` on the importer as a `Vec<filament::schemas::Component>`. For example, include this checkbox to let users choose whether to create missing projects:

```rust
use filament::forms::Checkbox;
use filament::schemas::Component;

let fields: Vec<Component> = vec![
    Checkbox::new("createMissing")
        .label("Create missing projects")
        .into(),
];
```

Read submitted values from `row.options()` or `context.arguments()` in a column callback. Use `options([("createMissing", false)])` on the action to set fixed values that take precedence over submitted options.

<DynamicSetting language="rust" methods="options()" expressions="server" />

## Customizing how a column fills a record

Use `fill_record_using()` to return field assignments instead of filling the column by name. Use `save_relationships_using()` for work that needs the saved record, available through `context.subject()`:

```rust
use filament::actions::imports::ImportColumn;
use laravel::validation::Rule;
use serde_json::Map;

ImportColumn::new("quantity")
    .integer(true)
    .rules([Rule::required(), Rule::min_value(0)])
    .fill_record_using(|_, value| async move {
        Ok(Map::from_iter([("stock".to_owned(), value)]))
    });
```

## Validating the file and limiting rows

Upload a UTF-8 `.csv` or `.txt` file with or without a byte order mark (BOM). Headings must be nonblank and unique, and each data row must have the same number of cells as the header.

The default upload limit is 12 MiB, with no row limit. Use `file_rules()` to add upload rules and `max_rows()` to limit the number of data rows before dispatch. One queued job reads the file in chunks of 100 rows by default:

```rust
use filament::actions::ImportAction;
use filament::actions::imports::Importer;
use laravel::validation::Rule;

use crate::models::Project;

fn import<I: Importer<Project>>(importer: I) -> ImportAction<Project, I> {
    ImportAction::new()
        .importer(importer)
        .file_rules([Rule::max_kilobytes(2048)])
        .max_rows(5000)
        .chunk_size(250)
}
```

<DynamicSetting language="rust" methods="file_rules()" expressions="none" />

<DynamicSetting language="rust" methods="max_rows() chunk_size()" expressions="server" />

### Choosing the delimiter and header row

Filament detects commas, semicolons, pipes and tabs. Use `csv_delimiter()` to specify a single-byte separator and `header_offset()` to skip records before the headings. The first record has offset `0`:

```rust
use filament::actions::ImportAction;
use filament::actions::imports::Importer;

use crate::models::Project;

fn import<I: Importer<Project>>(importer: I) -> ImportAction<Project, I> {
    ImportAction::new()
        .importer(importer)
        .csv_delimiter(';')
        .header_offset(2)
}
```

Filament adds the same number of records before the headings in the example CSV and the failed-rows CSV.

<DynamicSetting language="rust" methods="csv_delimiter() header_offset()" expressions="server" />

## Running lifecycle hooks

Implement hooks on the importer with `async fn after_save(&self, row: &mut ImportRow<Project>) -> laravel::Result<()>`. They run in this order:

- `before_validate()`, validation, `after_validate()`
- `before_fill()`, filling `row.attributes`, `after_fill()`
- `before_save()`, then `before_create()` or `before_update()`
- Saving the record and relationships, `after_save()`, then `after_create()` or `after_update()`

Use `row.record()` to access the resolved or saved record. Returning an error from a hook rolls back that row, including writes made before an `after_save()` error.

## Reporting failures

The first response confirms acceptance. The database notification shows how many rows were imported, failed and skipped. Only the requester can download failed rows and their errors. Filament protects spreadsheet formulas in downloaded CSVs.

Override `validation_rules()` to customize validation rules, labels and messages. To reject one row with a message, return an error using `filament::actions::imports::RowImportFailed::new()`.

### Marking column data as sensitive

The failed-rows CSV includes unmapped columns. Use `sensitive(true)` to exclude the mapped heading and any headings matching the column's name, label or guesses. Keep confidential values out of custom error messages and logs:

```rust
use filament::actions::imports::ImportColumn;

ImportColumn::new("access_code")
    .sensitive(true);
```

<DynamicSetting language="rust" methods="sensitive()" expressions="server" />

## Customizing the completion notification

Override `completed_notification_title()` or `completed_notification_body()` on your importer to change the notification text.

`modify_completed_notification()` receives the notification after Filament adds any download link, followed by the imported, failed and skipped counts. Return the modified notification.

## Authorizing imports

Use `authorize()` on the action to restrict who may import. The worker reloads the user and rechecks panel, tenant, page and action access without running your HTTP middleware.

Implement `authorize_create()`, `authorize_view()` and `authorize_edit()` on the importer to restrict individual operations, even without a resource. Each receives the authenticated user and returns `laravel::Result<Access>` asynchronously. View and edit also receive the locked record. These decisions can't override resource denials.

On a [tenant panel](../panels/tenancy#scoping-models-to-the-current-tenant), use `scope_model_to_tenant::<Project>()` for each tenant-owned model that a resource doesn't already scope. Include models used in relationship lookups. Unscoped models are shared across tenants.
