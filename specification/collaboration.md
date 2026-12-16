# Collaboration

[Specification index](README.md) · **Status: Draft**

## Introduction

**Real-time collaboration is part of the initial scope.** Applications can adopt collaboration capabilities and their UI components independently. For example, a page can show live data without tracking history or hosting a discussion.

## Live-editing guarantees

Live tables, forms, stats, and badges update without losing the user's filters or unsaved input.

| Situation | Required behavior |
| --- | --- |
| Live updates arrive | Preserve unsaved edits, including input typed while a refresh is pending. |
| Untouched values change | Allow those values to update safely without replacing local edits. |
| A save conflicts with newer changes | Preserve the draft and offer deliberate recovery rather than silently overwriting changes. |
| Change notifications are missed | Save-time protection must still work. |
| Live updates stop | Indicate when data may be stale. After reconnecting, refresh with current permissions before presenting it as up to date. |
| A record is deleted or access is lost | Stop showing unavailable data and prevent further saves to that record. Draft preservation does not override access restrictions. |
| A record moves between lists | Refresh both affected live lists, including their counts and summaries. |

For independent fields, users can compare conflicting values and choose which to keep for each field. Show only values the user may read and preserve unrelated edits.

Compare [agent suggestions](agent-interfaces.md#humanagent-handoff) with the current draft, including edits made while the agent was working. When saving a draft, applying a [stored proposal](work-and-reviews.md#stored-proposals), or reversing a saved change, compare against the latest saved values. Saving the result still checks for newer conflicts and enforces validation, [write access](actions.md#write-access), and any required approval.

Live views of saved records and [record history](#record-history-and-recovery) reflect committed changes only. Comparison algorithms, locking, transport, and recovery UI details remain implementation-owned.

## Record history and recovery

Applications choose which records and fields to track. **Reversing a saved change is a new edit.** For example, a user can restore a customer's previous address without undoing a later change to their phone number.

| Capability | Required behavior |
| --- | --- |
| Activity timeline | Show when changes happened, who made them, and where they came from. Support recording a reason and grouping related changes, such as those from one import. |
| Attribution | Distinguish the person who requested work from the agent or background process that performed it. Do not assume an unknown actor was the current user. |
| Retained values | Show previous and new values where retained. Applications can record that a field changed without storing either value. Missing values cannot be restored and must not be mistaken for empty values. |
| Access | Apply current record and field access to history and previews. Applications may restrict access to history further. |
| Preview | Show how reversing a change would affect the current record. Preserve unrelated edits and make conflicts with later changes clear. |
| Apply | Require [human confirmation](agent-interfaces.md#human-confirmation) of the proposed changes, including when an agent requests recovery. Enforce current [write access](actions.md#write-access), validation, application rules, and [concurrent-edit protection](#live-editing-guarantees). Record the resulting change in the timeline. |

Recovery does not undo external effects such as a payment. Applications can offer recovery independently of [proposals and approvals](work-and-reviews.md#stored-proposals).

## Presence and field focus

| Capability | Boundary |
| --- | --- |
| Participant and field-focus indicators | Show participants and field focus within an application-authorized collaboration context, such as a page or record. |
| Informational signals | Presence and focus do not lock fields or grant access. |
| Unsaved values | Showing focus does not imply sharing the participant's unsaved field values. |
| Context and implementation | Applications define the relevant collaboration context. Subscription and connection mechanisms remain implementation-owned. |

## Page discussions

| Capability | Boundary |
| --- | --- |
| Context | Store discussions in an application-defined context, such as a page or record. |
| Participation | Authorized participants can read, post, reply, mention others, link to individual messages, and resolve discussions. |
| Following | Participants can follow or unfollow a discussion for [notifications](notifications.md#lifecycle-and-access) and see which messages they have read. |
| Access | Following, mentions, links, and notifications do not grant access or disclose content the recipient cannot access. |
| Combined activity | Applications can show messages, [record history](#record-history-and-recovery), and other application activity in chronological order. Each item retains its own access restrictions. |

## Collaboration center

Panels can give users one place to return to conversations across pages. Users can find discussions they joined or follow, unread messages, and mentions, then open the original discussion in context.

Where agents are enabled, users can resume their conversations and find ongoing and completed [delegated work](agent-interfaces.md#delegated-agent-work). Each conversation and result retains its own audience and current access restrictions. The center and the [work inbox](work-and-reviews.md#work-inbox) can appear together or independently.

## Collaborative rich-text editing

Collaborative rich-text editing is an optional capability. Authorized participants can edit shared content together, but synchronizing edits does not itself publish or apply that content to the business record.

Participants can distinguish shared edits, saved drafts, and published content. Where discussions are enabled, participants can attach a discussion to a passage. Edits must not silently move it to unrelated text.

Publishing applies the selected version through the application's current authorization and application rules. Later edits remain in the draft. If the published content has changed independently, preserve the draft and surface the conflict. Saving unrelated fields must not publish or replace shared work.

[Record history](#record-history-and-recovery) does not require a history of unsaved drafts. Editor technology, synchronization, and draft storage remain implementation-owned.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Work and reviews](work-and-reviews.md) · [Agent participation](agent-interfaces.md#participation-in-discussions)

[Back to the specification index](README.md)
