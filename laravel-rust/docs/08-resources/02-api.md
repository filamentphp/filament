---
title: Resource API
---

## Enabling the API

Pass the [record attribute enum's variants](attributes) to `attributes()` and call `api(true)` to expose individual records and the default list, if it has one. The API is off by default and requires an authenticated user.

A [resource backed by a data source](data-sources#using-a-source-as-a-resource) exposes only its supported reads. Each [write](data-sources#writing-through-a-source) needs both a provider callback and a registered action.

```rust
use filament::resources::Resource;
use laravel::Enum;

use crate::attributes::{Order, OrderAttribute};
use crate::models::User;

Resource::<_, User>::new(Order::query)
    .attributes(OrderAttribute::VARIANTS)
    .api(true)
```

By default, the API returns every variant the caller may [view](attributes#restricting-access-to-an-attribute) both without a record and on the individual record. You may also [declare attributes manually or with a callback](overview#restricting-attributes).

Without `attributes()`, `api(true)` registers no read, create or update routes, even for named lists. You may still expose delete and other actions. To publish keys alone, keep the declaration and use [`only([])`](#choosing-attributes-and-lists).

For example, register `staff_panel::<ApiTokens>(projects())` as a service provider, using the resource from the overview and your application's `RequestGuard`. Register `ApiTokens` in Laravel's service container:

```rust
use filament::Panel;
use filament::resources::Resource;
use laravel::auth::{Authenticate, RequestGuard};

use crate::models::{Project, User};

fn staff_panel<ApiTokens: RequestGuard<User = User>>(projects: Resource<Project, User>) -> Panel {
    Panel::new("staff")
        .pages([])
        .api_middleware(Authenticate::via::<ApiTokens>())
        .resources([projects.api(true)])
}
```

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. On a panel with [tenancy](../panels/tenancy), the URL includes the tenant the same way page URLs do, such as `GET /api/staff/{tenant}/projects`. An unknown tenant, or one the user can't access, returns 404. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list names.

Configure your guard in `api_middleware()` for JSON:API authentication errors. Laravel's global and API group middleware run first and format their own errors.

Filament requires an authenticated user before running the panel's shared `middleware()`. The panel's access and email verification requirements still apply.

For a [resource scoped to a verified membership](overview#reading-records-with-a-verified-membership), use `api_from_extension(true)` instead. Middleware must verify the authenticated user's membership and insert it into the request extensions. A missing membership returns `403`, including for the whole OpenAPI document.

## Updating existing resources

The API and OpenAPI document no longer inherit table columns, aggregates, filters, sorting or page sizes. If you relied on the table, declare the attributes on the resource and move shared [list settings](overview#filtering-and-sorting-a-list) to `list()`.

If you already declare attributes, check for fields your table omitted. Use `only()` to exclude private fields and [table aggregates](../tables/overview#displaying-data-from-relationships) such as `tasks_count` that don't exist on the model. Direct calls to `find()` and `paginate()` still use [table defaults](../tables/overview#inferring-resource-attributes-and-lists).

## Choosing attributes and lists

Pass a closure to `api()` to enable the API and adjust its settings. After [defining the `active` list](overview#defining-named-lists), publish it alongside the default routes and keep `budget` out of API responses even for staff who can see it in the panel:

```rust
use filament::resources::{Api, Resource};

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(|api: Api<User>| {
        api.lists(["active"])
            .only([Project::name, Project::status])
    })
}
```

`only()` limits the result, search, groupings, attribute sorts and exact-match filter targets, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `only([])` for keys alone or `without_only()` to remove the API restriction.

`only()` and `readable()` don't limit [named conditions](../tables/filters), which can query hidden attributes, so register them only for callers who may filter by them. Enable one with `?filter[featured]=true` or pass its form values with `?filter[cost][from]=0&filter[cost][until]=60`.

Only named lists you pass to `lists()` get routes. Use `record(false)` to disable lookups and `default_list(false)` to disable the default list independently. Pass `Api::new()` with new settings to replace the current ones or `false` to disable all routes.

## Customizing individual routes

Use `record_only()` to select attributes for individual lookups and `default_list()` to customize the collection. For example, if the resource includes `budget`, return it on the detail route and omit it from both lists:

```rust
use filament::resources::{Api, RecordList, Resource};

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(
        Api::new()
            .record_only((Project::name, Project::status, Project::budget))
            .default_list(
                RecordList::new()
                    .only([Project::name, Project::status])
                    .paginated([25, 50])
                    .default_pagination_page_option(25),
            )
            .lists(["active"])
            .modify_list_using("active", |_, list| list.only([Project::name])),
    )
}
```

`modify_list_using()` changes a named route without publishing it. Each route starts from the resource's own list, so changing the default API list leaves named lists, tables and direct calls to `paginate()` unchanged.

The resource's access rules, explicit list restrictions and API-wide `only()` still apply. If you remove a configured default page size, choose another with `default_pagination_page_option()`.

If an API route redeclares a named condition from an explicit resource list, Filament keeps the original query and form. Omit the condition from the route's `filters()` to exclude it.

For caller-specific settings, `default_list()` and `modify_list_using()` accept callbacks receiving the caller and a fresh `RecordList`. Filament runs the callback when it reads that list over HTTP or describes it in OpenAPI:

```rust
use filament::resources::{Api, RecordList};

use crate::models::{Project, User};

Api::new()
    .default_list(|user: &User, list: RecordList<User>| {
        if user.editor {
            list.only([Project::name, Project::status])
        } else {
            list.only([Project::name])
        }
    })
```

Use `without_record_only()`, `default_list(true)` or `without_modify_list_using("active")` to restore the corresponding defaults.

## Creating, updating and deleting records

Register the actions on the resource and enable each route separately. Registering an action or enabling reads alone doesn't enable writes.

The [order model](attributes#defining-attributes) requires `total`, `status`, `notes`, `country` and `city` on create. The action sets `total` because callers can't.

```rust
use filament::actions::{CreateAction, DeleteAction, EditAction};
use filament::resources::{Api, Resource};
use laravel::Enum;

use crate::attributes::{Order, OrderAttribute};
use crate::models::User;

let create = CreateAction::new()
    .mutate_data_using(|_, mut data| async move {
        data.set(Order::total, 0)?;
        Ok(data)
    });

Resource::<_, User>::new(Order::query)
    .attributes(OrderAttribute::VARIANTS)
    .actions([&create, &EditAction::new(), &DeleteAction::new()])
    .api(Api::new()
        .create(true)
        .update(true)
        .delete(true))
```

Filament runs the registered `create`, `edit` and `delete` actions with the authenticated user and current tenant. [Authorize each operation](overview#authorizing-resource-access) before enabling it. Editing also requires permission to view the record. Deleting doesn't.

Put shared rules on the action or the attribute. Form fields and attribute read permissions don't [restrict writable attributes](#restricting-writable-attributes).

`Attribute::new(Order::total)` allows updates by default. Use `Attribute::from_attribute(OrderAttribute::Total)` to apply the variant's access checks and validation rules. Declare custom types through an [attribute enum](attributes).

Send `Content-Type: application/vnd.api+json` and `Accept: application/vnd.api+json`. To create an order, send `POST /api/staff/orders`:

```json
{
    "data": {
        "type": "orders",
        "attributes": { "status": "pending", "notes": "", "country": "GB", "city": "Leeds" }
    }
}
```

To change just the status, send `PATCH /api/staff/orders/42`. Match the URL's key with a string `id`:

```json
{ "data": { "type": "orders", "id": "42", "attributes": { "status": "paid" } } }
```

If the action [requires a read identifier](#rejecting-stale-records), copy `data.meta.readIdentifier` from the last read into `meta.readIdentifier` alongside `data`.

Create returns `201` and update returns `200`, with the saved record in `data` if you can still view it. The same attribute restrictions apply as when [reading a record](#reading-a-record). Send `DELETE /api/staff/orders/42` without a body unless you need `meta`. A successful delete returns `200` with `meta.outcome` set to `success`.

For a [retryable](#checking-a-retryable-action) create or delete action, send `meta.requestId` alongside `data` or on its own for delete. Repeating the same request returns the receipt instead of the saved record. For example, check a create with `GET /api/staff/orders/actions/create/results/{requestId}`.

Install the [receipts migration](../actions/overview#retrying-an-action-safely) and check the caller in `authorize_result_using()`. Create receives `ResultContext<'_, ()>`. Delete receives `ResultContext<'_, Order>` and the record may be missing after deletion.

### Restricting writable attributes

Create and update accept declared attributes the caller may [update](attributes#restricting-access-to-an-attribute), independently of view permission. For models, string-only declarations, primary keys and tenant ownership columns aren't writable. For a [data source](data-sources#writing-through-a-source), you may also declare a writable attribute by name, such as `Attribute::new("name")`. JSON:API reserves `id` and `type`.

Use `create_only()` and `update_only()` to narrow the attributes independently, by field name or typed column. `only()` and `record_only()` restrict reads only.

```rust
use filament::resources::Api;

use crate::attributes::Order;
use crate::models::User;

Api::<User>::new()
    .create(true)
    .create_only(["notes", "status", "country", "city"])
    .update(true)
    .update_only([Order::status])
```

Pass `[]` to accept no attributes or use `without_create_only()` or `without_update_only()` to remove the restriction. Pass `false` to `create()`, `update()` or `delete()` to disable a route.

### Handling write errors

A malformed document or a missing or non-string `PATCH` ID returns `400`. A `type` or string `id` that doesn't match the URL returns `409`.

An unknown, forbidden or invalid attribute rejects the entire write with `422`. Use `errors[].source.pointer`, such as `/data/attributes/status`, to associate each message with an attribute. Show errors without a pointer on the whole request.

`meta.outcome` is `rejected` when the write was refused. A missing record returns `404` and a stale identifier returns `409`. If the outcome is `unknown` or the connection drops, check the record or the [retryable action's result](#checking-a-retryable-action) before trying again.

## Exposing a record action

Call `api(true)` on a [shared action](../actions/overview#sharing-an-action-across-interfaces) as well as its resource. For example, add a refund to the [scoped](overview#restricting-records) `orders` resource on the `staff` panel to expose `POST /api/staff/orders/{key}/actions/refund`:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::resources::Resource;
use laravel::validation::InvalidInput;

use crate::models::User;

fn expose(orders: Resource<Order, User>) -> Resource<Order, User> {
    let refund = Action::new("refund")
        .schema([
            TextInput::new("amount")
                .integer()
                .min_value(1)
                .required(true),
            TextInput::new("reason")
                .required(true),
        ])
        .handler(refund_order)
        .api(true);

    orders
        .actions([&refund])
        .api(true)
}

#[laravel::model::model]
struct Order { id: u64, organization_id: u64, refundable_cents: i64, refund_reason: String }

#[derive(serde::Deserialize)]
struct Refund { amount: i64, reason: String }

async fn refund_order(user: &User, mut order: Order, input: Refund) -> laravel::Result<()> {
    if !user.editor || user.organization_id != order.organization_id {
        return Err(laravel::abort(403));
    }
    if !(1..=order.refundable_cents).contains(&input.amount) {
        return Err(InvalidInput::new().with("amount", "Enter a refundable amount.").into());
    }
    if input.reason.trim().is_empty() {
        return Err(InvalidInput::new().with("reason", "Enter a reason.").into());
    }

    let remaining = order.refundable_cents - input.amount;
    order.update()
        .refundable_cents(remaining)
        .refund_reason(input.reason)
        .await?;
    Ok(())
}
```

Authorize the refund and check the refundable balance in `refund_order()`. The API skips the button's authorization, confirmation, hooks, rate limit, notifications and redirects.

Send `Content-Type: application/vnd.api+json` and `Accept: application/vnd.api+json`. For a refund of 2,500 cents, send:

```json
{
    "meta": {
        "input": { "amount": 2500, "reason": "Damaged item" }
    }
}
```

By default, the API uses the registered action's fields, server validation and submission transformations. Changes to that schema also affect the API. Customizing a button copy doesn't change the route. Pass `api(false)` before registration to remove exposure and reset the action's API settings.

### Mapping inputs and results

Use `input()` to rename fields and map validation errors back to the request. List every field once. Use `result_using()` to return only information the caller may see. Without it, the handler's return value stays on the server.

For example, if your handler returns a receipt, pass the following `ActionApi` to `api()` instead of `true`:

```rust
use filament::actions::ActionApi;
use serde_json::json;

struct Receipt {
    id: String,
    sent: bool,
}

fn refund_api<Input>() -> ActionApi<Input, Receipt> {
    ActionApi::new()
        .input([("amount_cents", "amount"), ("reason", "reason")])
        .result_using(|context, receipt: &Receipt| {
            if !receipt.sent {
                context.partial_success("Refund issued. Receipt not sent.")?;
            }

            Ok(json!({"refund_id": receipt.id}))
        })
}
```

An error on `amount` returns `422` with `errors[0].source.pointer` set to `/meta/input/amount_cents`. Errors without a matching input apply to the whole action.

Use `input_using()` to validate and map an independent request, including for an action without a UI. Supply this callback for dynamic schemas, layouts, hidden inputs, uploads or collections instead of inferring fields:

```rust
use filament::actions::ActionApi;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::Value;

#[derive(Deserialize)]
struct Refund {
    amount: i64,
    reason: String,
}

fn refund_api<Output>() -> ActionApi<Refund, Output> {
    ActionApi::new()
        .input_using(|_, input| async move {
            let amount = input.get("amount_cents")
                .and_then(Value::as_i64)
                .filter(|amount| *amount > 0)
                .ok_or_else(|| InvalidInput::new().with("amount_cents", "Enter a positive amount."))?;
            let reason = input.get("reason")
                .and_then(Value::as_str)
                .filter(|reason| !reason.trim().is_empty())
                .ok_or_else(|| InvalidInput::new().with("reason", "Enter a reason."))?;

            Ok(Refund { amount, reason: reason.to_owned() })
        })
}
```

Use `without_input()` to restore inferred fields or `without_result_using()` to keep the result private.

### Describing inputs and results

The [OpenAPI document](#generating-an-openapi-document) describes each exposed action. Filament infers `meta.input` from the fixed settings of the action's fields under their names in `input()`, such as types, required fields, text lengths, number bounds and options. A setting from a callback or expression, such as options that depend on another field, leaves that part of the field unrestricted. Filament can't infer a custom field's value, so the document accepts any value for it unless you use `input_schema()`.

For text fields such as `Textarea`, Filament includes `maxLength` when you set a fixed limit. It includes `minLength` only for required fields, since optional fields accept an empty string or `null`.

Use `input_schema()` to describe input you validate with `input_using()`, and `result_schema()` to describe what `result_using()` returns. Each takes a whole JSON Schema. For example, if the refund form collects a decimal amount such as `12.50`, the API can still accept integer cents:

```rust
use filament::actions::{Action, ActionApi};
use filament::forms::TextInput;
use filament::resources::Resource;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Value, json};

use crate::models::User;

fn expose(orders: Resource<Order, User>) -> Resource<Order, User> {
    let refund = Action::new("refund")
        .schema([
            TextInput::new("amount")
                .numeric()
                .min_value(0.01)
                .prefix("$")
                .required(true),
        ])
        .handler(refund_order)
        .api(
            ActionApi::new()
                .input_using(|_, input| async move {
                    let cents = input.get("amount_cents")
                        .and_then(Value::as_i64)
                        .filter(|cents| *cents >= 1)
                        .ok_or_else(|| InvalidInput::new().with("amount_cents", "Enter a positive amount."))?;

                    Ok(Refund { amount: format!("{}.{:02}", cents / 100, cents % 100) })
                })
                .input_schema(json!({
                    "type": "object",
                    "properties": {
                        "amount_cents": {
                            "type": "integer",
                            "minimum": 1,
                            "description": "The amount to refund, in cents."
                        }
                    },
                    "required": ["amount_cents"]
                }))
                .result_using(|_, receipt: &Receipt| Ok(json!({"refund_id": receipt.id})))
                .result_schema(json!({
                    "type": "object",
                    "properties": {"refund_id": {"type": "string"}},
                    "required": ["refund_id"]
                })),
        );

    orders
        .actions([&refund])
        .api(true)
}

#[laravel::model::model]
struct Order { id: u64, organization_id: u64 }

#[derive(Deserialize)]
struct Refund { amount: String }

struct Receipt { id: String }

async fn refund_order(user: &User, order: Order, input: Refund) -> laravel::Result<Receipt> {
    if !user.editor || user.organization_id != order.organization_id {
        return Err(laravel::abort(403));
    }

    // Issue the refund for `input.amount`, such as "12.50".
    Ok(Receipt { id: format!("refund-{}", order.id) })
}
```

A description never validates a request or checks permissions. Filament still validates and maps the input, and your handler still authorizes the refund.

To describe structured input, such as the line items a repeater collects, nest arrays and objects. For example, accept a list of products and quantities:

```rust
use filament::actions::ActionApi;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct LineItem { product_id: u64, quantity: u32 }

#[derive(Deserialize)]
struct LineItems { items: Vec<LineItem> }

fn line_items_api<Output>() -> ActionApi<LineItems, Output> {
    ActionApi::new()
        .input_using(|_, input| async move {
            let invalid = || InvalidInput::new().with("items", "Enter each product and a quantity of at least 1.");
            let input: LineItems = serde_json::from_value(Value::Object(input)).map_err(|_| invalid())?;
            if input.items.is_empty() || input.items.iter().any(|item| item.quantity == 0) {
                return Err(invalid().into());
            }

            Ok(input)
        })
        .input_schema(json!({
            "type": "object",
            "properties": {
                "items": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "properties": {
                            "product_id": {"type": "integer"},
                            "quantity": {"type": "integer", "minimum": 1}
                        },
                        "required": ["product_id", "quantity"]
                    },
                    "minItems": 1
                }
            },
            "required": ["items"]
        }))
}
```

Without `input_schema()`, input from `input_using()` is described as any object. Without `result_using()`, the document describes no result. Use `without_input_schema()` or `without_result_schema()` to restore these defaults.

Use `result_schema()` only with `result_using()` on an action that isn't [retryable](#checking-a-retryable-action). A retryable action describes the record attributes that `result_data_using()` may return. An action that can [accept background work](#checking-background-work) also documents the `202` response and the record attributes its results route may return.

### Rejecting stale records

Use `read_identifier_using()` to choose which changes invalidate a read. Return a string or integer. For example, invalidate a refund when the refundable balance changes:

```rust
use filament::resources::Resource;
use laravel::model::model;

use crate::models::User;

#[model]
struct Order {
    id: u64,
    refundable_cents: i64,
}

fn versioned(orders: Resource<Order, User>) -> Resource<Order, User> {
    orders.read_identifier_using(|order| order.refundable_cents)
}
```

Copy `data.meta.readIdentifier` from the record response into `meta.readIdentifier` beside `input`. The identifier belongs to the caller, panel, tenant, resource and record.

Add `.requires_read_identifier(true)` after `.handler(refund_order)` before registration to require an identifier for every caller. The button then sends it automatically. Pass `false` before registration to make it optional again.

When an identifier is required or supplied, Filament locks the scoped model and checks the identifier inside the write transaction. An [approved request](#running-an-approved-action) can supply the identifier for you. For a data source, Filament reads the record again without a SQL lock or transaction. Check the revision in the provider when saving.

A missing required identifier or a string that no longer matches returns `409`. A non-string returns `400`. Read the record again and review the change before submitting a new request.

### Handling the outcome

Read `meta.outcome` before acting on `meta.result`. A normal return reports `success`. Validation errors and stale reads report `rejected`.

The API runs the handler in a transaction on the record's database connection. Returning `InvalidInput` rolls back writes on that connection, not external effects such as payments.

In `result_using()`, use `context.failure(message)` if nothing completed, `context.partial_success(message)` if only some work completed, or `context.unknown(message)` if you can't confirm what happened. Return `Value::Null` to omit `meta.result`. Reporting an outcome doesn't undo the handler's writes or a refund sent to a payment provider.

```json
{
    "meta": {
        "outcome": "partialSuccess",
        "message": "Refund issued. Receipt not sent.",
        "result": { "refund_id": "rf_123" }
    }
}
```

If the response is lost, unreadable or reports `unknown`, check the result before continuing. Never automatically repeat an uncertain write. A later `404` doesn't tell you whether the first attempt succeeded.

### Running an approved action

For an action that [requires approval](../actions/approvals#running-an-approved-action), send the approved request's ID as `meta.approvalId`, with the same input the reviewer approved:

```json
{
    "meta": {
        "approvalId": "9b2f6c1e-4d3a-4f7b-8e21-5c0d9a7b3f64",
        "input": { "amount": 2500, "reason": "Damaged item" }
    }
}
```

You can omit `meta.approvalId` if `authorize_direct_run_using()` allows a direct run. Filament checks this permission on retries too, and always checks an approval you supply.

If the approval already covers a read identifier, you can omit `meta.readIdentifier`. If you supply one, it must match the approved identifier.

A missing required approval, a pending, rejected or replaced approval, or a different record or input returns `409` before the handler starts. Reusing an approval for a new execution also returns `409`. The response reports `rejected`, with the reason in `detail`:

```json
{
    "meta": { "outcome": "rejected" },
    "errors": [{ "status": "409", "detail": "This request is awaiting approval." }]
}
```

Only the original requester may use an approval, and only in the originating panel, even when [sharing approvals across panels](../actions/approvals#sharing-approvals-across-panels). Other users receive `403`.

The API doesn't create requests. [Request approval](../actions/approvals#requesting-approval) with `request_approval()` or the action's modal in the same panel and tenant.

### Checking a retryable action

For a [retryable action](../actions/overview#retrying-an-action-safely), generate a unique `meta.requestId` before the first POST. Omit it for ordinary actions. For example, send this to `POST /api/staff/orders/42/actions/refund`:

```json
{
    "meta": {
        "requestId": "refund-2026-84",
        "input": { "amount_cents": 5000, "reason": "Damaged item" }
    }
}
```

If you lose the response, call `GET /api/staff/orders/actions/refund/results/refund-2026-84` as the same user in the same panel and tenant. Filament checks `authorize_result_using()` and separately rechecks any approval requirement. A `200` with `meta.outcome` set to `unknown` means you should check again later.

Repeating the same POST returns the receipt without running the handler again. Reuse the original `meta.requestId` and any `meta.approvalId` and `meta.readIdentifier` you sent. Changing the record, input or read identifier with the same request ID returns `409`.

For synchronous actions, both responses use `result_data_using()` for `meta.result`, restricted to declared attributes still readable through the API. Without an attribute declaration, the receipt omits `meta.result`. `result_using()` can set the outcome, but its message and return value aren't saved.

A stale read or invalid input rejected before the handler starts leaves a `failure` receipt. An error once the handler starts leaves the outcome `unknown`, even if the database transaction rolls back.

## Checking background work

When a handler [starts background work](../actions/overview#starting-background-work), the POST returns `202` with a server-generated request ID, or the original `meta.requestId` for a retryable action:

```json
{
    "meta": {
        "outcome": "accepted",
        "requestId": "archive-2026-84"
    }
}
```

Call `GET /api/staff/projects/actions/archive/results/archive-2026-84` with the same credentials and tenant to check the result without submitting again. The response is `200` with `meta.outcome` set to `accepted` until the worker reports an outcome. `meta.result` includes only the values the worker published that you can still read through the API.

## Offering records to agents

[Resource tools](../panels/agents#offering-resource-tools) let an agent read, list, create and update records with these settings, even without API routes. Each tool takes the matching route's query parameters as nested arguments, such as `filter.status` and `page.number`, and returns the same document.

## Generating an OpenAPI document

Add `open_api(true)` to the `staff` panel to register `GET /api/staff/openapi.json`. Fetch the [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0.html) document as `application/json` with the same credentials you use for the API:

```rust
use filament::Panel;
use filament::resources::Resource;
use laravel::auth::{Authenticate, RequestGuard};

use crate::models::{Project, User};

fn staff_panel<ApiTokens: RequestGuard<User = User>>(projects: Resource<Project, User>) -> Panel {
    Panel::new("staff")
        .pages([])
        .api_middleware(Authenticate::via::<ApiTokens>())
        .resources([projects.api(true)])
        .open_api(true)
}
```

Pass `staff_projects(projects)` to `staff_panel()` to use the API restrictions above. On a panel with tenancy, fetch the document from the tenant's URL, such as `GET /api/staff/{tenant}/openapi.json`. The document describes the caller's read routes, attributes, filters, sorts, groupings and page sizes, and the [input and result](#describing-inputs-and-results) of actions exposed with `api(true)`. It doesn't include the resource's create, update or delete routes. Enabling the document doesn't enable any reads or actions.

Filament checks resource access and resolves settings, including select filter options, without running the resource query. Your callbacks may still query the database.

### Generating TypeScript types

Save the document as `openapi.json` using an account with the same permissions as your client. Keep the file private to that audience. For example, use [openapi-typescript](https://openapi-ts.dev/) to generate types for the available requests and responses:

```bash
npx openapi-typescript openapi.json -o api.d.ts
```

### Describing an attribute

Filament uses each attribute's type, nullability, enum values, fixed option keys and `description()` in the OpenAPI document. It leaves unknown types unrestricted. Use `attribute_schema()` to override the inferred schema:

```rust
use filament::resources::{Api, Resource};
use serde_json::json;

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(|api: Api<User>| {
        api.lists(["active"])
            .only([Project::name, Project::status])
            .attribute_schema(Project::status, json!({
                "type": "string",
                "enum": ["open", "closed"],
                "description": "The project status."
            }))
    })
}
```

You may also pass the Rust field name, such as `"status"`. Use `without_attribute_schema(Project::status)` to restore the inferred schema.

This only describes the response. It doesn't expose the attribute or validate its values. Use `readable()` to restrict access, since Filament can't inspect Serde exclusions without a record.

### Documenting authentication

Filament can't infer a security scheme from middleware. Add `modify_open_api_using()` to the panel above to describe your existing guard or change the API version:

```rust
use filament::Panel;
use serde_json::json;

Panel::new("staff")
    .open_api(true)
    .modify_open_api_using(|_request, mut document| {
        document["info"]["version"] = json!("2.0.0");
        document["components"]["securitySchemes"]["token"] = json!({
            "type": "http",
            "scheme": "bearer"
        });
        document["security"] = json!([{"token": []}]);

        document
    })
```

The callback runs synchronously. For caller-specific changes, have middleware insert the verified membership into the request and read it with `request.extension::<Membership>()`.

Use `without_modify_open_api_using()` to remove the callback.

## Reading a record

Send `Accept: application/vnd.api+json` and the credentials your guard expects. For example, `GET /api/staff/projects/3` returns this [JSON:API 1.1](https://jsonapi.org/format/1.1/) document:

```json
{
    "data": {
        "type": "projects",
        "id": "3",
        "attributes": { "name": "Elm", "status": "open" }
    }
}
```

JSON:API reserves `type` for the resource slug and `id` for the record key as a string. API slugs must start and end with a letter or digit. Filament omits columns named `type` or `id` and attributes with invalid [member names](https://jsonapi.org/format/1.1/#document-member-names) from `attributes`. You may still sort or filter by them when the list allows it and the query name is valid.

## Selecting fields

Use `fields[projects]=name,status` on a lookup or list to request specific attributes. Filament ignores unknown field names and returns only attributes you can read. Invalid names and fieldsets for other resource types return `400`. Use `fields[projects]=` for an empty `attributes` object.

Selecting fields doesn't change search, filters, sorting, grouping or pagination. With the [status filter](overview#filtering-and-sorting-a-list), `GET /api/staff/projects?filter[status]=open&fields[projects]=name` filters by status without returning it.

## Filtering records

The [query builder](../tables/query-builder#passing-rules-to-the-api) accepts JSON in `filter[queryBuilder]`. Each rule must target an attribute available to the caller on this list.

Use `filter[featured]=true` to enable a [named condition](../tables/filters). For a custom filter form, send each field separately, such as `filter[cost][from]=30&filter[cost][until]=60`. Table defaults don't apply to API requests.

For a multiple select, repeat the field name with `[]`, such as `filter[cost][status][]=open&filter[cost][status][]=closed`. OpenAPI describes this parameter as an array.

Unknown fields, invalid values, repeated scalar parameters and mixing scalar and array values for the same field return `400`. You also can't mix `filter[cost]` with `filter[cost][from]`.

## Reading a list

This example assumes the `active` route exposes `name` and `status`, allows sorting by name and filtering by status, and uses `paginated([2, 5])`. With those settings, `GET /api/staff/projects/lists/active?filter[status]=open&sort=name&page[number]=2&page[size]=2` returns:

```json
{
    "data": [
        { "type": "projects", "id": "5", "attributes": { "name": "Oak", "status": "open" } },
        { "type": "projects", "id": "8", "attributes": { "name": "Oak", "status": "open" } }
    ],
    "meta": { "page": 2, "perPage": 2, "total": 4 }
}
```

Pass each parameter once. Use `sort=name` for ascending order or `sort=-name` for descending order. You may request one sort at a time. Pages start at 1.

The API also offers [named sorts](overview#defining-a-named-sort) defined on the resource list, such as `sort=-status_then_name`. Sorts defined only on the table stay out of the API.

`only()` can't tell which fields a sort query uses. If an ordering could reveal restricted values, limit the API list's choices with `sorts()` and choose a safe `default_sort()` too.

Set the [pagination mode](overview#choosing-a-pagination-mode) on the resource list or the API route. With simple pagination, `meta.hasMore` replaces `meta.total`.

With cursor pagination, `meta.previousCursor` and `meta.nextCursor` replace `meta.page` and `meta.total`. Pass a non-null cursor as `page[cursor]` instead of `page[number]`, keeping the same list, `searchTerm`, `columnSearches`, filters, sort and page size. An invalid cursor returns `400`.

### Grouping records

Use `groups()` on the resource list to let API clients [group records](../tables/grouping). An API route can narrow those choices, but can't add groupings or inherit them from a table.

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::Direction;

RecordList::<User>::new()
    .groups([Project::status])
    .default_group(Project::status)
    .default_group_direction(Direction::Desc)
```

Pass `groupBy=status` for ascending order or `groupBy=-status` for descending order. For a relationship, use the declared path, such as `groupBy=organization.name`.

Omit `groupBy` to use the list's default. To clear the grouping instead, send `groupBy=`.

`GET /api/staff/projects?groupBy=status&sort=name&fields[projects]=name` sorts projects by name within each status. Each record includes `meta.group` even though `attributes` omits `status`:

```json
{
    "type": "projects",
    "id": "3",
    "attributes": { "name": "Elm" },
    "meta": { "group": { "id": "status", "key": "open", "title": "open" } }
}
```

Identify a group by its `id` and nullable `key`. Use `title` and the optional `description` for display. Pagination counts records, so a group may span pages.

An unavailable grouping, including one requested with cursor pagination, returns `400` with `errors[0].source.parameter` set to `groupBy`.

### Summarizing records

API clients may request the list's [summaries](../tables/summaries) by ID. Pass `summaries[all]` for all matching records, `summaries[page]` for the current page and `summaries[groups]` for each group on the page, as comma-separated IDs:

`GET /api/staff/orders?groupBy=status&summaries[all]=total_sum&summaries[groups]=total_sum,total_count` returns raw values in `meta.summaries`:

```json
{
    "meta": {
        "summaries": {
            "all": { "total_sum": 650 },
            "groups": [
                { "id": "status", "key": "paid", "values": { "total_sum": 400, "total_count": 2 } }
            ]
        }
    }
}
```

A group's values cover all its records, even when it spans pages. A request for a summary the caller can't read, or for a scope the list doesn't show, returns `400` with `errors[0].source.parameter` set to that parameter, such as `summaries[all]`. Simple and cursor pagination only offer `summaries[all]` when the list [summarizes all records](../tables/summaries#choosing-which-summaries-to-show), and cursor pagination doesn't offer `summaries[groups]`.

### Searching and sorting by attribute

Lists use the attributes marked `searchable(true)` and `sortable(true)` on the enum or [resource](overview#restricting-attributes). For example, `GET /api/staff/orders?searchTerm=London&sort=-total` searches the city and sorts by highest total first.

Search, sorting and attribute filters can reveal values hidden on individual records. To prevent this, [deny access to the attribute](attributes#restricting-access-to-an-attribute) when there's no record too.

Use `searchable(false)` to override a variant's setting, or `searchable(|user: &User| user.editor)` to allow only editors to search that attribute. OpenAPI lists `searchTerm` only when the caller has a searchable attribute on that list.

Each word must match at least one searchable attribute. Use double quotes for a phrase, as in `searchTerm=%22New%20York%22`. `%` and `_` match literally. If you supply more than 50 terms, Filament searches for the entire trimmed string instead.

### Choosing which attributes to search

Use `searchable()` on the resource's `RecordList` to replace the default attributes for `searchTerm`. Use `individually_searchable()` to allow separate searches by attribute. Neither changes the [table search](../tables/overview#searching-records):

```rust
use filament::resources::RecordList;

use crate::attributes::Order;

fn orders<A>() -> RecordList<A> {
    RecordList::new()
        .searchable([Order::city])
        .individually_searchable(["number"])
}
```

With a readable `number` attribute, `GET /api/staff/orders?searchTerm=London&columnSearches[number]=123` matches orders whose city contains `London` and whose number contains `123`. Send each search once. An unsupported search, a search on a record lookup, a null character or more than 1,000 characters in one search returns `400`.

Pass `[]` to disable a search. Use `without_searchable()` or `without_individually_searchable()` to restore the inherited settings. By default, no attribute can be searched individually.

The list's `only()` and the API's `only()` limit the built-in searches. API list settings can only narrow the resource's search targets. A client may leave a searched attribute out of `fields`.

Use `split_search_terms(false)` on the list to match each input as one phrase. To replace the general search, pass `search_using()` a [query callback](../tables/overview#customizing-the-search-query) on a list with searchable attributes. Use `without_search_using()` to restore the inherited or built-in query.

Only search attributes the caller may access in your custom query.

<DynamicSetting language="rust" methods="split_search_terms()" expressions="none" />

## Handling errors

Missing authentication returns `401`. A panel or list denial normally returns `403`, unless the policy specifies a different status. Unknown paths, missing records and denied lookups return `404`. An unsupported method on a registered path returns `405`.

An incompatible `Accept` header returns `406`. Unsupported JSON:API parameters or extensions in `Content-Type` return `415`.

Invalid or unsupported query parameters, including `include`, return `400`. For example, requesting `sort=budget` when the API excludes it returns:

```json
{
    "errors": [
        {
            "status": "400",
            "title": "Invalid selection.",
            "source": { "parameter": "sort" }
        }
    ]
}
```
