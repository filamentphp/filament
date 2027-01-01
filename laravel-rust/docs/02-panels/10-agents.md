---
title: Agents
---

## Adding an agent to a panel

Use `agent()` to add **Ask assistant** to the topbar. Pass your application's Laravel AI SDK agent to `Agent::new()`:

```rust
use filament::Panel;
use filament::agents::Agent;

use crate::models::User;

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Answer questions about the selected projects.")]
struct Advisor;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .agent(
        Agent::new(Advisor)
            .authorize_using(|_, participant: User| async move { Ok(participant.editor) }),
    )
```

Enable Filament's `agents` feature and configure [authentication](05-authentication.md), a database driver and Laravel's AI settings. Use a `Clone` agent with `String` output. Leave `messages()` empty so that only the conversation supplies history.

Create a migration in `database/migrations` for the SDK's conversation tables if you haven't already:

```rust
laravel::ai::tables!();
```

In a second migration, create Filament's conversation directory. Run `cargo run -- migrate` before opening the panel:

```rust
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    filament::agents::migrate_agent_conversations(transaction).await
}
```

## Choosing an agent for a resource or page

A new conversation uses the page's agent, then the resource's agent, then the panel's. You may enable an agent on just one page or resource without setting one on the panel:

```rust
use filament::agents::Agent;
use filament::resources::Resource;
use filament::resources::pages::Page;

use crate::models::{Project, User};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Answer questions about the selected projects.")]
struct Advisor;

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Suggest clearer project names.")]
struct EditingAssistant;

Resource::<_, User>::new(Project::query)
    .agent(Agent::new(Advisor))
    .pages([
        ("index", Page::route("/")),
        ("edit", Page::route("/{record}/edit")
            .agent(Agent::new(EditingAssistant))),
        ("billing", Page::route("/{record}/billing")
            .without_agent()),
    ])
```

Use `without_agent()` to disable new conversations and context sharing on a page or resource. Use `inherit_agent()` to inherit again.

If you disable a page's agent, change its type or move its registration between the page, resource and panel, users can't reopen conversations that started there or used context from that page.

Opening a second project leaves the conversation with the original agent and project. Use **New conversation** to switch. **History** and the [collaboration center](../03-schemas/11-collaboration-center.md) reopen conversations without asking the agent again.

While an answer is pending, you may read previous answers but can't send another question or apply suggestions. If the answer fails, start a new conversation to continue.

## Choosing what users can share

Use `agent_context()` to choose what appears under **Access**. By default, the assistant starts with no page data selected:

```rust
use filament::agents::AgentContext;
use filament::resources::pages::Page;

use crate::models::Project;

Page::route("/{record}/edit")
    .agent_context(
        AgentContext::new()
            .page([("currency", "GBP")])
            .record([Project::name])
            .draft("edit", ["name"]),
    )
```

Filament sends the question without adding selected values to the prompt. The agent can use `readContext` to read one permitted item at a time. Each answer shows which items the agent read and which application tools ran.

Filament checks access again on every read and returns current page and record values.

`record()` uses readable resource attributes. `draft()` takes a form key and state paths for visible, editable fields with scalar values, excluding passwords and uploads.

If the form edits a subject that Filament can't identify as a saved record, set a stable `subject_key()` on the form. Without it, Filament omits those fields.

In a private conversation, users may allow reads from another page without changing the original agent or record. Drafts come only from the current page, and application tools and table suggestions only from the original page.

Removing a choice from a message stops new reads, not access to earlier messages. Use `without_agent_context()` on the page to clear its context settings or `without_table()` on the context to remove just the table.

Filament rechecks all previously shared pages, fields and tools before reopening a conversation or showing a new answer. Keep routes and record keys stable, and check additional restrictions against the supplied `participant` in `authorize_using()`.

## Preselecting context for a new conversation

Use `default_draft()` to allow the assistant to read a field in a new private conversation. For example, users can ask for a better project name without first selecting it, and allow access to their notes if needed:

```rust
use filament::agents::AgentContext;

AgentContext::new()
    .default_draft("edit", ["name"])
    .draft("edit", ["notes"])
```

Users can expand **Access** to change what the agent may read before sending. Opening another page, resuming a conversation or sharing answers never adds that page's defaults.

Use `default_page()`, `default_record()` or `default_table()` in place of `page()`, `record()` or `table()` to preselect those items. Users always choose individual records and tools themselves.

<DynamicSetting language="rust" methods="default_page() default_record() default_draft()" expressions="none" />

## Allowing edits to an unsaved draft

Use `editable_draft()` to let users ask the agent to change a textarea or non-numeric text input on the original page. Add `default_draft()` for the same field to preselect it in **Access**:

```rust
use filament::agents::AgentContext;

AgentContext::new()
    .editable_draft("edit", ["name"])
    .default_draft("edit", ["name"])
```

<DynamicSetting language="rust" methods="editable_draft()" expressions="none" />

The agent chooses `editDraft` for an explicit edit request and `suggestChange` for proposals or unclear requests. Use `draft()` alone to always require review.

Filament shows the change with **Undo** and never submits the form. If the field changed while the agent was working, the user can review the suggestion instead. Reopening a conversation never repeats an edit.

## Reviewing suggestions

When a user shares a textarea or a non-numeric text input, the agent may suggest a replacement. The reply shows the current draft and lets the user edit the proposed value. **Apply to draft** changes that field without submitting the form. Saving still uses the form's validation and permissions.

If a reviewer must approve the change, use [`request_approval()`](../06-actions/09-approvals.md#requesting-approval) on the action with the values the user confirmed. Sharing an approval doesn't share the conversation.

Use `selection()` to offer individual records from a set of keys. Pass the table's component key to `table()` to let the agent read applied filters and sorting and suggest changes:

```rust
use filament::agents::AgentContext;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .table(|table| table.columns([
        TextColumn::new(Project::name)
            .sortable(true),
    ]))
    .pages([("index", ListRecords::route("/")
        .agent_context(
            AgentContext::new()
                .selection([4, 12], [Project::name])
                .table("projects"),
        ))])
```

<DynamicSetting language="rust" methods="page() record() draft() selection()" expressions="none" />

The browser sends permitted drafts and applied table controls to Filament with the question. The agent can read these snapshots on demand.

Table access excludes rows, pending filter edits and bulk selections. Away from the original page, the agent can still suggest changes but can't read the table's current settings.

The `suggestChange` tool can propose a sortable column, a named sort, or a change to a non-numeric text filter or single select with local options. For search, use a [custom filter form](../tables/filters#using-a-custom-filter-form).

Applying a suggestion reloads the original table on page 1 without selecting additional records.

## Offering read-only tools

Use `tools()` to offer Laravel AI SDK application functions under **Access** in private conversations. Filament replaces the agent's own tools with the user's choices from the original page and the applicable built-in tools:

```rust
use filament::agents::Agent;
use laravel::ai::{Tool, ToolOutput};
use serde_json::json;

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Answer questions about project deadlines.")]
struct Advisor;

let today = Tool::dynamic(
    "today",
    "Read today's date.",
    json!({"type": "object", "properties": {}, "additionalProperties": false}),
    |_, _| async { Ok(ToolOutput::text(laravel::now().date().to_string())) },
);

Agent::new(Advisor)
    .tools([today])
```

<DynamicSetting language="rust" methods="tools()" expressions="none" />

Give each tool a unique, nonblank name other than `readContext`, `suggestChange`, `editDraft`, `showView`, `askUser` or `requestAction`. Use `tools(Tools::new())` from `laravel::ai::Tools` to remove all application tools.

Only register trusted, read-only tools that check permissions each time they run. Return `Tools` from a `tools()` callback using the original page's context to offer a tool only while the caller may read its results. Removing a tool hides conversations that used it, even after deselection.

Don't add tools or private history through the agent's instructions or middleware. Filament withholds answers pending SDK tool approval, which doesn't confirm a suggestion or grant business approval.

## Offering resource tools

Use `resource_tools()` to let the agent read, list, create or update a resource's records. Add each resource slug with its operations:

```rust
use filament::agents::{Agent, ResourceTools};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Help staff find and update orders.")]
struct Advisor;

Agent::new(Advisor)
    .resource_tools(
        ResourceTools::new()
            .resource("orders", ["read", "list", "create", "update"])
            .resource("customers", ["read", "list"]),
    )
```

<DynamicSetting language="rust" methods="resource_tools()" expressions="none" />

Each operation adds a tool under **Access**, such as `orders_read`, `orders_list`, `orders_create` and `orders_update`. Each named list in the resource's [API `lists()`](../resources/api#choosing-attributes-and-lists) adds a tool such as `orders_list_active`. Use `resource_tools(ResourceTools::new())` to remove them.

The resource must [declare its attributes](../resources/api#enabling-the-api). A model resource must also call `api()`, `api_from_extension()`, `pages()` or `pages_from_extension()`, which choose how it finds the caller. Use `api(false)` to offer tools without API routes. Tools read and write the same attributes as the [resource API](../resources/api), with the same `only()`, list, search, filter, sort, grouping, [summary](../tables/summaries) and page settings, whether or not you enable its routes. Each call returns the API's JSON:API document.

On a resource backed by a [data source](../resources/data-sources), tools offer only what the source supports. Asking for a write the source doesn't define, or a read it can't serve, is a configuration error.

Create and update tools run the resource's registered `CreateAction` or `EditAction` straight away, with the same authorization, validation and [stale record checks](../resources/api#rejecting-stale-records) as the API. Filament offers a tool only while the user may view or create records, and checks access again on every call. To let the agent suggest changes for someone else to apply instead, [propose them from a task](#proposing-changes-for-review).

On a [nested resource](../resources/nesting), each tool also takes the key of each parent record, named after its route parameter, such as `project`. A call reads and writes only that parent's records, with the same checks as the nested API. Create and update tools take the values their actions allow for the link to the parent, such as a member's role, in `meta.pivot`, as the API [sends](../actions/relationships#sending-pivot-attributes-through-the-api) them, and returned records carry them as the API [reads](../actions/relationships#reading-pivot-attributes-through-the-api) them:

```json
{ "project": "42", "key": "7", "attributes": {}, "meta": { "pivot": { "role": "manager" } } }
```

An action with its own [`relationship()`](../actions/relationships#creating-related-records) can't back a create or update tool, since the tool has no argument for its parent record.

Each call runs the panel's shared `middleware()`, access check, tenant check and `tenant_middleware()`, but not `api_middleware()`. Keep business restrictions in resource authorization or shared middleware.

## Using resource tools without pages

Call `tools()` on the same `ResourceTools` to use resource tools in any Laravel AI SDK agent, such as one behind your own chat route. It checks that the request's user may access the panel and the tenant you pass:

```rust
use filament::agents::ResourceTools;
use laravel::ai::{Agent as _, Tools};
use laravel::http::Request;

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Help staff find and update orders.")]
struct OrderAssistant;

async fn ask(mut request: Request) -> laravel::Result<String> {
    let tools: Tools<OrderAssistant> = ResourceTools::new()
        .resource("orders", ["read", "list", "update"])
        .tools(&mut request, "staff")
        .await?;
    let answer = OrderAssistant
        .prompt("Which orders are waiting for payment?")
        .tools(tools)
        .await?;
    Ok(answer.text)
}
```

The panel may have no pages. For a panel with [tenancy](tenancy), pass the panel ID and tenant instead, such as `.tools(&mut request, ("app", &organization))`.

## Offering views

Use `views()` to let the agent show a view in a private answer. For example, offer a searchable projects table and a summary the agent writes from the user's notes:

```rust
use filament::agents::{Agent, View};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Answer questions about the selected projects.")]
struct Advisor;

Agent::new(Advisor)
    .views([
        View::new("projects")
            .input_with_options("direction", ["asc", "desc"]),
        View::result("summary")
            .input("text"),
    ])
```

<DynamicSetting language="rust" methods="views()" expressions="none" />

[Register the matching views in React](../../../ui/docs/03-custom-components.md#rendering-conversation-views). Give each view a unique name. View and input names can't be blank or numeric.

Each input requires a string of up to 8,000 bytes. Use `input()` for free text or `input_with_options()` to restrict the allowed values. An empty list allows free text.

The `showView` tool returns no records to the model. The model sees the names and allowed values, so don't include private data in them. If the agent requests the same view more than once in an answer, Filament uses the last valid inputs.

Use `View::new()` with a [data source](../resources/data-sources). When filtering, searching, sorting or paging, the browser checks access on the original page before requesting records, without asking the agent again. Always authorize each read at the data source, since callers can request it directly.

Use `View::result()` for the agent's own analysis. It has no connection to the original records, so reopening shows the saved result without repeating the calculation or any action.

Use `views([])` to remove all views. If a view or its inputs are no longer allowed, the answer stays readable without that view.

## Sharing answers

Conversations are private by default. To offer a separate conversation with shared answers, return the whole audience, including the person asking, from `audience_using()`. Check each participant's permission to see the answers with `authorize_using()`:

```rust
use filament::agents::Agent;
use laravel::OrAbort;

use crate::models::{Project, User};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Answer questions about the selected project.")]
struct Advisor;

Agent::new(Advisor)
    .authorize_using(|context, participant: User| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(participant.editor && participant.organization_id == project.organization_id)
    })
    .audience_using(|context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        context.new_query::<User>()?
            .filter(User::organization_id.eq(project.organization_id))
            .filter(User::editor.eq(true))
            .get()
            .await
    })
```

Register this agent on a project record page. Use an `Authenticatable` model whose authentication ID is its primary key and whose type matches the resource's access type. `authorize_using()` may return a `bool` or `laravel::auth::Access` in the result.

Filament checks resource access and, on record pages, record access for each participant. The agent's check is separate from the [discussion and presence check](../03-schemas/10-discussions.md#sharing-a-participant-check).

Sharing requires the author and at least one other authorized participant. If the audience changes or anyone loses access, the shared conversation becomes unavailable to everyone, including the author.

Shared conversations exclude private history, page data and tools. Other participants can read answers but can't continue the conversation or see the questions, unless the answers quote them.

Use `without_audience_using()` to stop offering shared answers. You may [replace the assistant](../../../ui/docs/03-custom-components.md#replacing-the-assistant) for one panel or the whole application.

## Delegating a task

Use `tasks(true)` to add **Delegate task** to the assistant. The requester starts a separate task and can return to history to check its progress, answer questions or read the result:

```rust
use filament::agents::Agent;

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Review the selected projects.")]
struct Advisor;

Agent::new(Advisor)
    .tasks(true)
```

<DynamicSetting language="rust" methods="tasks()" expressions="none" />

On resources, use `pages()` rather than `pages_from_extension()` so the worker can recheck access.

Configure an asynchronous Laravel queue and run `cargo run -- queue:work` so the task can continue after sign-out. Put access checks in the panel, page, agent and action policies, since the worker has no browser session.

The requester chooses which saved values and read-only tools to include. Tasks offer read and list resource tools, but never create or update tools, because nobody is there to confirm a change. When the agent has resource tools or a `tools()` callback, tasks accept any of its tools only with `authorize_using()` or a [profile page](05-authentication.md#enabling-a-profile-page), so Filament can recheck the requester before each call. Tasks don't use unsaved drafts or table controls.

The agent can call `askUser` to pause until the assignee answers. Filament rechecks access and resumes as the original requester, passing the answer as the tool result. Use `tasks(false)` to disable tasks, including access to existing tasks.

## Allowing a task to request an action

Use `agent_tasks(true)` on a [retryable action](../06-actions/01-overview.md#retrying-an-action-safely) to make its typed handler available to the worker. Register it on the resource and pass its name to `task_actions()`. On a record page, the requester chooses which actions a private task may request:

```rust
use filament::actions::{Action, ResultContext};
use filament::agents::Agent;
use filament::resources::Resource;

use crate::models::{Project, User};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Check the selected project and sync it when it is out of date.")]
struct Advisor;

async fn sync_project(user: &User, mut project: Project) -> laravel::Result<()> {
    if !user.editor || project.organization_id != user.organization_id {
        return Err(laravel::abort(403));
    }

    project.update().status("synced").await?;
    Ok(())
}

let sync = Action::new("sync")
    .retryable(true)
    .record_handler(sync_project)
    .authorize_result_using(|user: &User, context: ResultContext<'_, Project>| {
        user.editor && context.record.is_some_and(|project| project.organization_id == user.organization_id)
    })
    .agent_tasks(true);

Resource::<_, User>::new(Project::query)
    .modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
    .actions([&sync])
    .agent(Agent::new(Advisor)
        .tasks(true)
        .task_actions(["sync"]))
```

<DynamicSetting language="rust" methods="task_actions()" expressions="none" />

Use an action that takes the current record and either no input or a fixed, flat schema of editable, submitted fields. Exclude passwords and uploads. The worker needs a `Send + Sync + 'static` handler and input that supports `Serialize` and `Deserialize`.

Use `agent_tasks(false)` to withdraw an action from all agents. If the requester loses access to a result the agent received, Filament hides the task and prevents it from resuming.

The requester confirms the target and validated input. If the action [requires approval](../06-actions/09-approvals.md), the requester can check the decision and resume after review.

If the record changes, the agent must reconsider the change and request fresh confirmation. A cancellation request becomes **Stopped** when the agent stops. Stopping leaves completed actions intact and lets accepted work continue independently. Reopen the task to check those outcomes.

## Proposing changes for review

Add an action that [lets the reviewer apply changes](../06-actions/09-approvals.md#letting-the-reviewer-apply-changes) to `task_actions()` to let a task propose changes to the record. For example, an assistant can draft a corrected delivery address for someone else to apply:

```rust
use filament::actions::{Action, Approval, ApprovalContext, ResultContext};
use filament::forms::TextInput;
use laravel::model::model;
use serde::{Deserialize, Serialize};

use crate::models::User;

#[model]
struct Order {
    id: u64,
    organization_id: u64,
    delivery_address: String,
}

#[derive(Deserialize, Serialize)]
struct AddressCorrection {
    delivery_address: String,
}

async fn correct_address(user: &User, mut order: Order, input: AddressCorrection) -> laravel::Result<()> {
    if !user.editor || order.organization_id != user.organization_id {
        return Err(laravel::abort(403));
    }

    order.update().delivery_address(input.delivery_address).await?;
    Ok(())
}

let correct = Action::new("correctAddress")
    .schema([
        TextInput::new(Order::delivery_address)
            .required(true),
    ])
    .retryable(true)
    .handler(correct_address)
    .requires_approval(Approval::new()
        .applied_by_reviewer(true)
        .authorize_request_using(|user: &User, context: ApprovalContext<'_, Order>| {
            context.record.is_some_and(|order| order.organization_id == user.organization_id)
        })
        .authorize_decision_using(|user: &User, context: ApprovalContext<'_, Order>| {
            user.editor && context.record.is_some_and(|order| order.organization_id == user.organization_id)
        }))
    .authorize_result_using(|user: &User, context: ResultContext<'_, Order>| {
        context.record.is_some_and(|order| order.organization_id == user.organization_id)
    })
    .agent_tasks(true);
```

Register the action on the order resource, with `delivery_address` as a resource attribute, then pass its name to `task_actions(["correctAddress"])`.

Once the requester confirms the values, Filament stores them as a request in the requester's name, without changing the order. The [timeline](../06-actions/09-approvals.md#reviewing-requests-in-a-timeline) shows that the assistant proposed it on the requester's behalf.

Someone else applies the changes with their own permissions. Nobody can apply their own request, and the agent can't decide or apply anything. When the requester resumes the task, the agent receives the reviewer's decision or how applying the changes ended.

If the requester may [run the action directly](../06-actions/09-approvals.md#letting-some-users-run-the-action-directly), confirming runs it instead of storing a proposal.

## Sharing a task

Use `task_audience_using()` to let the requester share the request, questions, replies and result with a fixed group. On a project record page, authorize each participant as you would when [sharing answers](#sharing-answers):

```rust
use filament::agents::Agent;
use laravel::OrAbort;

use crate::models::{Project, User};

#[derive(Clone)]
#[laravel::ai::agent(instructions = "Review the project plan.")]
struct Advisor;

Agent::new(Advisor)
    .tasks(true)
    .authorize_using(|context, participant: User| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(participant.editor && participant.organization_id == project.organization_id)
    })
    .task_audience_using(|context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        context.new_query::<User>()?
            .filter(User::organization_id.eq(project.organization_id))
            .filter(User::editor.eq(true))
            .get()
            .await
    })
```

Include the requester and at least one other authorized user. The requester can reassign a question within that group without granting access to anything else. If the group changes or anyone loses access, the shared task becomes unavailable.

Shared tasks exclude page data, application tools and actions. Use `without_task_audience_using()` to remove the sharing option.

## Adding tasks to the inbox

Add `Tasks::inbox()` to your [inbox](../03-schemas/09-inbox.md) sources to list outstanding questions, confirmations and reviews:

```rust
use filament::agents::Tasks;
use filament::schemas::Inbox;

Inbox::new()
    .sources([Tasks::inbox()])
```

The assignee can answer a question from the inbox, and the requester can confirm or decline a requested action, or resume once its review has a decision. **Open task** opens the task in the assistant. Filament refuses a response to a task that moved on after the inbox loaded.
