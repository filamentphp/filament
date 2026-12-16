# Agent interfaces

[Specification index](README.md) · **Status: Draft**

## Introduction

Agents can respond with text, interact with the current page, and render [UI within conversations](#ui-within-conversations) through tool calls. Filament also supports exposing authorized context and explicitly configured actions through MCP. MCP clients need not render the UI.

## Built-in panel agent experience

Filament provides a usable, configurable agent interface for panels that enable it, rather than only integration hooks for applications to build their own. Agentic work is part of the panel experience alongside its pages and actions.

| Capability | Expected behavior |
| --- | --- |
| Task continuity | Users can continue an agent-assisted task while navigating between panel pages. |
| Context sharing | Users have clear control over which current page, record, selection, or unsaved input is shared, within the application's permitted context. Navigation alone does not grant access to new context. |
| Customization | Applications can customize or replace the experience. Layout and interaction mechanics belong to each implementation. |

Continuing a task does not change its targets or permissions merely because the user opens another page. Existing context, authorization, and confirmation safeguards still apply.

Users can return to previous conversations through the [collaboration center](collaboration.md#collaboration-center). Resuming a conversation does not repeat earlier actions.

## Context and authority

Agents receive explicitly permitted application and page context, which may include selected records, filters, and unsaved input. Page access does not grant unrestricted access to page state, arbitrary browser control, or broader application permissions.

Agents use explicitly exposed reads and actions. Existing record and field-access restrictions, input validation, application rules, and required confirmations and approvals still apply, including through MCP.

For user-requested work, agents act on behalf of the requesting user by default. They cannot borrow or combine other discussion participants' permissions. Authorization is checked when the action executes.

For a shared response, limit context to information permitted for the intended audience before giving it to the agent. Check access again when sharing the result. A private answer cannot be shared more widely merely by changing its destination.

Make gaps in the supplied context clear without revealing restricted information. For example, a summary based on the latest 20 complaints must not imply that it covers every complaint.

## Delegated agent work

**A user can ask an agent to continue a specific task after they leave the application.** For example, an agent can review a catalogue and prepare corrections for the user to consider later.

An agent can also start an [ongoing application action](actions.md#ongoing-work), such as an import, and report its acceptance and later outcome. The agent itself need not keep running for the import to finish.

| Capability | Required behavior |
| --- | --- |
| Scope | Keep the requesting user, task, and intended audience clear. Leaving the page or resuming work does not expand the request. |
| Progress | Users can inspect progress, completed work, failures, and outstanding questions. Results can include findings, [stored proposals](work-and-reviews.md#stored-proposals), and action outcomes. |
| Human input | Work can pause for clarification, confirmation, or review. Authorized users can respond through their [work inbox](work-and-reviews.md#work-inbox). Reassigning a question does not change the requesting user or expand the audience. |
| Resuming | Work can resume once an authorized person supplies the required input. Recheck [context and authority](#context-and-authority) before continuing. If a decision relied on [stale information](reading-data.md#read-identifiers), reconsider it before acting. |
| Cancellation | Users can request cancellation. Distinguish a request from an actual stop and report what completed or continues independently. Cancellation does not undo completed work. |

Delegation requires an explicit user request. [Autonomous work](future-scope.md#ideas-still-under-consideration) remains outside the initial scope.

## Human–agent handoff

Users can request agent help with permitted current form data or selected records, then bring suggestions back into their work without copying them out of chat.

| Capability | Expected behavior |
| --- | --- |
| Review and adjustment | Users can review, adjust, and confirm suggested changes before applying them to a draft. |
| Table suggestions | Users can review and apply supported searches, filters, and sorting to the current table. Changing the view must not silently broaden a selection for a [bulk action](actions.md#bulk-action-selection). |
| Preserve edits | Applying a suggestion preserves unrelated input and does not silently overwrite changes made since the agent received its context. |
| Saving | Applying a suggestion to a draft is distinct from saving. Saving uses the normal validation, authorization, and application rules. |

Applying a suggestion to a draft does not require a [stored proposal](work-and-reviews.md#stored-proposals).

## Human confirmation

| Requirement | Boundary |
| --- | --- |
| Application policy | Where Filament does not already require confirmation, applications decide which agent-invoked actions require it. |
| Scope | Confirmation identifies the intended action, targets, and proposed inputs; it is not blanket permission for future work. |
| Changes | Material changes to the confirmed action, targets, or inputs require renewed confirmation. |
| Existing safeguards | Confirmation does not override permissions, application rules, or stale-context checks. |

Confirmation records the user's intent. It does not replace a required [approval](work-and-reviews.md#approval-rounds).

## Participation in discussions

| Capability | Boundary |
| --- | --- |
| Shared conversation | Where agent participation is enabled, people can discuss a page together and mention the agent to involve it in the same conversation. |
| Addressing people or the agent | Mentioning a collaborator selects discussion; mentioning the agent selects an agent request. Users can also choose through a visible control, without needing to type a mention. The intended mode is clear before sending. |
| Permitted context | Involving the agent shares only permitted messages and application context, not unrestricted conversation history or page state. |
| Action authority | Participating in a discussion does not itself grant permission to execute actions. Existing safeguards and required confirmations still apply. |

People should be able to talk to each other without every message triggering agent work. The mode controls whom a message addresses, not who can read the conversation. Switching modes does not itself cancel work already running.

The control's layout and exact mention-handling behavior belong to each implementation.

## UI within conversations

| Capability | Boundary |
| --- | --- |
| Render an application-defined view | A tool can render a configured table with supported filters and sorting. The application fetches the data, so the agent need not handle the dataset. This works even when the dataset is too large to pass through the model. |
| Render agent-processed data | An agent may fetch permitted data through read tools, process it, and supply it to a rendering tool. This supports presentations of derived data without requiring a corresponding application-defined view. |
| Render other data views | Both paths also apply to widgets where supported. For example, an agent can render an application-defined chart with supported filters applied. |
| Application-controlled rendering | Applications control which views or component types agents may render and which inputs they accept. Agents can supply supported filters, sorting, or data without gaining arbitrary query or code execution. |
| Custom components | Applications can expose custom components. Unrestricted agent-designed schemas or layouts are not required. |
| Preserve shared safeguards | Rendered views and interactions must respect the same applicable access restrictions and application rules as other interfaces. |
| Keep rendering interface-owned | Shared reads and action execution do not need to return UI instructions. The agentic interface owns the rendered presentation; no common rendering protocol or MCP rendering support is required. |

Rendering an application-defined view avoids requiring the model to reconstruct its data or calculations. It does not guarantee that the agent selected the intended view, filters, or sorting. Agent-processed data must not be assumed to have the same correctness guarantees as results obtained directly through application-defined behavior.

These paths do not require the same tool contract. The specification does not prescribe a processing runtime, rendering protocol, or unrestricted access to queries or code execution.

## Interaction after rendering

Application-backed views retain their supported interactions, such as pagination, sorting, and filtering, without requiring another model turn for each interaction. Those interactions continue to enforce applicable access restrictions and application rules.

A view of agent-processed data does not automatically have a live connection to the data's original source. Displaying that data does not itself provide a way to refresh it or repeat the agent's processing.

View lifetime, reopening, and refresh policies are application- and implementation-owned. Fresh data reads and actions must still enforce current authorization.

Saving a conversation does not require historical data snapshots or automatic re-execution of the agent's processing.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Ongoing application work](actions.md#ongoing-work) · [Widgets](schemas-and-components.md#widgets) · [Notifications](notifications.md) · [Future scope](future-scope.md)

[Back to the specification index](README.md)
