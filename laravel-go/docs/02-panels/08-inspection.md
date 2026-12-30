---
title: Inspecting a panel
---

## Introduction

Inspection lists which interfaces expose each of a panel's reads and actions, and the restrictions each interface applies. It never runs an action or reads a record, so you can see that a refund now has an API route without issuing one.

Run `filament:inspect` with the panel ID:

```bash
go run . filament:inspect staff
```

Each line shows one fact, such as `resources.orders.actions.refund.api.confirmation`. Call `Inspect()` on a registered panel and `Facts()` with your application's context to read the same facts as a map:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

func inspectStaff(ctx context.Context, panel *filament.Panel) (filament.InspectionFacts, error) {
	return panel.Inspect().Facts(ctx)
}
```

`Facts()` fails when the panel isn't registered in the application that `ctx` belongs to.

## Reading a fact

Each restriction has one of four states:

| State | Meaning |
| --- | --- |
| `none` | Filament applies no restriction. |
| `fixed` | A fixed setting, such as a rate limit of 5 attempts a minute. |
| `dynamic` | A callback or expression decides, named in `source`. |
| `unknown` | Filament can't tell what your code checks. `reason` names it. |

**A `none` fact covers only what Filament applies.** Your action handler and `Using()` callback can still restrict access, so inspection reports them as `unknown`.

## Finding where a panel is served

`interfaces.ui` and `interfaces.api` show each interface's path, authentication, panel access check, email verification and middleware. `api` appears only when the panel has a [resource API](../resources/api) or an OpenAPI document.

`interfaces.ui.pageAccess` lists [page access checks](navigation#authorizing-access-to-a-page) by slug for panel, plugin and resource pages. A record page's own check receives its record, so it stays `dynamic` without a `resolved` value. When you inspect as a user, Filament leaves denied pages out of the locations for reads and actions. Hiding a navigation item doesn't remove a location.

## Finding where a read is exposed

Each resource lists its reads under `reads.record`, `reads.list` and `reads.lists.{name}`, with the pages that show each one under `ui` and its route and readable attributes under `api`. `access` shows the `viewAny`, `view` and query restrictions that apply to every read.

Inspection lists [declared attributes](../resources/api#enabling-the-api) before per-record view decisions, not table columns. It reports an `Attributes()` callback as `unknown` without running it.

When the panel serves a resource's table for [embedding](../schemas/embedding), `reads.list.ui.embedded` shows its route.

When an agent offers [resource tools](agents#offering-resource-tools), `interfaces.agent.resourceTools` shows each agent's tools by location, such as `panel`, `resources.orders` or `pages.reports`. Each read and the `create` and `edit` actions show the tool under `agent`, with the agents that offer it. A `ResourceTools()` callback is `unknown`.

When a resource has a [data source](../resources/data-sources), each read it publishes shows its route under `data`, with the attributes it may return and a `modifyList` fact when a callback adjusts the list. Standalone data sources aren't part of a panel, so inspection doesn't list them.

## Finding where an action is exposed

Each action lists its handler, then the pages that place its button under `ui` and its route under `api`. Each interface shows the authorization, hidden and disabled settings, confirmation, rate limit, read identifier and retries it applies.

`ui.approval` and `api.approval` show whether the action [requires approval](../actions/approvals). A callback that can allow a direct run makes the fact `dynamic`. Inspection doesn't run that callback.

The action's `approvalPanels` lists the panel IDs configured to [share approvals](../actions/approvals#sharing-approvals-across-panels), when set.

A resource's `liveUpdates` and `history` show whether its writes refresh other users' pages or appear in [record history](../schemas/record-history).

## Finding what isn't exposed

An action without `ui` has no button on a page, but users may still review or run it in an [approvals timeline](../actions/approvals#reviewing-requests-in-a-timeline). When a page builds part of its content in a callback, `pages` is `unknown`.

A read or action without `api` has no API route, and one without `agent` has no agent tool. For [resource writes](../resources/api#creating-updating-and-deleting-records), the route appears on `create`, `edit` or `delete`. Create and edit show `dynamic` input because the writable attributes depend on access, not form fields.

## Resolving settings for a user

Use `As()` to resolve dynamic settings for a user, and `State()` for optional form state. Each resolved fact gains a `resolved` value:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func inspectFor(ctx context.Context, panel *filament.Panel, user *models.User) (filament.InspectionFacts, error) {
	return panel.Inspect().
		As(user).
		State(map[string]any{"country": "GB"}).
		Facts(ctx)
}
```

From the command line, pass the user's ID and the form state as JSON. The command loads the user with the panel's user type, the one passed to `CanAccessPanel()` or `Login()`:

```bash
go run . filament:inspect staff --user=5 --state='{"country":"GB"}'
```

Inspection runs your setting callbacks, which may query the database. A setting that needs a record stays unresolved.

## Comparing two definitions

Save an inspection with `--json`, change your panel, then compare:

```bash
go run . filament:inspect staff --json > before.json
go run . filament:inspect staff --compare=before.json
```

Each line shows a changed fact or a newly exposed interface, such as an action's `api` appearing. In code, call `Compare()` on the earlier facts, which may be an inspection saved as JSON:

```go
import (
	"context"
	"encoding/json"

	"github.com/filamentphp/filament-laravel-go"
)

func changesSince(ctx context.Context, panel *filament.Panel, saved []byte) ([]filament.InspectionChange, error) {
	var before filament.InspectionFacts
	if err := json.Unmarshal(saved, &before); err != nil {
		return nil, err
	}
	after, err := panel.Inspect().Facts(ctx)
	if err != nil {
		return nil, err
	}

	return before.Compare(after), nil
}
```

Each change has a `Path`, a `Before` and an `After`, in path order. Keep saved inspections private, since they list your routes and restrictions.
