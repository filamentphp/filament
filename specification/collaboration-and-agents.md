# Collaboration and agents

[Specification index](README.md) · **Status: Draft**

## Introduction

This document defines the initial collaboration and agent experience. Approved later features and undecided ideas are kept in [future scope](future-scope.md).

## Initial collaboration scope

**Real-time collaboration is part of the initial scope.** People and agents need to work with changing data without losing edits or bypassing each other's access boundaries. The UI components are also usable independently.

### Included initially

| Capability | Boundary |
| --- | --- |
| Live data | Live tables, forms, stats, and badges preserve filters and unsaved input when data changes. |
| Presence | Show participant presence and field-focus indicators. |
| Concurrent-edit safety | Protect against stale saves and silent overwrites. Preserve the user's edits and communicate conflicts; sophisticated automatic merging is not required. |
| [Record history and recovery](#record-history-and-recovery) | Show who changed a record and let users review and reverse changes. |
| Collaborative rich text | Support collaborative editing as an optional capability, without mandating an editor technology or a general publishing-and-approval system. |
| Page discussions | Support page-context user conversations with basic replies, mentions, and notifications. Database-backed conversations are an intentional first-release inclusion. |
| Agent interaction | Support context-aware agent chat, permitted page interaction, and UI rendered within the conversation through tool calls. Conversation storage is acceptable. |
| Suggested edits | Support transient suggestions, previews, and confirmation before applying suggested changes, without a stored proposal or review-round lifecycle. |
| Background application actions | An agent can start a long-running application action, such as an import, and report its acceptance and later outcome through the ongoing-work capabilities. This does not require the agent itself to keep running in the background. Long-running agent workflows belong to the [approved later scope](future-scope.md#approved-features-for-later-versions). |
| MCP | Provide authorised context and explicitly exposed actions through the same safeguards. |

### Live-editing guarantees

| Situation | Required behavior |
| --- | --- |
| Live updates arrive | Preserve unsaved edits, including input typed while a refresh is pending. |
| Untouched values change | Allow those values to update safely without replacing local edits. |
| A save conflicts with newer changes | Preserve the draft and offer deliberate recovery rather than silently overwriting changes. |
| Change notifications are missed | Save-time protection must still work. |

Comparison algorithms, locking, transport, and recovery UI details remain implementation-owned.

### Record history and recovery

Applications choose which records and fields to track. **Reversing a saved change is a new edit.** For example, a user can restore a customer's previous address without undoing a later change to their phone number.

| Capability | Required behavior |
| --- | --- |
| Activity timeline | Show when tracked values changed, their previous and new values, and who made the change. For actions invoked by an agent, identify the requesting user and the agent's involvement. |
| Access | Apply current record and field access to history and previews. Applications may restrict access to history further. |
| Preview | Show how reversing a change would affect the current record. Preserve unrelated edits and make conflicts with later changes clear. |
| Apply | Require [human confirmation](#human-confirmation) of the proposed changes, including when an agent requests recovery. Enforce current [write access](actions.md#write-access), validation, application rules, and [concurrent-edit protection](#live-editing-guarantees). Record the resulting change in the timeline. |

Recovery does not undo external effects such as a payment or require stored proposals or approval rounds.

### Presence and field focus

| Capability | Boundary |
| --- | --- |
| Participant and field-focus indicators | Show participants and field focus within an application-authorized collaboration context, such as a page or record. |
| Informational signals | Presence and focus do not lock fields or grant access. |
| Unsaved values | Showing focus does not imply sharing the participant's unsaved field values. |
| Context and implementation | Applications define the relevant collaboration context. Subscription and connection mechanisms remain implementation-owned. |

### Page discussions

| Capability | Boundary |
| --- | --- |
| Context | Discussions belong to an application-defined context, such as a page or record. |
| Participation | Authorized participants can read, post, reply, and mention others. |
| Access and notifications | Mentions and notifications do not grant access or disclose content the recipient cannot access. |
| Scope and implementation | This does not require channels, DMs, a central conversation hub, or a particular storage schema. |

### Collaborative rich-text editing

Collaborative rich-text editing is an optional capability. Authorized participants can edit shared content together, but synchronizing edits does not itself publish or apply that content to the business record.

The application controls saving or publishing through its existing authorization and application rules. [Record history](#record-history-and-recovery) does not require a history of unsaved drafts. Editor technology, synchronization, and draft storage remain implementation-owned.

## Agent interfaces

**An agentic interface can render UI within a conversation through tool calls, as well as return text or interact with the current page.** This generative UI capability belongs in the initial scope; it does not require MCP clients to support rendering it.

### Built-in panel agent experience

Filament provides a usable, configurable agent interface for panels that enable it, rather than only integration hooks for applications to build their own. Agentic work is part of the panel experience alongside its pages and actions.

| Capability | Expected behavior |
| --- | --- |
| Task continuity | Users can continue an agent-assisted task while navigating between panel pages. |
| Context sharing | Users have clear control over which current page, record, selection, or unsaved input is shared, within the application's permitted context. Navigation alone does not grant access to new context. |
| Customization | Applications can customize or replace the experience. Layout and interaction mechanics belong to each implementation. |

Continuing a task does not change its targets or permissions merely because the user opens another page. Existing context, authorization, and confirmation safeguards still apply.

The initial agent experience supports conversational requests and responses. Asking for clarification or confirmation does not require a durable agent workflow waiting in the background. An agent can invoke a background application action without becoming a long-running agent itself.

### Context and authority

Agents receive explicitly permitted application and page context, which may include selected records, filters, and unsaved input. Page access does not grant unrestricted access to page state, arbitrary browser control, or broader application permissions.

Agents use explicitly exposed reads and actions. Existing record and field-access restrictions, input validation, application rules, and required confirmations still apply.

For user-requested work, agents act on behalf of the requesting user by default. They cannot borrow or combine other discussion participants' permissions. Authorization is checked when the action executes.

Results posted to a discussion must respect its audience's access, not merely the requester's access. Autonomous agent work without a requesting user is deferred from the initial specification.

### Human–agent handoff

Users can request agent help with permitted current form data or selected records, then bring suggestions back into their work without copying them out of chat.

| Capability | Expected behavior |
| --- | --- |
| Review and adjustment | Users can review, adjust, and apply suggested changes to a draft. |
| Preserve edits | Applying a suggestion preserves unrelated input and does not silently overwrite changes made since the agent received its context. |
| Saving | Applying a suggestion to a draft is distinct from saving. Saving uses the normal validation, authorization, and application rules. |

This supports working together on an edit without introducing stored proposals or an approval system.

### Human confirmation

| Requirement | Boundary |
| --- | --- |
| Application policy | Where Filament does not already require confirmation, applications decide which agent-invoked actions require it. |
| Specific proposal | Confirmation identifies the intended action, targets, and proposed inputs; it is not blanket permission for future work. |
| Changed proposal | Material changes to the proposal require renewed confirmation. |
| Existing safeguards | Confirmation does not override permissions, application rules, or stale-context checks. |

This does not introduce stored proposals or approval workflows.

### Participation in discussions

| Capability | Boundary |
| --- | --- |
| Shared conversation | Where agent participation is enabled, people can discuss a page together and mention the agent to involve it in the same conversation. |
| Addressing people or the agent | Mentioning a collaborator selects discussion; mentioning the agent selects an agent request. Users can also choose through a visible control, without needing to type a mention. The intended mode is clear before sending. |
| Permitted context | Involving the agent shares only permitted messages and application context, not unrestricted conversation history or page state. |
| Action authority | Participating in a discussion does not itself grant permission to execute actions. Existing safeguards and required confirmations still apply. |

People should be able to talk to each other without every message triggering agent work. The mode controls whom a message addresses, not who can read the conversation. Switching modes does not itself cancel work already running.

The control's layout and exact mention-handling behavior belong to each implementation.

### UI within conversations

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

### Interaction after rendering

Application-backed views retain their supported interactions, such as pagination, sorting, and filtering, without requiring another model turn for each interaction. Those interactions continue to enforce applicable access restrictions and application rules.

A view of agent-processed data does not automatically have a live connection to the data's original source. Displaying that data does not itself provide a way to refresh it or repeat the agent's processing.

View lifetime, reopening, and refresh policies are application- and implementation-owned. Fresh data reads and actions must still enforce current authorization.

Saving a conversation does not require historical data snapshots or automatic re-execution of the agent's processing.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Ongoing application work](actions.md#ongoing-work) · [Widgets](schemas-and-components.md#widgets) · [Notifications](notifications.md) · [Future scope](future-scope.md)

[Back to the specification index](README.md)
