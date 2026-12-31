---
title: Resource API
---

## Enabling the API

Pass a slice of [record attribute cases](attributes) to `Attributes()` and call `API(true)` to expose individual records and the default list, if it has one. The API is off by default and requires an authenticated user.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewResource[models.Order]().
	Attributes(models.OrderAttributes).
	API(true)
```

By default, the API returns every case the caller can [view](attributes#restricting-access-to-an-attribute) both without a record and on the individual record. You may also declare [resource attributes](overview#restricting-attributes) manually or with a callback.

Without `Attributes()`, Filament registers no read, create or update routes, even for named lists. You may still expose delete and other actions. To publish keys alone, keep the declaration and use [`Only()`](#choosing-attributes-and-lists) with no arguments.

For example, register `StaffPanel(Projects(), apiTokens)` as an application package, using the resource from the overview and your application's token lookup function:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/web"

	"app/models"
)

func StaffPanel[T any](projects *filament.Resource[T], apiTokens func(*web.Request) (*models.User, error)) *filament.Panel {
	return filament.NewPanel("staff").
		Pages().
		APIMiddleware(auth.Via(apiTokens)).
		Resources(projects.API(true))
}
```

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. On a panel with [tenancy](../panels/tenancy), the URL includes the tenant the same way page URLs do, such as `GET /api/staff/{tenant}/projects`. An unknown tenant, or one the user can't access, returns 404. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list and action names.

Install the request guard in `APIMiddleware()` for JSON:API authentication errors. Laravel's global and API group middleware run first and format their own errors.

Filament requires an authenticated user before running the panel's shared `Middleware()`. The panel's access and email verification requirements still apply. [Restrict the resource query](overview#restricting-records) to the user's verified organization before Filament counts or retrieves records.

## Updating existing resources

The API and OpenAPI document no longer inherit table columns, filters, sorting or page sizes. If you relied on the table, declare the attributes on the resource and move shared [list settings](overview#filtering-and-sorting-a-list) to `List()`.

If you already declare attributes, check for fields your table omitted. Use `Only()` to exclude private fields and [table aggregates](../tables/overview#displaying-data-from-relationships) such as `tasks_count` that don't exist on the model. Direct calls to `Find()` and `Paginate()` still use [table defaults](../tables/overview#inferring-resource-attributes-and-lists).

## Choosing attributes and lists

Pass a callback to `API()` to enable the API and adjust its settings. After [defining the `active` list](overview#defining-named-lists), publish it alongside the default routes and keep `budget` out of API responses even for staff who can see it in the panel:

```go
import "github.com/filamentphp/filament-laravel-go"

func StaffProjects[T any](projects *filament.Resource[T]) *filament.Resource[T] {
	return projects.API(func(api *filament.API) *filament.API {
		return api.Lists("active").
			Only("name", "status")
	})
}
```

`Only()` limits the result, search, groupings, attribute sorts and attribute filters, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `Only()` with no arguments for keys alone or `WithoutOnly()` to remove the API restriction.

`Only()` and `Readable()` don't limit [named conditions](../tables/filters), which can query hidden attributes, so register them only for callers who may filter by them.

Only named lists you pass to `Lists()` get routes. Use `Record(false)` to disable lookups and `DefaultList(false)` to disable the default list independently. Pass `filament.NewAPI()` with new settings to replace the current ones or `false` to disable all routes. The panel keeps the settings it received at registration.

## Customizing individual routes

Use `RecordOnly()` to select attributes for individual lookups and `DefaultList()` to customize the collection. For example, if the resource includes `budget`, return it on the detail route and omit it from both lists:

```go
import "github.com/filamentphp/filament-laravel-go"

func StaffProjects[T any](projects *filament.Resource[T]) *filament.Resource[T] {
	return projects.API(filament.NewAPI().
		RecordOnly("name", "status", "budget").
		DefaultList(filament.NewRecordList().
			Only("name", "status").
			Paginated(25, 50).
			DefaultPaginationPageOption(25)).
		Lists("active").
		ModifyListUsing("active", func(list *filament.RecordList) *filament.RecordList {
			return list.Only("name")
		}))
}
```

`ModifyListUsing()` changes a named route without publishing it. Each route starts from the resource's own list, so changing the default API list leaves named lists, tables and direct calls to `Paginate()` unchanged.

The resource's access rules, explicit list restrictions and API-wide `Only()` still apply. If you remove a configured default page size, choose another with `DefaultPaginationPageOption()`.

If an API route redeclares a named condition from an explicit list, Filament keeps the original query and form. Omit the condition from the route's `Filters()` to exclude it.

Use `WithoutRecordOnly()`, `DefaultList(true)` or `WithoutModifyListUsing("active")` to restore the corresponding defaults.

### Customizing lists for the current user

Pass a callback to `DefaultList()` or `ModifyListUsing()` to vary the settings by caller. Filament passes the request context and a fresh `*filament.RecordList` when reading the list or generating its OpenAPI description:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

func projectList(ctx context.Context, list *filament.RecordList) (*filament.RecordList, error) {
	if auth.User[models.User](ctx).IsAdmin {
		return list.Only("name", "status", "budget"), nil
	}

	return list.Only("name", "status"), nil
}

filament.NewAPI().
	DefaultList(projectList).
	Lists("active").
	ModifyListUsing("active", projectList)
```

Returning `nil, nil` keeps the supplied list. Returning an error stops the request.

## Creating, updating and deleting records

Register the actions on the resource and enable each route separately. Registering an action or enabling reads alone doesn't enable writes.

For a [resource backed by a data source](data-sources#writing-through-a-source), configure `CreateUsing()`, `UpdateUsing()` or `DeleteUsing()` on the source for each enabled write. The API runs the registered action and returns only the saved attributes the caller can read.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewResource[models.Order]().
	Attributes(models.OrderAttributes).
	Actions(
		actions.NewCreateAction(),
		actions.NewEditAction(),
		actions.NewDeleteAction(),
	).
	API(filament.NewAPI().
		Create(true).
		Update(true).
		Delete(true))
```

Filament runs the registered `create`, `edit` and `delete` actions with the authenticated user and current tenant. [Authorize each operation](overview#authorizing-resource-access) before enabling it. Editing also requires permission to view the record. Deleting doesn't.

Put shared rules on the action or the attribute. Form fields and attribute read permissions don't [restrict writable attributes](#restricting-writable-attributes).

`filament.NewAttribute("total")` allows updates by default. Use `AuthorizeUpdate()` to restrict it or `filament.NewAttributeFromAttribute(models.OrderTotal)` to apply the case's access checks and validation rules.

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

For a [retryable](#retrying-an-action-safely) create or delete action, send `meta.requestId` alongside `data` or on its own for delete. Repeating the same request returns the receipt instead of the saved record. For example, check a create with `GET /api/staff/orders/actions/create/results/{requestId}`.

Install the [receipts migration](../actions/overview#retrying-an-action-safely) and authorize each attempt and result read. The record is `nil` for create and after deletion:

```go
import (
	"context"

	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
)

actions.NewCreateAction().
	Retryable(true).
	AuthorizeResultUsing(func(ctx context.Context, _ *models.Order, _ filament.ActionRequest[map[string]any]) error {
		return auth.Allow(auth.User[models.User](ctx).IsAdmin)
	})
```

### Restricting writable attributes

Create and update accept the resource's declared attributes that the caller may [update](attributes#restricting-access-to-an-attribute). Primary keys and tenant ownership columns aren't writable.

Use `CreateOnly()` and `UpdateOnly()` to narrow the attributes independently. `Only()` and `RecordOnly()` restrict reads only.

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewAPI().
	Create(true).
	CreateOnly("notes", "status").
	Update(true).
	UpdateOnly("status")
```

Pass no arguments to `CreateOnly()` or `UpdateOnly()` to accept no attributes. Use `WithoutCreateOnly()` or `WithoutUpdateOnly()` to remove the restriction. Pass `false` to `Create()`, `Update()` or `Delete()` to disable a route.

### Handling write errors

A malformed document or a missing or non-string `PATCH` ID returns `400`. A `type` or string `id` that doesn't match the URL returns `409`.

An unknown, forbidden or invalid attribute rejects the entire write with `422`. Use `errors[].source.pointer`, such as `/data/attributes/status`, to associate each message with an attribute. Show errors without a pointer on the whole request.

`meta.outcome` is `rejected` when the write was refused. A missing record returns `404` and a stale identifier returns `409`. If the outcome is `unknown` or the connection drops, check the record or the [retryable action's result](#retrying-an-action-safely) before trying again.

## Exposing a record action

Call `API(true)` on a [shared action](../actions/overview#sharing-an-action-across-interfaces) as well as its resource. For example, register `Orders(refundOrder)` on the `staff` panel to expose `POST /api/staff/orders/{key}/actions/refund`:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Order struct {
	ID, RefundedAmount int64
}

type RefundInput struct {
	Amount int64  `json:"amount"`
	Reason string `json:"reason"`
}

type Refund struct {
	ID          string
	ReceiptSent bool
}

func Orders(refundOrder func(context.Context, *Order, RefundInput) (Refund, error)) *filament.Resource[Order] {
	refund := actions.NewAction("refund").
		Schema([]filament.Component{
			forms.NewTextInput("amount").
				Integer().
				MinValue(1).
				Required(true),
			forms.NewTextInput("reason").
				Required(true),
		}).
		API(true).
		Handler(refundOrder)

	return filament.NewResource[Order]().
		API(true).
		Actions(refund)
}
```

`refundOrder` receives the caller's context, the scoped order and the validated input. Authorize the refund and check the refundable balance in the handler. The API skips the button's authorization, confirmation, hooks, rate limit, notifications and redirects.

Send `Content-Type: application/vnd.api+json` and `Accept: application/vnd.api+json`. For a refund of 2,500 cents, send:

```json
{
    "meta": {
        "input": { "amount": 2500, "reason": "Damaged item" }
    }
}
```

By default, the API uses the registered action's fields, server validation and submission transformations. Changes to that schema also affect the API. Customizing a button copy doesn't change the route. Pass `API(false)` to remove exposure before registration.

### Mapping inputs and results

Replace the action's `API(true)` with `API(configureRefund)` to rename fields and map validation errors back to the request. List every field once. Use `ResultUsing()` to return only information the caller may see. Without it, the handler's return value stays on the server.

```go
import "github.com/filamentphp/filament-laravel-go"

type Refund struct {
	ID          string
	ReceiptSent bool
}

func configureRefund(api *filament.ActionAPI) *filament.ActionAPI {
	return api.Input(map[string]string{"amount_cents": "amount", "reason": "reason"}).
		ResultUsing(func(ctx *filament.Context, result Refund) (map[string]string, error) {
			if !result.ReceiptSent {
				ctx.PartialSuccess("Refund issued. Receipt not sent.")
			}

			return map[string]string{"refund_id": result.ID}, nil
		})
}
```

An error on `amount` returns `422` with `errors[0].source.pointer` set to `/meta/input/amount_cents`. Errors without a matching input apply to the whole action.

Use `WithoutInput()` to restore field inference after `Input()` or `InputUsing()`. Use `WithoutResultUsing()` to keep the result private without changing the input.

Use `InputUsing()` to validate and map an independent request, including for an action without a UI. Supply this callback for dynamic schemas, layouts, hidden inputs, uploads or collections instead of inferring fields:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

func configureRename[T any](api *filament.ActionAPI) *filament.ActionAPI {
	return api.InputUsing(func(ctx context.Context, record *T, input map[string]any) (string, error) {
		name, ok := input["display_name"].(string)
		if !ok || name == "" {
			invalid := &web.InputError{}
			invalid.Fields.Add("display_name", "Enter a name.")

			return "", invalid
		}

		return name, nil
	})
}
```

### Describing inputs and results

The [OpenAPI document](#generating-an-openapi-document) describes each exposed action. Filament infers `meta.input` from the fixed settings of the action's fields under their names in `Input()`, such as types, required fields, text lengths, number bounds and options. A setting from a callback or expression, such as options that depend on another field, leaves that part of the field unrestricted. Filament can't infer a custom field's value, so the document accepts any value for it unless you use `InputSchema()`.

For text fields such as `Textarea`, Filament includes `maxLength` when you set a fixed limit. It includes `minLength` only for required fields, since optional fields accept an empty string or `null`.

Use `InputSchema()` to describe input you validate with `InputUsing()`, and `ResultSchema()` to describe what `ResultUsing()` returns. Each takes a whole JSON Schema. For example, if the refund form collects a decimal amount such as `12.50`, the API can still accept integer cents:

```go
import (
	"context"
	"fmt"
	"math"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/web"
)

type Order struct {
	ID int64
}

type RefundInput struct {
	Amount string `json:"amount"`
}

type Refund struct {
	ID string
}

func Orders(refundOrder func(context.Context, *Order, RefundInput) (Refund, error)) *filament.Resource[Order] {
	refund := actions.NewAction("refund").
		Schema([]filament.Component{
			forms.NewTextInput("amount").
				Numeric().
				MinValue(0.01).
				Prefix("$").
				Required(true),
		}).
		API(func(api *filament.ActionAPI) *filament.ActionAPI {
			return api.InputUsing(func(ctx context.Context, record *Order, input map[string]any) (RefundInput, error) {
				cents, ok := input["amount_cents"].(float64)
				if !ok || cents < 1 || cents != math.Trunc(cents) {
					invalid := &web.InputError{}
					invalid.Fields.Add("amount_cents", "Enter a whole number of cents.")

					return RefundInput{}, invalid
				}

				amount := int64(cents)

				return RefundInput{Amount: fmt.Sprintf("%d.%02d", amount/100, amount%100)}, nil
			}).
				InputSchema(map[string]any{
					"type": "object",
					"properties": map[string]any{
						"amount_cents": map[string]any{
							"type":        "integer",
							"minimum":     1,
							"description": "The amount to refund, in cents.",
						},
					},
					"required": []string{"amount_cents"},
				}).
				ResultUsing(func(ctx *filament.Context, result Refund) (map[string]string, error) {
					return map[string]string{"refund_id": result.ID}, nil
				}).
				ResultSchema(map[string]any{
					"type": "object",
					"properties": map[string]any{
						"refund_id": map[string]any{"type": "string"},
					},
					"required": []string{"refund_id"},
				})
		}).
		Handler(refundOrder)

	return filament.NewResource[Order]().
		API(true).
		Actions(refund)
}
```

A description never validates a request or checks permissions. Filament still validates and maps the input, and your handler still authorizes the refund.

To describe structured input, such as the line items a repeater collects, nest arrays and objects. For example, accept a list of products and quantities:

```go
import (
	"context"
	"math"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

type LineItem struct {
	ProductID, Quantity int64
}

func configureItems[T any](api *filament.ActionAPI) *filament.ActionAPI {
	return api.InputUsing(func(ctx context.Context, record *T, input map[string]any) ([]LineItem, error) {
		entries, _ := input["items"].([]any)
		items := make([]LineItem, 0, len(entries))
		for _, entry := range entries {
			item, _ := entry.(map[string]any)
			productID, hasProduct := item["product_id"].(float64)
			quantity, hasQuantity := item["quantity"].(float64)
			if !hasProduct || !hasQuantity || productID != math.Trunc(productID) || quantity < 1 || quantity != math.Trunc(quantity) {
				break
			}
			items = append(items, LineItem{ProductID: int64(productID), Quantity: int64(quantity)})
		}
		if len(items) == 0 || len(items) != len(entries) {
			invalid := &web.InputError{}
			invalid.Fields.Add("items", "Add at least one product with a quantity of at least 1.")

			return nil, invalid
		}

		return items, nil
	}).
		InputSchema(map[string]any{
			"type": "object",
			"properties": map[string]any{
				"items": map[string]any{
					"type": "array",
					"items": map[string]any{
						"type": "object",
						"properties": map[string]any{
							"product_id": map[string]any{"type": "integer"},
							"quantity":   map[string]any{"type": "integer", "minimum": 1},
						},
						"required": []string{"product_id", "quantity"},
					},
					"minItems": 1,
				},
			},
			"required": []string{"items"},
		})
}
```

Without `InputSchema()`, input from `InputUsing()` is described as any object. Without `ResultUsing()`, the document describes no result. Use `WithoutInputSchema()` or `WithoutResultSchema()` to restore these defaults.

Use `ResultSchema()` only with `ResultUsing()` on an action that isn't [retryable](#retrying-an-action-safely). A retryable action describes the record attributes that `ResultDataUsing()` may return. An action that can [accept background work](#checking-background-work) also documents the `202` response and the record attributes its results route may return.

### Rejecting stale records

Use `ReadIdentifierUsing()` to choose which changes invalidate a read. Return a string or integer. For example, invalidate a refund when the amount already refunded changes:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

type Order struct {
	ID, RefundedAmount int64
}

filament.NewResource[Order]().
	Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded_amount")}).
	ReadIdentifierUsing(func(ctx context.Context, record *Order) (int64, error) {
		return record.RefundedAmount, nil
	}).
	API(true)
```

Copy `data.meta.readIdentifier` from the record response into `meta.readIdentifier` beside `input`. The identifier belongs to the caller, panel, tenant, resource and record. For a model, it also belongs to the configured Laravel database connection.

Add `RequiresReadIdentifier(true)` before `Handler()` to require an identifier for every caller. The button then sends it automatically. Pass `false` before registration to make it optional again. Use `WithoutReadIdentifierUsing()` to stop issuing identifiers when no action requires them.

For a [direct call](../actions/overview#running-an-action-without-a-page), pass the identifier from `orders.Find(ctx, id)` to `refund.RunWithReadIdentifier(ctx, orders, id, input, record.ReadIdentifier)` in the same scope.

When an identifier is required or supplied, Filament locks the scoped model and checks the identifier inside the write transaction. An [approved request](#running-an-approved-action) can supply the identifier for you.

For a [data source](data-sources#writing-through-a-source), Filament checks the identifier after loading the current record. The service must compare the version atomically when applying the write.

A missing required identifier or a string that no longer matches returns `409`. A non-string returns `400`. Read the record again and review the change before submitting a new request.

### Retrying an action safely

For a [retryable action](../actions/overview#retrying-an-action-safely), generate a unique request ID before sending the `POST`. Include `meta.requestId` alongside `input` and any `readIdentifier`:

```json
{
    "meta": {
        "requestId": "refund-2026-84",
        "input": { "amount": 2500, "reason": "Damaged item" }
    }
}
```

Use 1–255 letters (`A–Z`, `a–z`), digits, dots, underscores, colons or hyphens. The IDs `.` and `..` aren't allowed. A missing or invalid ID, or an ID sent to an ordinary action, returns `400`.

Check the result with `GET /api/staff/orders/actions/refund/results/refund-2026-84` as the same user in the same panel and tenant. Filament checks `AuthorizeResultUsing()` and separately rechecks any approval requirement.

Repeating the same `POST` returns the receipt without running the handler again. Reuse the original `meta.requestId` and any `meta.approvalId` and `meta.readIdentifier` you sent. Changing the record, input or read identifier with the same request ID returns `409`.

The first response, retries and result reads use the same receipt. For synchronous handlers, `ResultUsing()` may set the outcome, but only `ResultDataUsing()` supplies `meta.result`. For queued work, the worker supplies the values when it records the outcome.

Filament filters `meta.result` by the resource's declared attributes, current permissions and the API's `Only()` and `RecordOnly()` settings. A result read without visible values returns only `meta.outcome`.

If a stale read or validation error rejects a claimed request before the handler runs, the first response reports `rejected` (`409` or `422`). Checking the result or repeating that request returns `200` with `failure`. Use a new ID after correcting the input or reviewing a fresh record.

### Handling the outcome

Read `meta.outcome` before acting on `meta.result`. A normal return reports `success`. Validation errors before the handler and stale reads report `rejected`. Once a retryable handler starts, even a validation error may follow an external effect and reports `unknown`.

The API runs the handler in a database transaction, even without a read identifier. Return an error from the handler to roll back writes made on that connection using the supplied context. `ResultUsing()` runs after the transaction, so an error there reports `unknown`.

In `ResultUsing()`, use `ctx.Failure()` if nothing completed, `ctx.PartialSuccess()` if only some work completed, or `ctx.Unknown()` if you can't confirm what happened. Reporting an outcome doesn't undo the handler's writes or a refund sent to a payment provider.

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

You may omit `meta.approvalId` if `AuthorizeDirectRunUsing()` permits a direct run. Supplying an ID always requires a valid approval.

If the approval already covers a read identifier, you can omit `meta.readIdentifier`. If you supply one, it must match the approved identifier.

A missing required approval, a pending, rejected or replaced approval, or a different record or input returns `409` before the handler starts. Reusing an approval for a new execution also returns `409`. The response reports `rejected`, with the reason in `detail`:

```json
{
    "meta": { "outcome": "rejected" },
    "errors": [{ "status": "409", "detail": "This request is awaiting approval." }]
}
```

Only the original requester may use an approval, and only in the originating panel, even when [sharing approvals across panels](../actions/approvals#sharing-approvals-across-panels). Other users receive `403`.

The API doesn't create requests. [Request approval](../actions/approvals#requesting-approval) with `RequestApproval()` or the action's modal in the same panel and tenant.

## Checking background work

When a handler [accepts background work](../actions/overview#starting-background-work), the `POST` returns `202` with a request ID. For a retryable action, this is the ID you sent, separate from the job's server-issued ID:

```json
{
    "meta": { "outcome": "accepted", "requestId": "7de61666-95e6-49f4-b187-18f6a9a7943f" }
}
```

Use `GET /api/staff/imports/actions/start/results/{requestId}` in the same panel and tenant as the original requester. Each read checks current permissions. `meta.outcome` stays `accepted` until the job reports `success`, `failure`, `partialSuccess` or `unknown`. `meta.result` contains only the values the job supplied that you can still read through the API.

## Offering records to agents

[Resource tools](../panels/agents#offering-resource-tools) let an agent read, list, create and update records with these settings, even without API routes. Each tool takes the matching route's query parameters as nested arguments, such as `filter.status` and `page.number`, and returns the same document.

## Generating an OpenAPI document

Add `OpenAPI(true)` to the `staff` panel to register `GET /api/staff/openapi.json`. Fetch the [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0.html) document as `application/json` with the same credentials you use for the API:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/web"

	"app/models"
)

func StaffPanel[T any](projects *filament.Resource[T], apiTokens func(*web.Request) (*models.User, error)) *filament.Panel {
	return filament.NewPanel("staff").
		Pages().
		APIMiddleware(auth.Via(apiTokens)).
		Resources(projects.API(true)).
		OpenAPI(true)
}
```

Pass `StaffProjects(projects)` to `StaffPanel()` to use the API restrictions above. On a panel with tenancy, fetch the document from the tenant's URL, such as `GET /api/staff/{tenant}/openapi.json`. The document describes the caller's read routes, attributes, filters, sorts, groupings and page sizes, and the [input and result](#describing-inputs-and-results) of actions exposed with `API(true)`. It doesn't include the resource's create, update or delete routes. Enabling the document doesn't enable any reads or actions.

Filament checks resource access and resolves settings, including select filter options, without running the resource query. Your callbacks may still query the database.

### Generating TypeScript types

Save the document as `openapi.json` using an account with the same permissions as your client. Keep the file private to that audience. For example, use [openapi-typescript](https://openapi-ts.dev/) to generate types for the available requests and responses:

```bash
npx openapi-typescript openapi.json -o api.d.ts
```

### Describing an attribute

Filament uses the model field's type and nullability, [inferred or fixed option values](attributes#inferring-field-types-and-options) and `Description()` in the OpenAPI document. It leaves unknown types and custom encodings unrestricted and doesn't run attribute option callbacks.

Use `AttributeSchema()` to replace the inferred schema:

```go
import "github.com/filamentphp/filament-laravel-go"

func StaffProjects[T any](projects *filament.Resource[T]) *filament.Resource[T] {
	return projects.API(func(api *filament.API) *filament.API {
		return api.Lists("active").
			Only("name", "status").
			AttributeSchema("status", map[string]any{
				"type":        "string",
				"enum":        []string{"open", "closed"},
				"description": "The project status.",
			})
	})
}
```

This only describes the response. It doesn't expose the attribute or validate its values. Use `WithoutAttributeSchema("status")` to restore type inference.

### Documenting authentication

Filament can't infer a security scheme from middleware. Add `ModifyOpenAPIUsing()` to the panel above to describe your existing guard or change the API version:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

filament.NewPanel("staff").
	OpenAPI(true).
	ModifyOpenAPIUsing(func(ctx context.Context, document map[string]any) (map[string]any, error) {
		document["info"].(map[string]any)["version"] = "2.0.0"
		document["components"].(map[string]any)["securitySchemes"] = map[string]any{
			"token": map[string]any{"type": "http", "scheme": "bearer"},
		}
		document["security"] = []map[string]any{{"token": []string{}}}

		return document, nil
	})
```

Use `WithoutModifyOpenAPIUsing()` to remove the callback.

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

For [named filters](../tables/filters), use `filter[featured]=true` to enable a condition or `filter[cost][from]=30` to supply a form field. Unknown fields, invalid values and mixing a scalar and fields for the same filter return `400`.

The [query builder](../tables/query-builder#passing-rules-to-the-api) accepts JSON in `filter[queryBuilder]`. Each rule must target an attribute available to the caller on this list.

For a multiple select, repeat the field with `[]` after its name: `filter[cost][status][]=open&filter[cost][status][]=closed`. Repeating a field without `[]`, or sending both scalar and array values for the same field, returns `400`.

This example assumes the `active` route exposes `name` and `status`, allows sorting by name and filtering by status, and uses `Paginated(2, 5)`. With those settings, `GET /api/staff/projects/lists/active?filter[status]=open&sort=name&page[number]=2&page[size]=2` returns:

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

`Only()` can't tell which fields a sort query uses. If an ordering could reveal restricted values, limit the API list's choices with `Sorts()` and choose a safe `DefaultSort()` too.

Set the [pagination mode](overview#choosing-a-pagination-mode) on the resource list or the API route. With simple pagination, `meta.hasMore` replaces `meta.total`.

With cursor pagination, `meta.previousCursor` and `meta.nextCursor` replace `meta.page` and `meta.total`. Pass a non-null cursor as `page[cursor]` instead of `page[number]`, keeping the same list, filters, `searchTerm`, `columnSearches`, sort and page size. An invalid cursor returns `400`.

### Grouping records

Use `Groups()` on the resource list to let API clients group records. An API route can narrow those choices, but can't add groupings or inherit them from a table.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
)

filament.NewRecordList().
	Groups([]string{"status"}).
	DefaultGroup("status").
	DefaultGroupDirection(db.Desc)
```

Pass `groupBy=status` for ascending order or `groupBy=-status` for descending order. For a relationship, use the declared path, such as `groupBy=organization.name`.

Omit `groupBy` to use the list's default. To clear the grouping instead, send `groupBy=`.

If the list sets `DefaultGroup()` without `Groups()`, the API keeps that grouping unless you exclude its ID with `Groups()` on the route. Including its ID keeps the source definition, even when the route supplies another `Group` with the same ID.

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

A group's values cover all its records, even when it spans pages. A request for a summary the caller can't read, or for a scope the list doesn't show, returns `400` with `errors[0].source.parameter` set to the scope's parameter, such as `summaries[all]`. Simple and cursor pagination only offer `summaries[all]` when the list [summarizes all records](../tables/summaries#choosing-which-summaries-to-show), and cursor pagination doesn't offer `summaries[groups]`. The OpenAPI document lists the IDs each scope offers.

### Searching and sorting by attribute

Lists use the attributes marked `Searchable(true)` and `Sortable(true)`. For example, `GET /api/staff/orders?searchTerm=London&sort=-total` searches the city and sorts by highest total first.

Search, sorting and attribute filters can reveal values hidden on individual records. To prevent this, [deny access to the attribute](attributes#restricting-access-to-an-attribute) when there's no record too.

Each word must match at least one searchable attribute. Use double quotes for a phrase, as in `searchTerm=%22New%20York%22`. `%` and `_` match literally. With more than 50 terms, Filament searches for the entire trimmed string instead.

### Choosing which attributes to search

Use `Searchable()` on the resource's `RecordList` to replace the default attributes for `searchTerm`. Use `IndividuallySearchable()` to allow separate searches by attribute. Neither changes the [table search](../tables/overview#searching-records):

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewRecordList().
	Searchable("city").
	IndividuallySearchable("number")
```

With a readable `number` attribute, `GET /api/staff/orders?searchTerm=London&columnSearches[number]=123` matches orders whose city contains `London` and whose number contains `123`. Send each search once. An unsupported search, a search on a record lookup, a null character or more than 1,000 characters in one search returns `400`.

Pass no names to disable a search or use `WithoutSearchable()` or `WithoutIndividuallySearchable()` to restore the default. The list's `Only()` and the API's `Only()` limit the built-in searches. API list settings can only narrow the resource's search targets. A client may leave a searched attribute out of `fields`.

Use `SplitSearchTerms(false)` on the list to match each input as one phrase. To replace the general search, pass `SearchUsing()` a [query callback](../tables/overview#customizing-the-search-query) on a list with searchable attributes.

Only search attributes the caller may access in your custom query.

<DynamicSetting language="go" methods="SplitSearchTerms()" expressions="none" />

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
