---
title: Agents
---

## Adding an agent to a panel

Use `Agent()` to add **Ask assistant** to the topbar. Pass your application's [Laravel AI SDK](https://laravel.com/go/docs/ai) text agent to `agents.NewAgent()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
	"go.laravel.com/auth"

	"app/models"
)

var projectAssistant = ai.Agent("project-assistant").
	Instructions("Answer questions about the selected project.")

var _ = filament.NewPanel("admin").
	CanAccessPanel[models.User](true).
	Agent(
		agents.NewAgent(projectAssistant).
			AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
				return auth.Allow(participant.IsAdmin)
			}),
	)
```

Configure your [AI provider](https://laravel.com/go/docs/ai#configuration) and [panel access](05-authentication.md) for a database-backed session user whose `AuthIdentifier()` returns its primary key as a string. Filament stores each conversation with the SDK, owned by the person asking.

Add these migrations to your application's `database/migrations` list and run `go run . migrate`. The second stores the panel, tenant, participants and original page of each conversation:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
	"go.laravel.com/db"
)

var _ = []db.Migration{
	{Name: "2026_12_26_000000_create_ai_tables", Run: ai.CreateTables},
	{Name: "2026_12_26_000001_create_filament_agent_conversations", Run: agents.CreateTables},
}
```

## Choosing an agent for a resource or page

A new conversation uses the page's agent, then the resource's agent, then the panel's. You may enable an agent on just one page or resource without setting one on the panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"

	"app/models"
)

var (
	projectAssistant = ai.Agent("project-assistant")
	editingAssistant = ai.Agent("editing-assistant")
)

var _ = filament.NewResource[models.Project]().
	Agent(agents.NewAgent(projectAssistant)).
	Pages(map[string]*filament.Page{
		"index": filament.NewResourcePage("/"),
		"edit": filament.NewResourcePage("/{record}/edit").
			Agent(agents.NewAgent(editingAssistant)),
		"billing": filament.NewResourcePage("/{record}/billing").
			WithoutAgent(),
	})
```

Use `WithoutAgent()` to disable new conversations and context sharing on a page or resource. Use `InheritAgent()` to inherit again.

If you disable a page's agent, change its name or move its registration between the page, resource and panel, users can't reopen conversations that started there or used context from that page.

Opening a second project leaves the conversation with the original agent and project. Use **New conversation** to switch. **History** and the [collaboration center](../03-schemas/11-collaboration-center.md) reopen conversations without asking the agent again.

While an answer is pending, you may read previous answers but can't send another question or apply suggestions. If the answer fails, start a new conversation to continue.

## Choosing what users can share

Use the page's `AgentContext()` to choose what appears under **Access**. By default, the assistant starts with no page data selected:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
)

var _ = filament.NewResourcePage("/{record}/edit").
	AgentContext(
		agents.NewAgentContext().
			Page(map[string]any{"currency": "GBP"}).
			Record([]string{"name", "description"}).
			Draft("edit", []string{"name"}),
	)
```

Filament sends the question without adding selected values to the prompt. The agent can use `readContext` to read one permitted item at a time. Each answer shows which items the agent read and which application tools ran.

Filament checks access again on every read and returns current page and record values.

`Record()` uses readable resource attributes. `Draft()` takes a form key and state paths for visible, editable fields with scalar values, excluding passwords and uploads.

If the form edits a subject that Filament can't identify as a saved record, set a stable `SubjectKey()` on the form. Without it, Filament omits those fields.

In a private conversation, users may allow reads from another page without changing the original agent or record. Drafts come only from the current page, and application tools and table suggestions only from the original page.

Removing a choice from a message stops new reads, not access to earlier messages. Use `WithoutAgentContext()` on the page to clear its context settings or `WithoutTable()` on the context to remove just the table.

Filament rechecks all previously shared pages, fields and tools before reopening a conversation or showing a new answer. Keep routes and record keys stable, and check additional restrictions against the supplied `participant` in `AuthorizeUsing()`.

## Preselecting context for a new conversation

Use `DefaultDraft()` to allow the assistant to read a field in a new private conversation. For example, users can ask for a better project name without first selecting it, and allow access to their notes if needed:

```go
import "github.com/filamentphp/filament-laravel-go/agents"

agents.NewAgentContext().
	DefaultDraft("edit", []string{"name"}).
	Draft("edit", []string{"notes"})
```

Users can expand **Access** to change what the agent may read before sending. Opening another page, resuming a conversation or sharing answers never adds that page's defaults.

Use `DefaultPage()`, `DefaultRecord()` or `DefaultTable()` in place of `Page()`, `Record()` or `Table()` to preselect those items. Users always choose individual records and tools themselves.

<DynamicSetting language="go" methods="DefaultPage() DefaultRecord() DefaultDraft()" expressions="none" />

## Allowing edits to an unsaved draft

Use `EditableDraft()` to let users ask the agent to change a textarea or non-numeric text input on the original page. Add `DefaultDraft()` for the same field to preselect it in **Access**:

```go
import "github.com/filamentphp/filament-laravel-go/agents"

agents.NewAgentContext().
	EditableDraft("edit", []string{"name"}).
	DefaultDraft("edit", []string{"name"})
```

<DynamicSetting language="go" methods="EditableDraft()" expressions="none" />

The agent chooses `editDraft` for an explicit edit request and `suggestChange` for proposals or unclear requests. Use `Draft()` alone to always require review.

Filament shows the change with **Undo** and never submits the form. If the field changed while the agent was working, the user can review the suggestion instead. Reopening a conversation never repeats an edit.

## Reviewing suggestions

When a user shares a textarea or a non-numeric text input, the agent may suggest a replacement. The reply shows the current draft and lets the user edit the proposed value. **Apply to draft** changes that field without submitting the form. Saving still uses the form's validation and permissions.

If a reviewer must approve the change, use [`RequestApproval()`](../06-actions/09-approvals.md#requesting-approval) on the action with the values the user confirmed. Sharing an approval doesn't share the conversation.

Use `Selection()` to offer individual records from a set of keys. Pass the table's component key to `Table()` to let the agent read applied filters and sorting and suggest changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/tables"

	"app/models"
)

var _ = filament.NewResource[models.Project]().
	Table(tables.NewTable().
		Columns(tables.NewTextColumn("name").
			Sortable(true))).
	Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").
			AgentContext(agents.NewAgentContext().
				Selection([]int64{4, 12}, []string{"name"}).
				Table("projects")),
	})
```

<DynamicSetting language="go" methods="Page() Record() Draft() Selection()" expressions="none" />

The browser sends permitted drafts and applied table controls to Filament with the question. The agent can read these snapshots on demand.

Table access excludes rows, pending filter edits and bulk selections. Away from the original page, the agent can still suggest changes but can't read the table's current settings.

The agent can read and suggest changes to sortable columns, permitted named sorts, non-numeric text filters and single selects with local options. For search, use a [custom filter form](../tables/filters#using-a-custom-filter-form).

Applying a `suggestChange` proposal reloads the original table on page 1 without selecting additional records.

## Offering read-only tools

Use `Tools()` to offer Laravel AI SDK tools under **Access** in private conversations. Filament replaces the agent's own tools with the user's choices from the original page and the applicable built-in tools:

```go
import (
	"context"
	"time"

	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
)

var today = ai.Function("today", "Read today's date in UTC.", func(context.Context, struct{}) (string, error) {
	return time.Now().UTC().Format(time.DateOnly), nil
}).WithSchema(ai.NoInput)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	Tools([]ai.Tool{today})
```

<DynamicSetting language="go" methods="Tools()" expressions="none" />

Give each tool a unique, nonblank name other than `readContext`, `suggestChange`, `editDraft`, `showView`, `askUser` or `requestAction`. Use `Tools([]ai.Tool{})` to remove all application tools.

Only register trusted, read-only tools that check permissions each time they run. Use the original page's context in a `Tools()` callback to offer a tool only while the caller may read its results. Removing a tool hides conversations that used it, even after deselection.

Don't add tools or private history through the agent's instructions or middleware. Filament withholds answers pending SDK tool approval, which doesn't confirm a suggestion or grant business approval.

## Offering resource tools

Use `ResourceTools()` to let the agent read, list, create or update a resource's records. Add each resource slug with its operations:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	ResourceTools(agents.NewResourceTools().
		Resource("orders", "read", "list", "create", "update").
		Resource("customers", "read", "list"))
```

<DynamicSetting language="go" methods="ResourceTools()" expressions="none" />

Each operation adds a tool under **Access**, such as `orders_read`, `orders_list`, `orders_create` and `orders_update`. Each named list in the resource's [API `Lists()`](../resources/api#choosing-attributes-and-lists) adds a tool such as `orders_list_active`. Use `ResourceTools(agents.NewResourceTools())` to remove them.

The resource must [declare its attributes](../resources/api#enabling-the-api). Tools read and write the same attributes as the [resource API](../resources/api), with the same `Only()`, list, search, filter, sort, grouping, [summary](../tables/summaries) and page settings, whether or not you enable its routes. Each call returns the API's JSON:API document.

On a resource backed by a [data source](../resources/data-sources), tools offer only what the source supports. Asking for a write the source doesn't define, or a read it can't serve, is a configuration error.

Create and update tools run the resource's registered `NewCreateAction()` or `NewEditAction()` straight away, with the same authorization, validation, [stale record checks](../resources/api#rejecting-stale-records) and approvals as the API. Like the API, a tool never requests approval, so when the create action requires it, a call succeeds only with an approved request's `meta.approvalId`. Filament offers a tool only while the user may view or create records, and checks access again on every call. To let the agent suggest changes for someone else to apply instead, [propose them from a task](#proposing-changes-for-review).

On a [nested resource](../resources/nesting), each tool also takes the key of each parent record, named after its route parameter, such as `project`. A call reads and writes only that parent's records, with the same checks as the nested API. Create and update tools take the values their actions allow for the link to the parent, such as a member's role, in `meta.pivot`, as the API [sends](../actions/relationships#sending-pivot-attributes-through-the-api) them, and returned records carry them as the API [reads](../actions/relationships#reading-pivot-attributes-through-the-api) them:

```json
{ "project": "42", "key": "7", "attributes": {}, "meta": { "pivot": { "role": "manager" } } }
```

Each call runs the panel's shared `Middleware()`, access check, tenant check and `TenantMiddleware()`, but not `APIMiddleware()`. Keep business restrictions in policies or shared middleware.

## Using resource tools without pages

Call `Tools()` on the same `NewResourceTools()` definition to use resource tools in any Laravel AI SDK agent, such as one behind your own chat endpoint. It checks that the authenticated user may access the panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
	"go.laravel.com/web"
)

var assistant = ai.Agent("order-assistant")

func Ask(r *web.Request) *web.Response {
	tools, err := agents.NewResourceTools().
		Resource("orders", "read", "list", "update").
		Tools(r, "staff")
	if err != nil {
		return web.Fail(err)
	}
	response, err := assistant.Prompt(r.FormValue("question")).Tools(tools...).Run(r)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]string{"answer": response.Text})
}
```

The panel may have no pages. For a panel with [tenancy](tenancy), use `TenantTools()` with the tenant instead, such as `TenantTools(r, "staff", team)`, which also checks that the user may access it.

## Offering views

Use `Views()` to let the agent show a view in a private answer. For example, offer a searchable projects table and a summary the agent writes from the user's notes:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
)

agents.NewAgent(ai.Agent("project-assistant")).
	Views([]*agents.View{
		agents.NewView("projects").
			Input("direction", "asc", "desc"),
		agents.NewResult("summary").
			Input("text"),
	})
```

<DynamicSetting language="go" methods="Views()" expressions="none" />

[Register the matching views in React](../../../ui/docs/03-custom-components.md#rendering-conversation-views). Give each view a unique name. View and input names can't be blank or numeric.

Each `Input()` requires a string of up to 8,000 bytes. Pass allowed values after the name to restrict it. An empty list allows free text.

The `showView` tool returns no records to the model. The model sees the names and allowed values, so don't include private data in them. If the agent requests the same view more than once in an answer, Filament uses the last valid inputs.

Use `agents.NewView()` with a [data source](../resources/data-sources). When filtering, searching, sorting or paging, the browser checks access on the original page before requesting records, without asking the agent again. Always authorize each read at the data source, since callers can request it directly.

Use `agents.NewResult()` for the agent's own analysis. It has no connection to the original records, so reopening shows the saved result without repeating the calculation or any action.

Use `Views([]*agents.View{})` to remove all views. If a view or its inputs are no longer allowed, the answer stays readable without that view.

## Sharing answers

Conversations are private by default. To offer a separate conversation with shared answers, return the whole audience, including the person asking, from `AudienceUsing()`. Check each participant's permission to see the answers with `AuthorizeUsing()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
	"go.laravel.com/auth"

	"app/models"
)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	}).
	AudienceUsing(func(ctx *filament.Context) ([]models.User, error) {
		query, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}

		return query.WhereEq("is_admin", true).Get(ctx)
	})
```

Filament checks resource access and, on record pages, record access for each participant. The agent's check is separate from the [discussion and presence check](../03-schemas/10-discussions.md#sharing-a-participant-check).

Sharing requires the author and at least one other authorized participant. If the audience changes or anyone loses access, the shared conversation becomes unavailable to everyone, including the author.

Shared conversations exclude private history, page data and tools. Other participants can read answers but can't continue the conversation or see the questions, unless the answers quote them.

Use `WithoutAudienceUsing()` to stop offering shared answers. You may [replace the assistant](../../../ui/docs/03-custom-components.md#replacing-the-assistant) for one panel or the whole application.

## Delegating a task

Use `Tasks(true)` to add **Delegate task** to the assistant. The requester starts a separate task and can return to history to check its progress, answer questions or read the result:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	Tasks(true)
```

<DynamicSetting language="go" methods="Tasks()" expressions="none" />

Configure an asynchronous [Laravel queue](https://laravel.com/go/docs/queues) and run `go run . queue:work` so the task can continue after sign-out. Put access checks in the panel, page, agent and action policies, since the worker has no browser session.

The requester chooses which saved values and read-only tools to include. Tasks offer read and list resource tools, but never create or update tools, because nobody is there to confirm a change. Tasks don't use unsaved drafts or table controls.

The agent can call `askUser` to pause until the assignee answers. Filament rechecks access and resumes as the original requester, passing the answer as the tool result. Use `Tasks(false)` to disable tasks, including access to existing tasks.

## Allowing a task to request an action

Pass the names of [retryable actions](../06-actions/01-overview.md#retrying-an-action-safely) registered on the resource to `TaskActions()`. On a record page, the requester chooses which actions a private task may request:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	Tasks(true).
	TaskActions([]string{"sync"})
```

<DynamicSetting language="go" methods="TaskActions()" expressions="none" />

Use an action that takes the current record and either no input or a fixed, flat schema of editable, submitted fields. Exclude passwords and uploads.

If the requester loses access to a result the agent received, Filament hides the task and prevents it from resuming.

The requester confirms the target and validated input. If the action [requires approval](../06-actions/09-approvals.md), the requester can check the decision and resume after review.

If the record changes, the agent must reconsider the change and request fresh confirmation. A cancellation request becomes **Stopped** when the agent stops. Stopping leaves completed actions intact and lets accepted work continue independently. Reopen the task to check those outcomes.

## Proposing changes for review

Add an action that [lets the reviewer apply changes](../06-actions/09-approvals.md#letting-the-reviewer-apply-changes) to `TaskActions()` to let a task propose changes to the record. For example, an assistant can draft a corrected delivery address for someone else to apply:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Order struct {
	ID              int64
	ManagerID       int64
	DeliveryAddress string
}

type AddressCorrection struct {
	DeliveryAddress string `json:"delivery_address"`
}

func managesOrder(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
	return auth.Allow(order != nil && auth.User[models.User](ctx).ID == order.ManagerID)
}

var correctAddress = actions.NewAction("correctAddress").
	Schema([]filament.Component{
		forms.NewTextInput("delivery_address").
			Required(true),
	}).
	RequiresApproval(actions.NewApproval().
		AppliedByReviewer(true).
		AuthorizeRequestUsing(func(ctx context.Context, order *Order, _ actions.ApprovalTarget) error {
			return auth.Allow(order != nil)
		}).
		AuthorizeDecisionUsing(managesOrder)).
	Retryable(true).
	Handler(func(ctx context.Context, order *Order, input AddressCorrection) (*Order, error) {
		order.DeliveryAddress = input.DeliveryAddress

		return order, model.Save(ctx, order)
	}).
	AuthorizeResultUsing(func(ctx context.Context, order *Order, _ filament.ActionRequest[AddressCorrection]) error {
		return auth.Allow(order != nil)
	})
```

Register the action on the order resource, with `delivery_address` as a resource attribute, then pass its name to `TaskActions([]string{"correctAddress"})`.

Once the requester confirms the values, Filament stores them as a request in the requester's name, without changing the order. The [timeline](../06-actions/09-approvals.md#reviewing-requests-in-a-timeline) shows that the assistant proposed it on the requester's behalf.

Someone else applies the changes with their own permissions. Nobody can apply their own request, and the agent can't decide or apply anything. When the requester resumes the task, the agent receives the reviewer's decision or how applying the changes ended.

If the requester may [run the action directly](../06-actions/09-approvals.md#letting-some-users-run-the-action-directly), confirming runs it instead of storing a proposal.

## Sharing a task

Use `TaskAudienceUsing()` to let the requester share the request, questions, replies and result with a fixed group. Authorize each participant as you would when [sharing answers](#sharing-answers):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/ai"
	"go.laravel.com/auth"

	"app/models"
)

var _ = agents.NewAgent(ai.Agent("project-assistant")).
	Tasks(true).
	AuthorizeUsing(func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	}).
	TaskAudienceUsing(func(ctx *filament.Context) ([]models.User, error) {
		query, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}

		return query.WhereEq("is_admin", true).Get(ctx)
	})
```

Include the requester and at least one other authorized user. The requester can reassign a question within that group without granting access to anything else. If the group changes or anyone loses access, the shared task becomes unavailable.

Shared tasks exclude page data, application tools and actions. Use `WithoutTaskAudienceUsing()` to remove the sharing option.

## Adding tasks to the inbox

Add `agents.TasksInbox()` to your [inbox](../03-schemas/09-inbox.md) sources to list outstanding questions, confirmations and reviews:

```go
import (
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

var _ = schemas.NewInbox().
	Sources(agents.TasksInbox())
```

The assignee can answer a question from the inbox, and the requester can confirm or decline a requested action, or resume once its review has a decision. **Open task** opens the task in the assistant. Filament refuses a response to a task that moved on after the inbox loaded.
