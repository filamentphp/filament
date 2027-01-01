---
title: Agents
---

## Adding an agent to a panel

Use `agent()` to add **Ask assistant** to the topbar. Pass the class of your application's [Laravel AI SDK agent](https://laravel.com/docs/ai-sdk) to `Agent::make()`:

```php
use App\Ai\Agents\ProjectAssistant;
use App\Models\User;
use Filament\Agents\Agent;
use Filament\Panel;

Panel::make('admin')
    ->agent(
        Agent::make(ProjectAssistant::class)
            ->authorizeUsing(static fn (User $participant): bool => $participant->can('askAboutProjects')),
    );
```

Configure the panel's [authentication](05-authentication.md) and `canAccessPanel()` check. Your agent must implement `Conversational` and use the SDK's `Promptable` and `RemembersConversations` traits. Leave `messages()` to the SDK so new conversations start without private history.

Use the SDK's database conversation store or a store that implements `VerifiesConversationOwnership`. Only resume panel conversations through Filament so it can check access to previously shared values.

Install the SDK and publish its migrations if you haven't already. Publish the Filament migration for the panel, tenant, participants and original page of each conversation:

```bash
composer require laravel/ai:^1.7
php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"
php artisan vendor:publish --tag=filament-agents-migrations
php artisan migrate
```

## Choosing an agent for a resource or page

A new conversation uses the page's agent, then the resource's agent, then the panel's. You may enable an agent on just one page or resource without setting one on the panel:

```php
use App\Ai\Agents\EditingAssistant;
use App\Ai\Agents\ProjectAssistant;
use App\Models\Project;
use Filament\Agents\Agent;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->agent(Agent::make(ProjectAssistant::class))
    ->pages([
        'index' => Page::route('/'),
        'edit' => Page::route('/{record}/edit')
            ->agent(Agent::make(EditingAssistant::class)),
        'billing' => Page::route('/{record}/billing')
            ->agent(false),
    ]);
```

Use `agent(false)` to disable new conversations and context sharing on a page or resource. Use `agent(null)` to inherit again.

If you disable a page's agent, change its class or move its registration between the page, resource and panel, users can't reopen conversations that started there or used context from that page.

Opening a second project leaves the conversation with the original agent and project. Use **New conversation** to switch. **History** and the [collaboration center](../03-schemas/11-collaboration-center.md) reopen conversations without asking the agent again.

While an answer is pending, you may read previous answers but can't send another question or apply suggestions. If the answer fails, start a new conversation to continue.

## Choosing what users can share

In your page class, use `configureAgentContext()` to choose what appears under **Access**. By default, the assistant starts with no page data selected:

```php
use Filament\Agents\AgentContext;
use Filament\Resources\Pages\Page;

class EditProject extends Page
{
    public function configureAgentContext(AgentContext $context): AgentContext
    {
        return $context
            ->page(['currency' => 'GBP'])
            ->record(['name', 'description'])
            ->draft('edit', ['name']);
    }
}
```

Filament sends the question without adding selected values to the prompt. The agent can use `readContext` to read one permitted item at a time. Each answer shows which items the agent read and which application tools ran.

Filament checks access again on every read and returns current page and record values.

`record()` uses readable resource attributes. `draft()` takes a form key and state paths for visible, editable fields with scalar values, excluding passwords and uploads.

If the form edits a subject that Filament can't identify as a saved record, set a stable `subjectKey()` on the form. Without it, Filament omits those fields.

In a private conversation, users may allow reads from another page without changing the original agent or record. Drafts come only from the current page, and application tools and table suggestions only from the original page.

Removing a choice from a message stops new reads, not access to earlier messages. Use `agentContext(null)` to clear settings passed to the page's `agentContext()` or `table(null)` on the context to remove just the table.

Filament rechecks all previously shared pages, fields and tools before reopening a conversation or showing a new answer. Keep routes and record keys stable, and check additional restrictions against the supplied `$participant` in `authorizeUsing()`.

## Preselecting context for a new conversation

Use `defaultDraft()` to allow the assistant to read a field in a new private conversation. For example, users can ask for a better project name without first selecting it, and allow access to their notes if needed:

```php
use Filament\Agents\AgentContext;

AgentContext::make()
    ->defaultDraft('edit', ['name'])
    ->draft('edit', ['notes']);
```

Users can expand **Access** to change what the agent may read before sending. Opening another page, resuming a conversation or sharing answers never adds that page's defaults.

Use `defaultPage()`, `defaultRecord()` or `defaultTable()` in place of `page()`, `record()` or `table()` to preselect those items. Users always choose individual records and tools themselves.

<DynamicSetting language="php" methods="defaultPage() defaultRecord() defaultDraft()" expressions="none" />

## Allowing edits to an unsaved draft

Use `editableDraft()` to let users ask the agent to change a textarea or non-numeric text input on the original page. Add `defaultDraft()` for the same field to preselect it in **Access**:

```php
use Filament\Agents\AgentContext;

AgentContext::make()
    ->editableDraft('edit', ['name'])
    ->defaultDraft('edit', ['name']);
```

<DynamicSetting language="php" methods="editableDraft()" expressions="none" />

The agent chooses `editDraft` for an explicit edit request and `suggestChange` for proposals or unclear requests. Use `draft()` alone to always require review.

Filament shows the change with **Undo** and never submits the form. If the field changed while the agent was working, the user can review the suggestion instead. Reopening a conversation never repeats an edit.

## Reviewing suggestions

When a user shares a textarea or a non-numeric text input, the agent may suggest a replacement. The reply shows the current draft and lets the user edit the proposed value. **Apply to draft** changes that field without submitting the form. Saving still uses the form's validation and permissions.

If a reviewer must approve the change, use [`requestApproval()`](../06-actions/09-approvals.md#requesting-approval) on the action with the values the user confirmed. Sharing an approval doesn't share the conversation.

Use `selection()` to offer individual records from a set of keys. Pass the table's component key to `table()` to let the agent read applied filters and sorting and suggest changes:

```php
use App\Models\Project;
use Filament\Agents\AgentContext;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Resource::make(Project::class)
    ->table(Table::make()
        ->columns([
            TextColumn::make('name')
                ->sortable(),
        ]))
    ->pages([
        'index' => ListRecords::route('/')
            ->agentContext(AgentContext::make()
                ->selection([4, 12], ['name'])
                ->table('projects')),
    ]);
```

<DynamicSetting language="php" methods="page() record() draft() selection()" expressions="none" />

The browser sends permitted drafts and applied table controls to Filament with the question. The agent can read these snapshots on demand.

Table access excludes rows, pending filter edits and bulk selections. Away from the original page, the agent can still suggest changes but can't read the table's current settings.

The `suggestChange` tool can propose a sortable column, a named sort, or a change to a non-numeric text filter or single select with local options. For search, use a [custom filter form](../tables/filters#using-a-custom-filter-form).

Applying a suggestion reloads the original table on page 1 without selecting additional records.

## Offering read-only tools

Use `tools()` to offer specific Laravel AI tools under **Access** in private conversations. Filament replaces the agent's declared tools with the user's choices from the original page and the applicable built-in tools:

```php
use App\Ai\Agents\ProjectAssistant;
use App\Ai\Tools\ProjectSummary;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->tools([ProjectSummary::class]);
```

<DynamicSetting language="php" methods="tools()" expressions="none" />

Accept `Filament\Context $context` in the tool's constructor to use the original page's subject and verified tenant. Check the caller's permission in the shared action each time the tool runs, and return only the permitted fields.

Give each tool a unique, nonblank name other than `readContext`, `suggestChange`, `editDraft`, `showView`, `askUser` or `requestAction`. Use `tools([])` to remove all application tools.

Only offer trusted, read-only tools while the caller may read their results. Removing a tool hides conversations that used it, even after deselection.

Don't add tools or private history through the agent's instructions or middleware. Provider-hosted tools run outside Filament's permission checks. Filament withholds answers that use them or need SDK tool approval. SDK approval doesn't confirm a suggestion or grant business approval.

## Offering resource tools

Use `resourceTools()` to let the agent read, list, create or update a resource's records. Map each resource slug to its operations:

```php
use App\Ai\Agents\ProjectAssistant;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->resourceTools([
        'orders' => ['read', 'list', 'create', 'update'],
        'customers' => ['read', 'list'],
    ]);
```

<DynamicSetting language="php" methods="resourceTools()" expressions="none" />

Each operation adds a tool under **Access**, such as `orders_read`, `orders_list`, `orders_create` and `orders_update`. Each named list in the resource's [API `lists()`](../resources/api#choosing-attributes-and-lists) adds a tool such as `orders_list_active`. Use `resourceTools([])` to remove them.

The resource must [declare its attributes](../resources/api#enabling-the-api). Tools read and write the same attributes as the [resource API](../resources/api), with the same `only()`, list, search, filter, sort, grouping, [summary](../tables/summaries) and page settings, whether or not you enable its routes. Each call returns the API's JSON:API document.

On a resource backed by a [data source](../resources/data-sources), tools offer only what the source supports. Asking for a write the source doesn't define, or a read it can't serve, is a configuration error.

Create and update tools run the resource's registered `CreateAction` or `EditAction` straight away, with the same authorization, validation, [stale record checks](../resources/api#rejecting-stale-records) and approvals as the API. Like the API, a tool never requests approval, so when the create action requires it, a call succeeds only with an approved request's `meta.approvalId`. Filament offers a tool only while the user may view or create records, and checks access again on every call. To let the agent suggest changes for someone else to apply instead, [propose them from a task](#proposing-changes-for-review).

On a [nested resource](../resources/nesting), each tool also takes the key of each parent record, named after its route parameter, such as `project`. A call reads and writes only that parent's records, with the same checks as the nested API. Create and update tools take the values their actions allow for the link to the parent, such as a member's role, in `meta.pivot`, as the API [sends](../actions/relationships#sending-pivot-attributes-through-the-api) them, and returned records carry them as the API [reads](../actions/relationships#reading-pivot-attributes-through-the-api) them:

```json
{ "project": "42", "key": "7", "attributes": {}, "meta": { "pivot": { "role": "manager" } } }
```

An action with its own [`relationship()`](../actions/relationships#creating-related-records) can't back a create or update tool, since the tool has no argument for its parent record.

Each call runs the panel's shared `middleware()`, access check, tenant check and `tenantMiddleware()`, but not `apiMiddleware()`. Keep business restrictions in policies or shared middleware.

## Using resource tools without pages

Pass the same map to `ResourceTools::make()` to use resource tools in any Laravel AI agent, such as one behind your own chat endpoint. `getTools()` checks that the authenticated user may access the panel and the tenant you pass:

```php
namespace App\Ai\Agents;

use App\Models\Organization;
use Filament\Agents\ResourceTools;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

class OrderAssistant implements Agent, HasTools
{
    use Promptable;

    public function __construct(
        protected Organization $organization,
    ) {}

    public function instructions(): string
    {
        return 'Help staff find and update orders.';
    }

    public function tools(): iterable
    {
        return ResourceTools::make([
            'orders' => ['read', 'list', 'update'],
        ])->getTools('staff', tenant: $this->organization);
    }
}
```

The panel may have no pages. Pass `tenant` only for a panel with [tenancy](tenancy).

## Offering views

Use `views()` to let the agent show a view in a private answer. For example, offer a searchable projects table and a summary the agent writes from the user's notes:

```php
use App\Ai\Agents\ProjectAssistant;
use Filament\Agents\Agent;
use Filament\Agents\View;

Agent::make(ProjectAssistant::class)
    ->views([
        View::make('projects')
            ->input('direction', ['asc', 'desc']),
        View::result('summary')
            ->input('text'),
    ]);
```

<DynamicSetting language="php" methods="views()" expressions="none" />

[Register the matching views in React](../../../ui/docs/03-custom-components.md#rendering-conversation-views). Give each view a unique name. View and input names can't be blank or numeric.

Each `input()` requires a string of up to 8,000 bytes. Pass a nonempty list of allowed values to restrict it. An empty list allows free text.

The `showView` tool returns no records to the model. The model sees the names and allowed values, so don't include private data in them. If the agent requests the same view more than once in an answer, Filament uses the last valid inputs.

Use `View::make()` with a [data source](../resources/data-sources). When filtering, searching, sorting or paging, the browser checks access on the original page before requesting records, without asking the agent again. Always authorize each read at the data source, since callers can request it directly.

Use `View::result()` for the agent's own analysis. It has no connection to the original records, so reopening shows the saved result without repeating the calculation or any action.

Use `views([])` to remove all views. If a view or its inputs are no longer allowed, the answer stays readable without that view.

## Sharing answers

Conversations are private by default. To offer a separate conversation with shared answers, return the whole audience, including the person asking, from `audienceUsing()`. Check each participant's permission to see the answers with `authorizeUsing()`:

```php
use App\Ai\Agents\ProjectAssistant;
use App\Models\Project;
use App\Models\User;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->authorizeUsing(static fn (User $participant, Project $subject): bool => $participant->can('view', $subject))
    ->audienceUsing(static fn (Project $subject) => $subject->members);
```

Register this agent on a project resource page with a `{record}` route parameter. Filament checks the model's `viewAny` policy for each participant on resource pages and `view` on record pages.

Include any extra resource restrictions in `authorizeUsing()`. The agent's check is separate from the [discussion and presence check](../03-schemas/10-discussions.md#sharing-a-participant-check).

Sharing requires the author and at least one other authorized participant. If the audience changes or anyone loses access, the shared conversation becomes unavailable to everyone, including the author.

Shared conversations exclude private history, page data and tools. Other participants can read answers but can't continue the conversation or see the questions, unless the answers quote them.

Use `audienceUsing(null)` to stop offering shared answers. You may [replace the assistant](../../../ui/docs/03-custom-components.md#replacing-the-assistant) for one panel or the whole application.

## Delegating a task

Use `tasks()` to add **Delegate task** to the assistant. The requester starts a separate task and can return to history to check its progress, answer questions or read the result:

```php
use App\Ai\Agents\ProjectAssistant;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->tasks();
```

<DynamicSetting language="php" methods="tasks()" expressions="none" />

Configure an asynchronous [Laravel queue](https://laravel.com/docs/queues) and run `php artisan queue:work` so the task can continue after sign-out. Put access checks in the panel, page, agent and action policies, since the worker has no browser session.

The requester chooses which saved values and read-only tools to include. Tasks offer read and list resource tools, but never create or update tools, because nobody is there to confirm a change. Tasks don't use unsaved drafts or table controls.

The agent can call `askUser` to pause until the assignee answers. Filament rechecks access and resumes as the original requester, passing the answer as the tool result. Use `tasks(false)` to disable tasks, including access to existing tasks.

## Allowing a task to request an action

Pass the names of [retryable actions](../06-actions/01-overview.md#retrying-an-action-safely) registered on the resource to `taskActions()`. On a record page, the requester chooses which actions a private task may request:

```php
use App\Ai\Agents\ProjectAssistant;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->tasks()
    ->taskActions(['sync']);
```

<DynamicSetting language="php" methods="taskActions()" expressions="none" />

Use an action that takes the current record and either no input or a fixed, flat schema of editable, submitted fields. Exclude passwords and uploads.

If the requester loses access to a result the agent received, Filament hides the task and prevents it from resuming.

The requester confirms the target and validated input. If the action [requires approval](../06-actions/09-approvals.md), the requester can check the decision and resume after review.

If the record changes, the agent must reconsider the change and request fresh confirmation. A cancellation request becomes **Stopped** when the agent stops. Stopping leaves completed actions intact and lets accepted work continue independently. Reopen the task to check those outcomes.

## Proposing changes for review

Add an action that [lets the reviewer apply changes](../06-actions/09-approvals.md#letting-the-reviewer-apply-changes) to `taskActions()` to let a task propose changes to the record. For example, an assistant can draft a corrected delivery address for someone else to apply:

```php
use App\Actions\CorrectAddress;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Forms\Components\TextInput;

Action::make('correctAddress')
    ->schema([
        TextInput::make('delivery_address')
            ->required(),
    ])
    ->requiresApproval(
        Approval::make()
            ->appliedByReviewer()
            ->authorizeRequestUsing(static fn (User $user, Order $record): bool => $user->can('view', $record))
            ->authorizeDecisionUsing(static fn (User $user, Order $record): bool => $user->can('update', $record)),
    )
    ->retryable()
    ->authorizeResultUsing(static fn (User $user, ?Order $record): bool =>
        $record !== null && $user->can('view', $record))
    ->action(CorrectAddress::class);
```

Register the action on the order resource, with `delivery_address` as a resource attribute, then pass its name to `taskActions(['correctAddress'])`.

Once the requester confirms the values, Filament stores them as a request in the requester's name, without changing the order. The [timeline](../06-actions/09-approvals.md#reviewing-requests-in-a-timeline) shows that the assistant proposed it on the requester's behalf.

Someone else applies the changes with their own permissions. Nobody can apply their own request, and the agent can't decide or apply anything. When the requester resumes the task, the agent receives the reviewer's decision or how applying the changes ended.

If the requester may [run the action directly](../06-actions/09-approvals.md#letting-some-users-run-the-action-directly), confirming runs it instead of storing a proposal.

## Sharing a task

Use `taskAudienceUsing()` to let the requester share the request, questions, replies and result with a fixed group. On a project record page, authorize each participant as you would when [sharing answers](#sharing-answers):

```php
use App\Ai\Agents\ProjectAssistant;
use App\Models\Project;
use App\Models\User;
use Filament\Agents\Agent;

Agent::make(ProjectAssistant::class)
    ->tasks()
    ->authorizeUsing(static fn (User $participant, Project $subject): bool => $participant->can('view', $subject))
    ->taskAudienceUsing(static fn (Project $subject) => $subject->members);
```

Include the requester and at least one other authorized user. The requester can reassign a question within that group without granting access to anything else. If the group changes or anyone loses access, the shared task becomes unavailable.

Shared tasks exclude page data, application tools and actions. Use `taskAudienceUsing(null)` to remove the sharing option.

## Adding tasks to the inbox

Add `Tasks::inbox()` to your [inbox](../03-schemas/09-inbox.md) sources to list outstanding questions, confirmations and reviews:

```php
use Filament\Agents\Tasks;
use Filament\Schemas\Components\Inbox;

Inbox::make()
    ->sources([Tasks::inbox()]);
```

The assignee can answer a question from the inbox, and the requester can confirm or decline a requested action, or resume once its review has a decision. **Open task** opens the task in the assistant. Filament refuses a response to a task that moved on after the inbox loaded.
