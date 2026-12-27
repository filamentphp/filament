# Agent interfaces

[Specification index](README.md) · **Status: Draft**

## Introduction

Your support team already has a refund action on the order page. You can explicitly expose that same action to an agent without defining the refund rules a second time. If a refund over $500 needs a manager's approval, asking the agent to issue it makes no difference to that rule.

An agent can reply in text, interact with the current page, and use tools to [show tables and other UI in a conversation](#ui-within-conversations). You can also expose permitted context and actions you choose through MCP. An MCP client doesn't need to render Filament's UI.

## Built-in panel agent experience

When you enable agents in a panel, Filament gives you an interface you can use as it stands, customize, or replace.

A support representative can ask about a refund on one order and carry on the conversation while looking at another. Opening the second order doesn't make it the target of the refund or give the agent access to it. Within the limits you set, users control which page, record, selection, or unsaved input they share.

Users can return to earlier conversations through the [collaboration center](collaboration.md#collaboration-center) without repeating earlier actions.

## Context and authority

An agent can use only the context, reads, and actions you explicitly make available. You might let it see the current table filters and selected records without sharing the rest of the page. Access to a page gives it neither control of the browser nor wider application permissions.

By default, the agent acts on behalf of the person who asked it to do the work. It can't borrow or combine other participants' permissions. Filament checks authorization when the action runs. Tenant, record and field restrictions, input validation, application rules, confirmations, and approvals apply through MCP just as they do in the panel.

For a shared answer, limit what the agent receives to information the intended audience may see, including tool results and errors. Check access again before sharing the result. You may need to hold back a streamed answer until that check passes. Moving a private answer into a team discussion doesn't make it safe to share.

Users need to know the limits of an answer without learning anything restricted. If the agent saw only the latest 20 complaints, its summary should say so rather than imply it reviewed every complaint.

## Delegated agent work

A buyer can ask an agent to check a supplier's catalogue for pricing errors and prepare corrections, then sign out for the day. Delegation starts with an explicit request. Keep the task, requester, and intended audience clear throughout. Leaving the page or resuming later doesn't expand the request. [Autonomous work](future-scope.md#ideas-still-under-consideration) remains outside the initial scope.

The buyer can check progress, see what finished and what failed, and find outstanding questions. Results can include findings, [corrections submitted for review](work-and-reviews.md#who-runs-the-action), and the outcomes of actions the agent ran.

The agent can pause to ask whether the supplier quotes prices per item or per case. It can also wait for confirmation or review. Authorized users can respond through the [work inbox](work-and-reviews.md#work-inbox). Reassigning a question doesn't change who requested the work or widen its audience.

Once an authorized person provides the required input, the agent can resume after rechecking [what it may see and do](#context-and-authority). Before acting, it must reconsider any decision based on [outdated information](reading-data.md#read-identifiers), such as a price the supplier has since revised.

An [import](actions.md#ongoing-work) the agent starts can keep running independently. The agent can report that the application accepted the import and later report its outcome without having to run the whole time.

Users can ask to cancel a task. Show whether cancellation was merely requested or the task actually stopped, what already finished, and what continues independently. Stopping the agent doesn't undo completed work.

## Human–agent handoff

Users can ask for help with permitted form data or selected records and bring suggestions straight back into the page. For example, an editor can review, adjust, and confirm a suggested product description without copying it out of chat.

Applying the suggestion [compares it with the current draft](collaboration.md#live-editing-guarantees). It preserves unrelated input and never silently overwrites edits made while the agent was working. It doesn't require an [approval request](work-and-reviews.md#approval-rounds) or save the record. Saving still goes through the usual validation, authorization, and application rules.

On a table, users can review and apply suggested searches, filters, and sorting that the table supports. Changing the view must never silently expand the [selection for a bulk action](actions.md#bulk-action-selection).

## Human confirmation

You decide which actions need [human confirmation](actions.md#confirmation) when an agent invokes them, except where Filament already requires it. For example, [reversing a saved change](collaboration.md#record-history-and-recovery) always needs a person to confirm it.

When confirmation is required, the person must see what will change before they confirm it. Filament must reject a claim of confirmation from the agent itself. If the action, targets, or inputs change materially, the agent must ask again. Confirming a $20 refund on one order doesn't confirm a $200 refund or a refund on another order.

Resuming a paused tool call proves neither confirmation nor [approval](work-and-reviews.md#approval-rounds). When confirmation is required, Filament must verify that the person confirmed this exact change, including the [mapped inputs](actions.md#input-objects-validation-and-mapping). Before acting, it rechecks [what the agent may see and do](#context-and-authority) and any [read identifier](reading-data.md#read-identifiers).

If Filament rejects an action because the [read is stale](reading-data.md#read-identifiers), the confirmation no longer counts. Suppose the user confirmed renaming “Atlas” to “Atlas UK”, but a colleague renamed it “Orion”. If the agent still recommends a rename after reading the project again, it must show the change from “Orion” and ask again.

## Participation in discussions

If you enable agent participation in a [page discussion](collaboration.md#page-discussions), mentioning a colleague continues the discussion without asking the agent to do anything. Mentioning the agent asks it to help in the same conversation. A visible control lets users make the same choice without typing a mention. They can tell which they're about to do before sending.

The choice changes whom the message addresses, not who can read it. Switching back to discussion doesn't cancel work already running. The agent receives only permitted messages and application context. Joining the discussion gives it no authority to run actions or skip confirmation.

## UI within conversations

Suppose a manager asks to see last month's refunds, largest first. The agent can ask a tool to show your refunds table with the date filter and sorting applied. Your application fetches the rows, so even a table with millions of refunds can appear in the conversation without passing the dataset through the model. The application still does the calculations, though the agent might choose the wrong view, filter, or sort order.

Now suppose the manager asks to group the reasons customers gave for those refunds. Even if you haven't built that report, the agent can read permitted data through tools, group the reasons itself, and pass the result to a rendering tool. Showing those groups in a Filament table doesn't make the agent's analysis as reliable as a calculation your application defines.

Both approaches work with supported [widgets](widgets.md#widgets-in-conversations), too. For instance, the agent can show your sales chart with a date filter applied. You choose the views and component types, including custom components, and the inputs each accepts. Supplying data, filters, or sorting gives the agent no freedom to run arbitrary queries or code. The usual access restrictions and application rules apply to the views and their interactions.

The conversation interface handles presentation, so shared reads and actions don't need to return UI instructions. The two approaches can use different tools without a common rendering protocol. You don't have to let the agent design arbitrary schemas or layouts.

## Interaction after rendering

The manager can page through the refunds table, change its filters, and sort it again without asking the model each time. A view backed by the application keeps the interactions it supports.

The agent's grouping of refund reasons, on the other hand, has no automatic connection to the original records. Displaying it doesn't provide a way to refresh the data or repeat the analysis. Saving the conversation doesn't require a snapshot or a rerun either.

The application and implementation decide how long views last and how users can reopen or refresh them. Every fresh read and action checks current permissions.

## Using your application's agent

The panel can use the agent you already configure in your application. You choose the agent, instructions, provider, and tools. Your framework's AI SDK calls the model and tools, streams the answer, and remembers the conversation. Filament connects the tools you choose to [reads](reading-data.md#record-access) and [shared actions](actions.md#shared-behavior-and-interface-responsibilities).

Suppose a user asks, “What is this project called, and what clearer name would you suggest?” In all three implementations, Laravel's AI SDK test fake requested the same read-only tool. The application supplied the caller, verified tenant, and selected project. The shared action returned only the name, “Atlas”. The scripted answer suggested “Atlas UK”. The agent had no tool to rename the project.

You keep your existing AI setup, but each implementation needs to handle its SDK's way of pausing, resuming, and stopping work. The panel still needs to present [suggestions for review](#humanagent-handoff) and enforce required [confirmation and approval](#human-confirmation).

The panel needs to report the [action's outcome](actions.md#partial-success) separately from the answer. A model can finish an answer after a tool fails. Stopping a stream doesn't prove an action stopped. Resuming a conversation must never replay an action to find out [whether it succeeded](actions.md#retries-and-unknown-outcomes).

Even the owner of a conversation can lose access to “Atlas”. Filament needs to keep the original panel, caller, verified tenant, selected target, and intended audience with the conversation. Before sending earlier messages back to the model, it must check who owns the conversation and whether the caller and audience may still see those messages.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Ongoing application work](actions.md#ongoing-work) · [Widgets](widgets.md) · [Notifications](notifications.md) · [Future scope](future-scope.md)

[Back to the specification index](README.md)
