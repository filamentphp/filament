---
title: Resource API
---

## Enabling the API

Pass the [record attributes enum](attributes) to `attributes()` and call `api()` to expose individual records and the default list, if it has one. The API is off by default and requires an authenticated user.

```php
use App\Enums\OrderAttribute;
use App\Models\Order;
use Filament\Resources\Resource;

Resource::make(Order::class)
    ->attributes(OrderAttribute::class)
    ->api();
```

By default, the API returns every case the caller can [view](attributes#restricting-access-to-an-attribute) both without a record and on the individual record. To [mix cases with manual attributes](attributes#using-attributes-on-a-resource), use `Filament\Resources\Attribute::fromAttribute()` for each case instead of passing the `Filament\Attribute` returned by `getAttribute()`.

Without an enum or [manual declaration](overview#restricting-attributes), `api()` registers no read, create or update routes, even for named lists. You may still expose delete and other actions. To publish keys alone, keep the declaration and use [`only([])`](#choosing-attributes-and-lists).

For example, register an API-only panel using the `ProjectResource` from the overview and your application's `api` guard:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('staff')
    ->pages([])
    ->apiMiddleware(['auth:api'])
    ->resources([ProjectResource::make()->api()])
    ->register();
```

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. On a panel with [tenancy](../panels/tenancy), the URL includes the tenant the same way page URLs do, such as `GET /api/staff/{tenant}/projects`. An unknown tenant, or one the user can't access, returns 404. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list and action names.

Configure your guard in the `api` middleware group or `apiMiddleware()`. Filament requires an authenticated user before running the panel's shared `middleware()`. The panel's access and email verification requirements still apply. [Restrict the resource query](overview#restricting-records) to the user's verified organization before Filament counts or retrieves records.

If you use custom API authentication middleware alongside shared `auth` middleware, implement `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` on your middleware so Laravel runs it before `auth`.

## Updating existing resources

The API and OpenAPI document no longer inherit table columns, filters, sorting or page sizes. If you relied on the table, declare the attributes on the resource and move any shared [list settings](overview#filtering-and-sorting-a-list) to `configureList()`.

If you already declare attributes, check for fields your table omitted. Use `only()` to exclude private fields and [table aggregates](../tables/overview#displaying-data-from-relationships) such as `tasks_count` that don't exist on the model. Direct calls to `find()` and `paginate()` still use [table defaults](../tables/overview#inferring-resource-attributes-and-lists).

If your resource redeclares the protected `$attributes` property, add `string` to its type to match `Resource`, or use `attributes()` instead.

## Choosing attributes and lists

To configure every registration of `ProjectResource`, override `configureApi()` and call `enabled()`. After [defining the `active` list](overview#defining-named-lists), publish it alongside the default routes and keep `budget` out of API responses even for staff who can see it in the panel:

```php
use Filament\Resources\Api;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->lists(['active'])
        ->only(['name', 'status']);
}
```

`only()` limits the result, search, groupings, attribute sorts and attribute filters, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `only([])` for keys alone or `only(null)` to remove the API restriction.

`only()` and `readable()` don't limit [named conditions](../tables/filters), which can query hidden attributes, so register them only for callers who may filter by them. Enable one with `?filter[featured]=true` or pass its form values with `?filter[cost][from]=0&filter[cost][until]=60`.

The [query builder](../tables/query-builder#passing-rules-to-the-api) accepts JSON in `filter[queryBuilder]`. Each rule must target an attribute available to the caller on this list.

Only named lists you pass to `lists()` get routes. Use `record(false)` to disable lookups and `defaultList(false)` to disable the default list independently.

To adjust the settings for one panel, pass a callback to `api()` before adding the resource to `resources()`:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Resources\Api;

ProjectResource::make()
    ->api(static fn (Api $api) => $api
        ->record(false)
        ->defaultList(false)
        ->lists(['active']));
```

`api()` and the callback form enable the current settings. Pass `Api::make()` with new settings to replace them or `false` to disable all routes. The panel keeps the settings it received at registration.

## Customizing individual routes

Use `recordOnly()` to select attributes for individual lookups and `defaultList()` to customize the collection. For example, if the resource includes `budget`, return it on the detail route and omit it from both lists:

```php
use Filament\Resources\Api;
use Filament\Resources\RecordList;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->recordOnly(['name', 'status', 'budget'])
        ->defaultList(static fn (RecordList $list) => $list
            ->only(['name', 'status'])
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25))
        ->lists(['active'])
        ->modifyListUsing('active', static fn (RecordList $list) => $list
            ->only(['name']));
}
```

`modifyListUsing()` changes a named route without publishing it. Each route starts from the resource's own list, so changing the default API list leaves named lists, tables and direct calls to `paginate()` unchanged.

The resource's access rules, explicit list restrictions and API-wide `only()` still apply. If you remove a configured default page size, choose another with `defaultPaginationPageOption()`.

If you redeclare a named condition from an explicit list on an API route, Filament keeps the list's original form and query. Omit the condition from the route's `filters()` to exclude it.

Modify the supplied `RecordList` in each callback. You may request the current `$user` and container services. Use `recordOnly(null)`, `defaultList(true)` or `modifyListUsing('active', null)` to restore the corresponding defaults.

## Creating, updating and deleting records

For a [resource backed by a data source](data-sources#writing-through-a-source), configure `createUsing()`, `updateUsing()` or `deleteUsing()` on the source for each enabled write. The API runs the registered action and returns only the saved attributes the caller can read.

Register the actions on the resource and enable each route separately. Registering an action or enabling reads alone doesn't enable writes.

```php
use App\Enums\OrderAttribute;
use App\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Api;
use Filament\Resources\Resource;

Resource::make(Order::class)
    ->attributes(OrderAttribute::class)
    ->actions([
        CreateAction::make(),
        EditAction::make(),
        DeleteAction::make(),
    ])
    ->api(static fn (Api $api) => $api
        ->create()
        ->update()
        ->delete());
```

Filament runs the registered `create`, `edit` and `delete` actions with the authenticated user and current tenant. [Authorize each operation](overview#authorizing-resource-access) before enabling it. Editing also requires permission to view the record. Deleting doesn't.

Put shared rules on the action or the attribute. Form fields and attribute read permissions don't [restrict writable attributes](#restricting-writable-attributes).

`Attribute::make('total')` allows updates by default and doesn't check the scalar type. Use `Attribute::fromAttribute(OrderAttribute::Total)` to apply the enum case's access checks and validation rules.

Send `Content-Type: application/vnd.api+json` and `Accept: application/vnd.api+json`. To create an order, send `POST /api/staff/orders`:

```json
{ "data": { "type": "orders", "attributes": { "status": "pending" } } }
```

To change just the status, send `PATCH /api/staff/orders/42`. Match the URL's key with a string `id`:

```json
{ "data": { "type": "orders", "id": "42", "attributes": { "status": "paid" } } }
```

If the action [requires a read identifier](#rejecting-stale-records), copy `data.meta.readIdentifier` from the last read into `meta.readIdentifier` alongside `data`.

Create returns `201` and update returns `200`, with the saved record in `data` if you can still view it. The same attribute restrictions apply as when [reading a record](#reading-a-record). Send `DELETE /api/staff/orders/42` without a body unless you need `meta`. A successful delete returns `200` with `meta.outcome` set to `success`.

For a [retryable](#checking-a-retryable-action) create or delete action, send `meta.requestId` alongside `data` or on its own for delete. Repeating the same request returns the receipt instead of the saved record. For example, check a create with `GET /api/staff/orders/actions/create/results/{requestId}`.

Install the [receipts migration](../actions/overview#retrying-an-action-safely) and check the caller in `authorizeResultUsing()`. The record is `null` for create and may be missing after deletion.

### Restricting writable attributes

Create and update accept the resource's declared attributes that the caller may [update](attributes#restricting-access-to-an-attribute). Primary keys and tenant ownership columns aren't writable.

Use `createOnly()` and `updateOnly()` to narrow the attributes independently. `only()` and `recordOnly()` restrict reads only.

`EditAction::make()->api()` separately exposes `POST /api/staff/orders/{key}/actions/edit` with `meta.input` and form validation. `updateOnly()` restricts the `PATCH` route only.

```php
use Filament\Resources\Api;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->create()
        ->createOnly(['notes', 'status'])
        ->update()
        ->updateOnly(['status']);
}
```

Pass `[]` to accept no attributes or `null` to remove the restriction. Pass `false` to `create()`, `update()` or `delete()` to disable a route.

### Handling write errors

A malformed document or a missing or non-string `PATCH` ID returns `400`. A `type` or string `id` that doesn't match the URL returns `409`.

An unknown, forbidden or invalid attribute rejects the entire write with `422`. Use `errors[].source.pointer`, such as `/data/attributes/status`, to associate each message with an attribute. Show errors without a pointer on the whole request.

`meta.outcome` is `rejected` when the write was refused. A missing record returns `404` and a stale identifier returns `409`. If the outcome is `unknown` or the connection drops, check the record or the [retryable action's result](#checking-a-retryable-action) before trying again.

## Exposing a record action

Call `api()` on a [shared action](../actions/overview#sharing-an-action-across-interfaces) as well as its resource. For example, register this action on the `orders` resource to expose `POST /api/staff/orders/{key}/actions/refund`:

```php
use App\Actions\RefundOrder;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

public function getActions(): array
{
    return [
        Action::make('refund')
            ->schema([
                TextInput::make('amount')
                    ->integer()
                    ->minValue(1)
                    ->required(),
                TextInput::make('reason')
                    ->required(),
            ])
            ->api()
            ->action(RefundOrder::class),
    ];
}
```

`RefundOrder` receives the scoped order, the authenticated user and the validated input. Authorize the refund and check the refundable balance in the handler. The API skips the button's authorization, confirmation, hooks, rate limit, notifications and redirects.

Send `Content-Type: application/vnd.api+json` and `Accept: application/vnd.api+json`. For a refund of 2,500 cents, send:

```json
{
    "meta": {
        "input": { "amount": 2500, "reason": "Damaged item" }
    }
}
```

By default, the API uses the registered action's fields, server validation and submission transformations. Changes to that schema also affect the API. Customizing a button copy doesn't change the route. Before registration, call `api()` again to restore the defaults or `api(false)` to remove exposure.

### Mapping inputs and results

Use `input()` to rename fields and map validation errors back to the request. List every field once. Use `resultUsing()` to return only information the caller may see. Without it, the handler's return value stays on the server.

```php
use Filament\Actions\Action;
use Filament\Actions\ActionApi;

function exposeRefund(Action $refund): Action
{
    return $refund
        ->api(static fn (ActionApi $api) => $api
            ->input(['amount_cents' => 'amount', 'reason'])
            ->resultUsing(static function (Action $action, array $result): array {
                if (! $result['receipt_sent']) {
                    $action->partialSuccess('Refund issued. Receipt not sent.');
                }

                return ['refund_id' => $result['id']];
            }));
}
```

An error on `amount` returns `422` with `errors[0].source.pointer` set to `/meta/input/amount_cents`. Errors without a matching input apply to the whole action.

Use `inputUsing()` to validate and map an independent request, including for an action without a UI. Supply this callback for dynamic schemas, layouts, hidden inputs, uploads or collections instead of inferring fields:

```php
use Filament\Actions\ActionApi;

ActionApi::make()
    ->inputUsing(static function (array $data): array {
        $input = validator($data, [
            'amount_cents' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string'],
        ])->validate();

        return ['amount' => $input['amount_cents'], 'reason' => $input['reason']];
    });
```

Use `input(null)` to restore field inference or `resultUsing(null)` to keep the result private. Each leaves the other setting alone.

### Describing inputs and results

The [OpenAPI document](#generating-an-openapi-document) describes each exposed action. Filament infers `meta.input` from the fixed settings of the action's fields under their names in `input()`, such as types, required fields, text lengths, number bounds and options. A setting from a callback or expression, such as options that depend on another field, leaves that part of the field unrestricted. Filament can't infer a custom field's value, so the document accepts any value for it unless you use `inputSchema()`.

For text fields such as `Textarea`, Filament includes `maxLength` when you set a fixed limit. It includes `minLength` only for required fields, since optional fields accept an empty string or `null`.

Use `inputSchema()` to describe input you validate with `inputUsing()`, and `resultSchema()` to describe what `resultUsing()` returns. For example, if the refund form collects a decimal amount such as `12.50`, the API can still accept integer cents:

```php
use App\Actions\RefundOrder;
use Filament\Actions\Action;
use Filament\Actions\ActionApi;
use Filament\Forms\Components\TextInput;
use Illuminate\JsonSchema\JsonSchema;

Action::make('refund')
    ->schema([
        TextInput::make('amount')
            ->numeric()
            ->minValue(0.01)
            ->prefix('$')
            ->required(),
    ])
    ->api(static fn (ActionApi $api) => $api
        ->inputUsing(static function (array $data): array {
            $input = validator($data, [
                'amount_cents' => ['required', 'integer', 'min:1'],
            ])->validate();

            return ['amount' => number_format($input['amount_cents'] / 100, 2, '.', '')];
        })
        ->inputSchema(JsonSchema::object([
            'amount_cents' => JsonSchema::integer()
                ->min(1)
                ->description('The amount to refund, in cents.')
                ->required(),
        ]))
        ->resultUsing(static fn (array $result): array => ['refund_id' => $result['id']])
        ->resultSchema(JsonSchema::object([
            'refund_id' => JsonSchema::string()->required(),
        ])))
    ->action(RefundOrder::class);
```

A description never validates a request or checks permissions. Filament still validates and maps the input, and your handler still authorizes the refund.

To describe structured input, such as the line items a repeater collects, nest arrays and objects. For example, accept a list of products and quantities:

```php
use Filament\Actions\ActionApi;
use Illuminate\JsonSchema\JsonSchema;

ActionApi::make()
    ->inputUsing(static fn (array $data): array => validator($data, [
        'items' => ['required', 'array', 'min:1'],
        'items.*.product_id' => ['required', 'integer'],
        'items.*.quantity' => ['required', 'integer', 'min:1'],
    ])->validate())
    ->inputSchema(JsonSchema::object([
        'items' => JsonSchema::array()
            ->items(JsonSchema::object([
                'product_id' => JsonSchema::integer()->required(),
                'quantity' => JsonSchema::integer()->min(1)->required(),
            ]))
            ->min(1)
            ->required(),
    ]));
```

Without `inputSchema()`, input from `inputUsing()` is described as any object. Without `resultUsing()`, the document describes no result. Use `inputSchema(null)` or `resultSchema(null)` to restore these defaults.

Use `resultSchema()` only with `resultUsing()` on an action that isn't [retryable](#checking-a-retryable-action). A retryable action describes the record attributes that `resultDataUsing()` may return. An action that can [accept background work](#checking-background-work) also documents the `202` response and the record attributes its results route may return.

### Rejecting stale records

Use `readIdentifierUsing()` to choose which changes invalidate a read. Return a string or integer. For example, invalidate a refund when the amount already refunded changes:

```php
use App\Enums\OrderAttribute;
use App\Models\Order;
use Filament\Resources\Resource;

Resource::make(Order::class)
    ->attributes(OrderAttribute::class)
    ->readIdentifierUsing(static fn (Order $record): int => $record->refunded_amount)
    ->api();
```

Copy `data.meta.readIdentifier` from the record response into `meta.readIdentifier` beside `input`. The identifier belongs to the caller, panel, tenant, resource and record.

Add `->requiresReadIdentifier()` to the refund action before registration to require an identifier for every caller. The button then sends it automatically. Pass `false` before registration to make it optional again.

When an identifier is required or supplied, Filament locks the scoped model and checks the identifier inside the write transaction. An [approved request](#running-an-approved-action) can supply the identifier for you.

For a [data source](data-sources#writing-through-a-source), Filament checks the identifier after loading the current record. The service must compare the version atomically when applying the write.

A missing required identifier or a string that no longer matches returns `409`. A non-string returns `400`. Read the record again and review the change before submitting a new request.

### Handling the outcome

Read `meta.outcome` before acting on `meta.result`, even on a `200` response. A normal return reports `success`. The API runs the handler in a database transaction. Validation errors and stale reads roll it back and report `rejected`.

In `resultUsing()`, use `failure()` if nothing completed, `partialSuccess()` if only some work completed, or `unknown()` if you can't confirm what happened. Reporting an outcome doesn't undo the handler's writes or a refund sent to a payment provider.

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

If the caller may skip approval, omit `meta.approvalId` and send `meta.readIdentifier` if required. Reviewer-applied edits are approved and applied together in the timeline.

If the approval already covers a read identifier, you can omit `meta.readIdentifier`. If you supply one, it must match the approved identifier.

A missing required approval, a pending, rejected or replaced approval, or a different record or input returns `409` before the handler starts. Reusing an approval for a new execution also returns `409`. The response reports `rejected`, with the reason in `detail`:

```json
{
    "meta": { "outcome": "rejected" },
    "errors": [{ "status": "409", "detail": "This request is awaiting approval." }]
}
```

Only the original requester may use an approval, and only in the originating panel, even when [sharing approvals across panels](../actions/approvals#sharing-approvals-across-panels). Other users receive `403`.

The API doesn't create requests. [Request approval](../actions/approvals#requesting-approval) with `requestApproval()` or the action's modal in the same panel and tenant, using the same authentication guard as the API.

### Checking a retryable action

For a [retryable action](../actions/overview#retrying-an-action-safely), generate a unique `meta.requestId` before the first POST. Omit it for ordinary actions. For example, send this to `POST /api/staff/orders/42/actions/refund`:

```json
{
    "meta": {
        "requestId": "refund-2026-84",
        "input": { "amount_cents": 5000 }
    }
}
```

If you lose the response, call `GET /api/staff/orders/actions/refund/results/refund-2026-84` as the same user in the same panel and tenant. Filament checks `authorizeResultUsing()` and separately rechecks any approval requirement. A `200` with `meta.outcome` set to `unknown` means you should check again later.

Repeating the same POST returns the receipt without running the handler again. Reuse the original `meta.requestId` and any `meta.approvalId` and `meta.readIdentifier` you sent. Filament checks freshness only for a new write. Changing the record, input or read identifier with the same request ID returns `409`.

For synchronous retryable actions, both responses use `resultDataUsing()` for `meta.result`, restricted to attributes still readable through the API. `resultUsing()` can set the outcome, but its message and return value aren't saved. A stale read or invalid input rejected before the handler starts leaves a `failure` receipt. An exception once the handler starts leaves the outcome `unknown`, even if the database transaction rolls back.

## Checking background work

When an action [accepts background work](../actions/overview#starting-background-work), HTTP `202` means the job hasn't reported its result yet. Keep `meta.requestId` from the response. For a retryable action, this is the ID you sent, separate from the job's server-issued ID.

```http
GET /api/staff/projects/actions/sync/results/{requestId}
Accept: application/vnd.api+json
```

Use the same panel, tenant and user as the original request. Each read checks current permissions. `meta.outcome` stays `accepted` until the job reports `success`, `failure`, `partialSuccess` or `unknown`. `meta.result` contains only the values the job supplied that you can still read through the API.

## Offering records to agents

[Resource tools](../panels/agents#offering-resource-tools) let an agent read, list, create and update records with these settings, even without API routes. Each tool takes the matching route's query parameters as nested arguments, such as `filter.status` and `page.number`, and returns the same document.

## Generating an OpenAPI document

Add `openApi()` to the `staff` panel to register `GET /api/staff/openapi.json`. Fetch the [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0.html) document as `application/json` with the same credentials you use for the API:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('staff')
    ->pages([])
    ->apiMiddleware(['auth:api'])
    ->resources([ProjectResource::make()->api()])
    ->openApi()
    ->register();
```

On a panel with tenancy, fetch the document from the tenant's URL, such as `GET /api/staff/{tenant}/openapi.json`. The document describes the caller's read routes, attributes, filters, sorts, groupings and page sizes, and the [input and result](#describing-inputs-and-results) of actions exposed with `api()`. It doesn't include the resource's create, update or delete routes. Enabling the document doesn't enable any reads or actions.

Filament checks resource access and resolves settings, including select filter options, without running the resource query. Your callbacks may still query the database.

### Generating TypeScript types

Save the document as `openapi.json` using an account with the same permissions as your client. Keep the file private to that audience. For example, use [openapi-typescript](https://openapi-ts.dev/) to generate types for the available requests and responses:

```bash
npx openapi-typescript openapi.json -o api.d.ts
```

### Describing an attribute

Filament uses each attribute's type, nullability, enum values, fixed options and `description()` in the OpenAPI document. A cast alone doesn't establish nullability, so the schema allows `null`.

Filament doesn't run option callbacks or expressions. Use `attributeSchema()` to override the inferred schema:

```php
use Filament\Resources\Api;
use Illuminate\JsonSchema\JsonSchema;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->lists(['active'])
        ->only(['name', 'status'])
        ->attributeSchema('status', JsonSchema::string()
            ->enum(['open', 'closed'])
            ->description('The project status.'));
}
```

This only describes the response. It doesn't expose the attribute or validate its values. Use `attributeSchema('status', null)` to restore type inference.

### Documenting authentication

Filament can't infer a security scheme from middleware. Add `modifyOpenApiUsing()` to the panel above to describe your existing guard or change the API version:

```php
use Filament\Panel;

Panel::make('staff')
    ->openApi()
    ->modifyOpenApiUsing(static function (array $document): array {
        $document['info']['version'] = '2.0.0';
        $document['components']['securitySchemes']['token'] = ['type' => 'http', 'scheme' => 'bearer'];
        $document['security'] = [['token' => []]];

        return $document;
    });
```

Use `modifyOpenApiUsing(null)` to remove the callback.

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

`only()` can't tell which fields a sort query uses. If an ordering could reveal restricted values, limit the API list's choices with `sorts()` and choose a safe `defaultSort()` too.

Set the [pagination mode](overview#choosing-a-pagination-mode) on the resource list or the API route. With simple pagination, `meta.hasMore` replaces `meta.total`.

With cursor pagination, `meta.previousCursor` and `meta.nextCursor` replace `meta.page` and `meta.total`. Pass a non-null cursor as `page[cursor]` instead of `page[number]`, keeping the same list, `searchTerm`, `columnSearches`, filters, sort and page size. An invalid cursor returns `400`.

### Grouping records

Use `groups()` on the resource list to let API clients group records. An API route can narrow those choices, but can't add groupings or inherit them from a table.

```php
use Filament\Resources\RecordList;

public function configureList(RecordList $list): RecordList
{
    return $list
        ->groups(['status'])
        ->defaultGroup('status', direction: 'desc');
}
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

A group's values cover all its records, even when it spans pages. A request for a summary the caller can't read, or for a scope the list doesn't show, returns a `400` error. Simple and cursor pagination only offer `summaries[all]` when the list [summarizes all records](../tables/summaries#choosing-which-summaries-to-show), and cursor pagination doesn't offer `summaries[groups]`.

### Searching and sorting by attribute

Lists use the attributes marked `searchable()` and `sortable()` on the enum or on a manual declaration. For example, `GET /api/staff/orders?searchTerm=London&sort=-total` searches the city and sorts by highest total first.

Search, sorting and attribute filters can reveal values hidden on individual records. To prevent this, [deny access to the attribute](attributes#restricting-access-to-an-attribute) when there's no record too.

Each word must match at least one searchable attribute. Use double quotes for a phrase, as in `searchTerm=%22New%20York%22`. `%` and `_` match literally. With more than 50 terms, Filament searches for the entire trimmed string instead.

### Choosing which attributes to search

Use `searchable()` on the resource's `RecordList` to replace the default attributes for `searchTerm`. Use `individuallySearchable()` to allow separate searches by attribute. Neither changes the [table search](../tables/overview#searching-records):

```php
use Filament\Resources\RecordList;

RecordList::make()
    ->searchable(['city'])
    ->individuallySearchable(['number']);
```

With a readable `number` attribute, `GET /api/staff/orders?searchTerm=London&columnSearches[number]=123` matches orders whose city contains `London` and whose number contains `123`. Send each search once. An unsupported search, a search on a record lookup, a null character or more than 1,000 characters in one search returns `400`.

Pass `[]` to disable a search or `null` to restore the default. The list's `only()` and the API's `only()` limit the built-in searches. API list settings can only narrow the resource's search targets. A client may leave a searched attribute out of `fields`.

Use `splitSearchTerms(false)` on the list to match each input as one phrase. To replace the general search, pass `searchUsing()` a [query callback](../tables/overview#customizing-the-search-query) on a list with searchable attributes.

Only search attributes the caller may access in your custom query.

<DynamicSetting language="php" methods="splitSearchTerms()" expressions="none" />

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
