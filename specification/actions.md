# Actions and saving data

[Specification index](README.md) · **Status: Draft**

## Introduction

An **action** describes something a caller can do. Opening a help dialog is an action. So is canceling an order. The first might never leave the page. The second needs to check whether the order has shipped, even when there's no page involved.

## Where actions belong

An action can belong to a resource or directly to a panel. For example, an action to sync a supplier's catalogue needs no model. You can offer it on a custom page, through an API, or as an agent tool. You choose each interface explicitly. Neither the UI nor an agent needs an HTTP API endpoint to run the action.

Panels can share an action definition or just its behavior. A customer and a member of the fulfillment team might see different forms and confirmation messages when canceling an order. Each panel controls how it offers cancellation, while preserving the shared rules and the access restrictions of the panel and resource in use.

## Action interaction

You can place an action anywhere in a [schema](schemas-and-components.md#schemas) and use the same styling options as similar controls. A UI-only action needs neither a resource nor a shared action behind it.

You can group actions in menus or button groups. An action can open a dialog containing a schema with inputs, read-only content, or both, and collect input over several steps.

Users can cancel before the action runs. Once work has started, closing the dialog doesn't necessarily stop or undo it.

## Confirmation

Confirmation establishes the user's intent to run a particular action on specific targets with the proposed inputs. It doesn't give blanket permission for future work.

The UI can ask for confirmation before execution, optionally based on the current draft. Skipping the prompt never skips required input or validation. [Agent interfaces](agent-interfaces.md#human-confirmation) have their own rules for when to ask.

Confirmation does not override permissions, application rules, or [freshness checks](reading-data.md#read-identifiers). An [approval](work-and-reviews.md#approval-rounds) records a review decision, not the user's intent to proceed. When both are required, neither substitutes for the other.

## Shared behavior and interface responsibilities

The shared action decides what input it accepts, who may act on which records, and when the work can proceed. It can use a model, call an application service, or perform other work. Removing an interface must not remove a rule that applies to all callers.

| Interface | How it offers the action and collects input | How it presents the result |
| --- | --- | --- |
| UI | Layout, buttons, fields, and confirmation dialogs | Feedback and navigation |
| HTTP API | Route, method, and request fields | HTTP response |
| Agent | Tool registration, discovery, and arguments | Tool result |

Interfaces can reuse matching definitions, including descriptions and output representations. Neither the API nor the agent interface has to derive its definition from the other.

## Input objects, validation, and mapping

A shared action can describe its input with a typed object containing specific fields, generic field-value data, or both. Standard actions must work without a custom input type for each resource.

Each interface validates and transforms its input, then maps it into the action's input object. Names, types, and validation rules can differ between interfaces. Even within one interface, validation before a transformation can differ from validation afterward. For example, a form can check the format of a currency amount before converting it to cents, while an API accepts an integer directly. The action enforces the same input contract and refund rules in both cases.

In the UI, validation stays with the components that collect the input. They can give immediate feedback, but client-side checks never replace server-side enforcement.

## Errors and input mapping

The action reports application-rule failures without assuming form field names or request structures. It can identify the affected action inputs or report a problem with the action as a whole.

Each interface can associate a failure with one input, several inputs, or a group. It must support a general error when no useful association exists. The mapping need not be reversible: if several fields form one address, an error about that address may belong to the whole group.

## Write access

The server must enforce authorization and application rules for every caller-supplied change, including generic field-value data. Hiding a button does not prevent an unauthorized write.

Trusted application code can supply values the caller cannot set, such as the identity of the employee issuing a refund. Those values still have to satisfy the action's application rules. Implementations can use existing policies and rules without introducing a new permission system or a resource-wide list of writable fields.

## Saving data

Conventional model saves need no custom persistence code. Developers can replace persistence for one action without affecting others, or customize any of three parts independently:

| Part | Example |
| --- | --- |
| Prepare the data | Calculate an order total before saving. |
| Perform the write | Call an application service instead of saving through the model. |
| Follow a successful write | Use the saved order to arrange delivery. |

Changing how an action saves data leaves interface validation, the action's input contract, authorization, and application rules in place. Implementations choose how to offer these customizations and how to time them relative to a transaction.

## Results and response mapping

A shared action returns an outcome and application data, not presentation instructions. The data can include records or generic values. Standard actions need no custom result type per resource. Each [interface](#shared-behavior-and-interface-responsibilities) turns the result into its own response.

## Partial success

An action can complete some work even when a later step fails. Its result must distinguish completed work, work that did not complete, and work whose outcome is unknown. Give reasons where appropriate for the caller. An interface can summarize a mixed outcome but must not report it as blanket success or failure.

For bulk actions, callers must be able to tell which of five outcomes applies to each record:

| Outcome | Example from a bulk cancellation |
| --- | --- |
| Completed | The action canceled the order. |
| Rejected by a check | The caller lacked permission or the order had already shipped. |
| Failed during execution | The action tried to save the cancellation and the write failed. |
| Never attempted | The action stopped before reaching the order. |
| Unknown | The fulfillment service did not report whether it canceled the order. |

## Execution and transaction policies

The shared action decides whether to continue with other records or steps after a rejection or failure. It also decides which changes succeed or roll back together where the persistence layer supports transactions. Implementations set defaults and need not offer separate controls for these decisions.

Stopping does not undo earlier work. Rolling back a database write does not recall a message already sent to a fulfillment service. Results must reflect what actually completed and what rolled back.

## Retries and unknown outcomes

**Losing a response does not mean the action failed.** A payment provider may have issued a refund even if it never replied. While the outcome is unknown, no caller, including an agent, may automatically repeat the action unless it supports safe retries.

For actions that support safe retries, repeating the same request must not repeat its effects. That guarantee extends to external effects, so the application must be able to prevent duplicates there too. Authorized callers can retrieve the result once known. Changing the targets or inputs requires a new request.

## Ongoing work

An action can start work that continues after the initial call. The first result must distinguish acceptance from completion: starting an import does not mean the import succeeded. Authorized callers can inspect the ongoing work and its eventual outcome through each interface that exposes it. Each interface chooses how to present that information.

The host framework handles queues, durable execution, retries, and storage. Filament does not introduce a workflow engine or require percentage progress, cancellation, or a particular status API. [Delegated agent work](agent-interfaces.md#delegated-agent-work) has additional requirements for the agent's own task.

## Bulk-action selection

Bulk actions must support two ways to select records, including across pages of a [list](reading-data.md#list-selection-capabilities):

| Mode | Target records |
| --- | --- |
| Inclusion | Only the records the caller explicitly selected. |
| Exclusion | All records matching the selection scope except those the caller explicitly deselected. |

For example, a caller can select every order matching a filter and then deselect two orders without listing every included ID. Each interface must make the mode and scope clear. Execution must not silently broaden the selection or include excluded records. The action still checks permissions and application rules at execution time.

## Record duplication

Developers can configure an action to create a record from an existing one, choosing which values and relationships to copy. The action must check access to the source and permission to create the new record, validate input, enforce application rules, and support the usual [saving customizations](#saving-data). It need not copy every related record recursively.

## Import and export

Developers can configure imports to map and validate incoming values and customize how records are created or updated. For exports, they can choose which records and values to include within the caller's access restrictions and selection scope.

Both operations follow the same rules for [ongoing work](#ongoing-work) and [partial success](#partial-success) when applicable.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Forms and input](forms.md) · [Agent confirmation](agent-interfaces.md#human-confirmation)

[Back to the specification index](README.md)
