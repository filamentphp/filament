---
title: Export action
---

## Exporting records

Use `ExportAction` to export records from a page or table. Users choose CSV or XLSX, select columns and edit the headings before starting the export.

Set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an authenticated panel. Configure an asynchronous queue and run `cargo run -- queue:work`.

Configure [panel authentication](../panels/authentication) with `can_access_panel()`. The worker reloads the requesting user and checks panel access and any required email verification, but doesn't run HTTP middleware, including panel and tenant middleware.

The first response confirms that Filament accepted the request. When the file is ready, the user can download it from the notification bell.

## Defining export columns

Implement `Exporter` and return the columns in the order they should appear in the file. This example uses the `Order` model from the [record attributes guide](../resources/attributes):

```rust
use filament::actions::exports::{ExportColumn, Exporter};
use laravel::OrAbort;
use serde_json::json;

use crate::attributes::{Order, OrderAttribute};

#[derive(Clone, Copy)]
struct OrderExporter;

impl Exporter<Order> for OrderExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![
            ExportColumn::new(Order::id)
                .label("Order"),
            ExportColumn::from_attribute(OrderAttribute::Status),
            ExportColumn::new(Order::total)
                .format_state_using(|_, state| async move {
                    let cents = state.as_f64().or_abort(422)?;
                    Ok(json!(format!("{:.2}", cents / 100.0)))
                }),
        ]
    }
}
```

`from_attribute()` inherits the attribute's label, option or enum labels and view rules. `new(Order::status)` uses the stored value without looking up an attribute case.

<DynamicSetting language="rust" methods="label()" expressions="server" />

Filament omits inaccessible columns and rechecks panel, tenant, page, resource and record access in the worker. A value hidden for an individual record leaves an empty cell. Only calculate values from data the user may read.

## Exporting from a page

Use `for_user()` with the panel's authenticated user model to place an action directly on a page. On a standalone page, Filament starts with the exporter's model query:

```rust
use filament::actions::exports::Exporter;
use filament::actions::ExportAction;
use filament::{Context, Page};
use crate::attributes::Order;
use crate::models::User;

fn reports(exporter: impl Exporter<Order>) -> laravel::Result<Page> {
    let export = ExportAction::new()
        .exporter(exporter)
        .modify_query_using(|_, query| query.filter(Order::status.eq("sent")))
        .for_user::<User>()?
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some_and(|user| user.is_admin))
        });

    Ok(Page::new("reports")
        .content([export]))
}
```

Authorize the action and restrict the query to orders the caller may export. A standalone export doesn't inherit a resource's access rules. On a tenant panel, use `scope_model_to_tenant::<Order>()` to restrict orders to the current tenant.

## Adding the actions to a table

On a table, `ExportAction` exports all pages of the filtered query in the current sort order. Add `ExportBulkAction` to offer **Export selected** when the user [selects records](../tables/actions):

```rust
use filament::actions::exports::Exporter;
use filament::actions::{ExportAction, ExportBulkAction};
use filament::tables::{Table, TextColumn};
use crate::attributes::Order;
use crate::models::User;

fn sent_orders(exporter: impl Exporter<Order> + Copy) -> laravel::Result<Table> {
    Ok(Table::new()
        .query(Order::query().filter(Order::status.eq("sent")))
        .columns([TextColumn::new(Order::id).sortable(true)])
        .toolbar_actions([
            ExportAction::new()
                .exporter(exporter)
                .for_user::<User>()?,
            ExportBulkAction::new()
                .exporter(exporter)
                .for_user::<User>()?,
        ]))
}
```

On a [resource table](../tables/overview#displaying-a-resource-table) or resource page for the exporter's model, `for_user()` automatically applies the resource's query, record permissions and readable attributes. You may also register the actions with `actions()` and place them using `action()`:

```rust
use filament::actions::exports::Exporter;
use filament::actions::{ExportAction, ExportBulkAction};
use filament::resources::Resource;
use filament::tables::TextColumn;
use filament::Page;

use crate::attributes::{Order, OrderAttribute};
use crate::models::User;

fn orders(exporter: impl Exporter<Order> + Copy) -> laravel::Result<(Resource<Order, User>, Page)> {
    let export = ExportAction::new()
        .exporter(exporter);
    let selected = ExportBulkAction::new()
        .exporter(exporter);
    let orders = Resource::new(Order::query)
        .actions([&export, &selected])
        .table(|table| table
            .columns([
                TextColumn::new(Order::id)
                    .sortable(true),
                TextColumn::from_attribute(OrderAttribute::Status),
            ]));

    let table = orders.get_table()
        .toolbar_actions([
            orders.action("export")?,
            orders.action("exportSelected")?,
        ]);
    let page = Page::new("orders")
        .content([table]);

    Ok((orders, page))
}
```

Call `orders(OrderExporter)` and register the returned resource and page on the same panel. Set `exporter()` and any other options, such as [`modal()`](modals), before registering each action on the resource.

## Exporting selected records

**Export** saves the applied filters and searches, ignoring the selection. The worker runs the query again, so the file may include new matches.

**Export selected** saves the selected keys across pages, excluding deselected records and new matches. Each action queues one job that reads the current record values.

## Choosing the default columns

Use `enabled_by_default(false)` to leave a column unchecked. Use `hidden(true)` or `visible(false)` to remove it from the available columns:

```rust
use filament::actions::exports::ExportColumn;

ExportColumn::new("notes")
    .enabled_by_default(false)
```

<DynamicSetting language="rust" methods="enabled_by_default() hidden() visible()" expressions="server" />

Use `enable_visible_table_columns_by_default(true)` to preselect only visible table columns that are enabled by default. Use `column_mapping_columns()` to arrange the choices in two columns instead of one on large screens:

```rust
use filament::actions::ExportAction;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .enable_visible_table_columns_by_default(true)
    .column_mapping_columns(2)
```

<DynamicSetting language="rust" methods="enable_visible_table_columns_by_default() column_mapping_columns()" expressions="server" />

### Disabling column selection

Use `column_mapping(false)` to skip the picker and export all available columns, even those with `enabled_by_default(false)`. If you also use `enable_visible_table_columns_by_default(true)`, Filament exports only the columns it would preselect:

```rust
use filament::actions::ExportAction;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .column_mapping(false)
```

<DynamicSetting language="rust" methods="column_mapping()" expressions="server" />

## Calculating and formatting values

Use `state()` to calculate a value and `format_state_using()` to change its presentation. Use `default()` for blank values:

```rust
use filament::actions::exports::ExportColumn;
use filament::Context;
use laravel::OrAbort;
use serde_json::json;

use crate::attributes::Order;

ExportColumn::new("destination")
    .state(|context: Context| async move {
        let order = context.subject::<Order>()?.or_abort(404)?;
        Ok(json!(format!("{}, {}", order.city, order.country)))
    })
```

<DynamicSetting language="rust" methods="state() default()" expressions="server" />

Filament writes booleans as `1` or `0`, except in [JSON lists](#exporting-lists).

### Limiting text and adding a prefix or suffix

Use `limit()` to shorten text by character count or `words()` to limit the number of words. Filament applies limits after formatting, then adds `prefix()` and `suffix()` to nonblank values:

```rust
use filament::actions::exports::ExportColumn;

ExportColumn::new("notes")
    .limit(100);

ExportColumn::new("instructions")
    .words(10);

ExportColumn::new("domain")
    .prefix("https://")
    .suffix("/orders");
```

<DynamicSetting language="rust" methods="limit() words() prefix() suffix()" expressions="server" />

## Exporting lists

Filament formats each item separately and joins them with a comma and a space. Use `separator()` to split a string into items, `distinct_list(true)` to remove duplicates or `list_as_json(true)` to write a JSON array in one cell:

```rust
use filament::actions::exports::ExportColumn;

ExportColumn::new("tags")
    .separator("|")
    .distinct_list(true)
    .list_as_json(true)
```

<DynamicSetting language="rust" methods="separator() distinct_list()" expressions="server" />

## Exporting related data

For an `Order` model with `customer` and `order_products` [relationships](../tables/overview#displaying-data-from-relationships), allow them with `relationships((Order::customer, Order::order_products))` on the query table or resource. On a resource table, only relationships allowed by the resource are available.

Use dot notation for a single related value, such as `ExportColumn::new("customer.name")`, or a list of values, such as `ExportColumn::new("order_products.quantity")`. Scope each relationship to records the user may read, since Filament doesn't apply another resource's view policy.

### Aggregating relationships

Use `counts()` to count order lines or `exists()` to check for any lines. To summarize their quantities, pass the relationship and a field name or typed column to `sum()`, `avg()`, `min()` or `max()`:

```rust
use filament::actions::exports::ExportColumn;

use crate::models::{Order, OrderProduct};

ExportColumn::new("lines_count")
    .counts(Order::order_products);

ExportColumn::new("has_lines")
    .exists(Order::order_products);

ExportColumn::new("total_quantity")
    .sum(Order::order_products, "quantity");

ExportColumn::new("average_quantity")
    .avg(Order::order_products, OrderProduct::quantity);

ExportColumn::new("smallest_quantity")
    .min(Order::order_products, OrderProduct::quantity);

ExportColumn::new("largest_quantity")
    .max(Order::order_products, OrderProduct::quantity);
```

To [filter an aggregate](../tables/overview#counting-relationships), use `counts_where()`, `exists_where()`, `sum_where()`, `avg_where()`, `min_where()` or `max_where()` with the query callback last.

Resource exports use the resource's [relationship query permissions](../tables/overview#querying-relationships-without-per-record-serde-checks), including any exceptions to Serde checks.

If the resource declares readable attributes, include the related paths and aggregate names you want to export. If the table uses an aggregate, define it on the export column too, or Filament omits the column rather than reading a stored field with the same name.

## Choosing the file formats

By default, users choose between CSV and XLSX, with CSV preselected. Pass `formats()` the allowed formats in a list, with the default first:

```rust
use filament::actions::ExportAction;
use filament::actions::exports::ExportFormat;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .formats([ExportFormat::Xlsx, ExportFormat::Csv])
```

<DynamicSetting language="rust" methods="formats()" expressions="server" />

## Configuring the file

Filament uses the default filesystem disk, falling back to `local` if the default is `public`. Use `file_disk()` to choose a private disk accessible to both the worker and the web application.

The default file name is the model's table name with underscores replaced by hyphens. Pass `file_name()` a relative name without the extension and `csv_delimiter()` a single ASCII character instead of the default comma:

```rust
use filament::actions::ExportAction;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .file_disk("reports")
    .file_name("order-report")
    .csv_delimiter(';')
```

<DynamicSetting language="rust" methods="file_disk() file_name() csv_delimiter()" expressions="server" />

Only the user who requested the file may download it through Filament. Keep the disk private and set a retention policy for completed files.

## Preserving exact values in CSV files

Filament prefixes formula-like CSV headings and values with an apostrophe. For machine imports, you may disable this protection for a column's values:

```rust
use filament::actions::exports::ExportColumn;

ExportColumn::new("phone")
    .prevent_formula_injection(false)
```

Never open unprotected, untrusted CSV values in a spreadsheet. Headings stay protected, and XLSX always stores literal text.

<DynamicSetting language="rust" methods="prevent_formula_injection()" expressions="none" />

In a callback, use `context.subject::<Order>()?` to read the current record. Pass `true` to restore protection.

## Limiting the number of rows

Use `max_rows()` to reject an export if its query matches too many records, before Filament excludes individual records the user cannot view. Use `chunk_size()` to change how many records Filament reads at a time, from the default of 100:

```rust
use filament::actions::ExportAction;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .max_rows(5000)
    .chunk_size(250)
```

<DynamicSetting language="rust" methods="max_rows() chunk_size()" expressions="server" />

## Restricting the query

Use `modify_query_using()` to narrow the records further. The worker passes the original page's query string to your callback through `context.request()`:

```rust
use filament::actions::ExportAction;

use crate::attributes::Order;

ExportAction::<Order>::new()
    .modify_query_using(|_, query| query.filter(Order::status.eq("paid")))
```

## Setting defaults on the exporter

Override `formats()` to offer only CSV by default for every action using this exporter. Filament calls the exporter's `modify_query()` before the action's `modify_query_using()` callback:

```rust
use filament::actions::exports::{ExportColumn, ExportFormat, Exporter};
use laravel::db::Builder;

use crate::attributes::Order;

#[derive(Clone, Copy)]
struct PaidOrderExporter;

impl Exporter<Order> for PaidOrderExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![ExportColumn::new(Order::id), ExportColumn::new(Order::total)]
    }

    fn formats(&self) -> Vec<ExportFormat> {
        vec![ExportFormat::Csv]
    }

    fn modify_query(&self, query: Builder<Order>) -> Builder<Order> {
        query.filter(Order::status.eq("paid"))
    }
}
```

You may also override `file_disk_name(&self) -> String`, `file_name(&self) -> String` and `csv_delimiter(&self) -> char`. File settings and formats on an action take precedence over the exporter's defaults.

## Passing options to the exporter

Return extra fields from `options_form_components()` on the exporter. Use `options()` on the action for fixed values that take precedence over submitted options. Read them with `context.arguments()` in a column callback.

<DynamicSetting language="rust" methods="options()" expressions="server" />

## Customizing the completion notification

Override `completed_notification_title(&self) -> String` or `completed_notification_body(&self, rows: usize) -> String` in your `Exporter` implementation to change the notification text. Filament passes the number of exported records to the body method and appends the download link.
