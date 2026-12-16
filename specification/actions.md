# Actions and saving data

[Specification index](README.md) · **Status: Draft**

## Introduction

An **action** defines something a user or another caller can do. It may perform shared application behavior, UI-only behavior, or both. Filament uses the term action across its Livewire-based and Inertia-based implementations.

## Panel-level shared actions

Shared application actions may be available directly within a panel without a resource or model. For example, an action could synchronize an external catalogue and be invoked from a custom page, API endpoint, or agent tool.

These use the same action contract: interface input mapping, authorization, application rules, execution, and outcomes. They are not a separate action type. Exposure through each interface is explicit.

## Reuse between panels

Action definitions or behavior can be reused between panels. Each panel independently configures exposure and interface presentation. Reuse and customization must preserve the action's application rules and the invoking panel's and resource's applicable access restrictions.

For example, customer and fulfilment panels can reuse cancellation behavior while providing different forms or confirmation messages.

## Actions in schemas

Actions can be created wherever they are needed in a schema, without requiring a resource or shared application execution. Navigating to a help page or opening a dialog are valid UI-only actions; they do not need an API or agent equivalent.

Actions and similar UI controls should share presentation configuration where they express the same things. Developers should not need a different way to configure the same visual treatment simply because a control is an action.

An action can combine shared application behavior with UI-specific interaction. Placing an action in a schema does not automatically expose it to an API or agent.

## Action interaction

Implementations must support these configurable UI capabilities around actions:

| Capability | Required support |
| --- | --- |
| Confirmation | Ask before execution, optionally depending on the current draft. Skipping confirmation never skips required input or validation. |
| Dialog content | Render schemas containing input, read-only content, or both in a dialog. |
| Multi-step input | Collect input across multiple steps where needed. |
| Cancellation | Cancel the interaction before execution. |
| Grouped controls | Group action controls into menus or button groups. |

These are UI capabilities, not requirements for an action's API or agent interface. Cancelling a dialog does not imply cancelling or undoing work already running.

Dialog sizing, placement, and stacking remain implementation-owned.

## Shared behavior and interface responsibilities

For shared application work, the action can describe its expected inputs through a typed input object. Each interface validates and transforms its own input, then maps it into that object. The action enforces its input contract and application rules. UI-only actions do not need to invent a shared execution contract.

This separation lets interfaces collect data differently while preserving the same business rules.

| The shared behavior defines | Examples |
| --- | --- |
| What it accepts | An input object whose fields and types describe the expected data. Its contents may include generic field-value data. |
| Who may run it | Permissions for the caller and the affected records. |
| When it may run | An order must still be awaiting dispatch before it can be cancelled. A refund may require [approval](work-and-reviews.md#approval-rounds) regardless of interface. |
| What happens | Save through the model, call an application service, or perform other application work. |
| How execution proceeds | Decide whether to continue or stop after a rejection or failure, and which changes are covered by a transaction. |
| What it returns | Application data and an outcome, independent of UI presentation or transport-specific responses. |
| What may not complete | Invalid input, denied access, changed record state, or work that succeeds only in part. |

| Interface | What it adds |
| --- | --- |
| UI | Fields and their validation/transformation, layout, buttons, confirmation dialogs, result presentation, and navigation. |
| HTTP API | Route, HTTP method, request fields and their validation/transformation, and HTTP responses. |
| Agent | Tool registration, discovery, argument validation/transformation, and tool results. |

Each interface owns mapping its validated, transformed input into the action's input object. Field names, types, and validation rules do not have to match between interfaces. API and agent definitions can be shared when their representations actually match; neither is the mandatory source for the other. Output representations and descriptions may also reuse shared definitions.

## Input objects, validation, and mapping

**Interfaces validate, transform, and map their input into the action's input object. The action works with that object and enforces its application rules.** Validation before a transformation may be different from validation afterward.

Typed input objects may contain specific fields, generic field-value data, or both. Standard actions must remain usable without developers defining a separate input type for every resource.

UI validation stays attached to the components collecting input and can support frontend feedback. Frontend checks do not replace server-side enforcement. Different interfaces may use different field names, representations, and validation rules while supplying the same action input.

## Errors and input mapping

**Each interface owns associating action errors with its inputs.** Shared actions communicate application-rule failures independently of UI field names or transport-specific request structures. A failure may identify affected action inputs where meaningful, or concern the whole action.

An interface may associate an error with one input, several inputs, or a group. Where no useful association exists, it must support a general error.

For example, several address fields may become one action input. An error about that input may belong to the whole address group rather than one field. The mapping need not be reversible.

## Write access

**Caller-supplied changes must obey server-side authorization and application rules, regardless of interface.** This applies to specific input fields and generic field-value data alike. Restrictions needed by all callers must not exist only in one interface.

Values supplied by trusted application behavior are distinct from values the caller is permitted to submit. They remain subject to the action's application rules.

Implementations may reuse framework authorization and existing application rules. This guarantee does not require a new permissions system or a separate resource-wide catalogue of writable fields.

## Results and response mapping

**Each interface maps the action's result into its own response.** Shared execution returns application data and an outcome, not presentation instructions.

| Interface | Owns |
| --- | --- |
| UI | Presentation of results, user feedback, and navigation. |
| HTTP API | HTTP response representation. |
| Agent | Tool response representation. |

Results may contain records or generic data. Using standard actions should not require bespoke result definitions for every resource.

## Bulk-action selection

Bulk actions must support inclusion and exclusion selection modes:

| Mode | Target records |
| --- | --- |
| Inclusion | Only explicitly selected records. |
| Exclusion | All records matching the selection scope, except explicitly deselected records. |

Selection may extend beyond the current page. Exclusion mode must support selecting across large paginated lists without requiring the caller to enumerate every included record ID.

Interfaces must make the selection mode and scope clear. Execution must not silently broaden the requested selection or include excluded records. Selection does not grant permission; applicable authorization and execution-time checks still apply.

Selection storage, request formats, pagination, and snapshot mechanisms remain implementation-owned.

## Partial success

**An action must be able to communicate partial success, not just success or failure. This is especially important for bulk actions.** Valid input does not guarantee that every requested record or step can be processed.

| Cause | Example |
| --- | --- |
| Checks during execution | A bulk cancellation cancels some orders but rejects others because of per-record authorization or changed order state. |
| Execution outcome | An action completes some of its intended work, but a later step fails. |

The result must distinguish completed work, work that did not complete, and work whose outcome is unknown, with reasons where appropriate for the caller. For bulk actions, callers must be able to distinguish five outcomes per record: completed, rejected by a check, failed during execution, never attempted, or unknown.

Each interface maps that information into its response. It may present a summary, but must not misrepresent a mixed outcome as blanket success or failure.

## Execution and transaction policies

**The shared action owns continuation and transaction policies.** These are execution decisions, not UI, API, or agent response settings.

| Decision | What it controls |
| --- | --- |
| Continue or stop | Whether to process more records or steps after a rejection or failure. |
| Transaction scope | Which changes should succeed or roll back together, where the persistence layer supports it. |

Stopping does not itself undo completed work. A database rollback does not automatically undo external side effects. Results must reflect what actually completed or was rolled back.

Different actions may use different policies. Defaults and execution-policy customization belong to each implementation and may follow its framework and persistence capabilities. The specification does not require independently configurable continuation or transaction controls.

## Retries and unknown outcomes

**Losing a response does not mean the action failed.** For example, a payment provider may have issued a refund even though the application received no reply. While the outcome is unknown, callers, including agents, must not automatically repeat the action unless it supports safe retries.

For actions that support safe retries, repeating the same request must not repeat its effects. Authorized callers can retrieve the result when known. Changing the targets or inputs requires a new request. An action cannot promise safe retries for external effects unless the application can prevent duplicates there too.

## Ongoing work

Actions can start work that continues beyond the initial call, including work handled by host-framework queues or durable workflows.

| Concern | Requirement or boundary |
| --- | --- |
| Initial result | Distinguish work being accepted from work completing. Successfully starting an import does not mean the import succeeded. |
| Later status and result | Authorized callers can inspect the ongoing work and its eventual outcome through the interfaces that expose it. |
| Execution | The host framework owns queues, durable execution, retries, and storage. Filament does not introduce its own workflow engine. |

This baseline does not require percentage progress, cancellation, or a particular status API. Each interface retains responsibility for presenting the status and outcome. [Delegated agent work](agent-interfaces.md#delegated-agent-work) has additional requirements for the agent's own task.

## Record duplication

Implementations must provide a configurable action for creating a record from an existing one.

| Concern | Required support |
| --- | --- |
| Copied data | Applications control which values and relationships are copied. |
| Safeguards | Apply source-access restrictions, creation authorization, input validation, and application rules. |
| Saving | Retain the existing saving customization capabilities. |

This does not require automatic deep copying or Eloquent-specific replication behavior.

## Import and export

Implementations must support configurable data import and export capabilities.

| Capability | Requirement |
| --- | --- |
| Import | Map and validate incoming values, with customizable record creation or updating. |
| Export | Configure which records and values are exported, respecting applicable access restrictions and selection scope. |
| Ongoing work and outcomes | Reuse the existing ongoing-work and partial-success concepts where applicable. |

File formats, storage, queueing, and chunking remain implementation-owned.

## Boundaries to preserve

- Removing an interface must not remove shared application rules. Its own field-validation rules may differ from those of another interface. Hiding a button is not authorization.
- UI and agent calls must not require an HTTP API endpoint to exist.
- Exposing an action through one interface must not automatically grant access through all interfaces. Exposure and caller permissions are separate concerns.
- Business logic may live in application services. Filament does not need to contain all of that logic.
- Actions may be UI-only. The shared input, execution, and output responsibilities above apply when an action performs shared application work.

## Saving data

Persistence must support three levels of customization:

| Approach | Required behavior |
| --- | --- |
| Use the default | Conventional model persistence needs no custom persistence code. |
| Modify the default | Customize part of persistence without replacing the entire process. |
| Replace the default | Replace persistence for one action without changing unrelated actions. |

The following parts must be independently customizable without rebuilding the whole action:

| Part | Example |
| --- | --- |
| Preparing data for persistence | Add an application-calculated value before saving. |
| Performing the write | Replace a model write with an application service. |
| Following a successful write | Perform additional application work using the saved result. |

Custom persistence must retain authorization, input-contract enforcement, and application rules; it does not replace interface input validation. Behavior required by every caller belongs in the shared action rather than only in a UI page. Redirects, toasts, and other presentation remain interface-owned.

These are customization boundaries, not prescribed hooks or transaction timing.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Forms and input](schemas-and-components.md#forms-tables-and-infolists) · [Agent confirmation](agent-interfaces.md#human-confirmation)

[Back to the specification index](README.md)
