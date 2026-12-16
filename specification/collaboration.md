# Collaboration

[Specification index](README.md) · **Status: Draft**

## Introduction

When a warehouse worker dispatches an order, the support team should see it leave their list of orders awaiting dispatch. They don't need a discussion on every order or a history of every change to get a live table. Real-time collaboration is part of the initial scope, and you can use each capability and its UI components independently.

## Live-editing guarantees

Live tables, forms, stats, badges, and [record history](#record-history-and-recovery) reflect only committed changes to saved records. When an order moves from one list to another, both live lists update, along with their counts and summaries. Users keep their filters.

Refreshing a form can bring in a new phone number while someone edits the customer's address. **A refresh must preserve unsaved input, even what the user typed while waiting for the refresh.** Fields they haven't touched can update in place.

What if two people edit the address? Even if the form missed every live update, saving still detects the conflict and keeps the draft so the user can resolve it. For independent fields, they can compare the values they're allowed to read and choose which to keep for each field without losing unrelated edits.

What you compare depends on where the changes are going:

- Compare [agent suggestions](agent-interfaces.md#humanagent-handoff) with the current draft, including anything the user typed while the agent was working.
- When saving a draft, applying a [stored proposal](work-and-reviews.md#stored-proposals), or reversing a saved change, compare with the latest saved values.

Someone else might save again while the user is deciding. Saving the result checks again for conflicts and still enforces validation, [write access](actions.md#write-access), and any required approval.

If live updates stop, users need to know the data may be stale. On reconnecting, refresh it with current permissions before showing it as up to date. If a record disappears or the user loses access, stop showing unavailable data and prevent further saves to that record, even if the user has a draft.

## Record history and recovery

You choose which records and fields to track. The activity timeline shows committed changes, when they happened, who made them, and where they came from. You can record a reason and group related changes, such as all the price updates from one import. If a buyer asked an agent to run the import, distinguish the buyer who requested it from the agent or background process that did the work. An unknown actor stays unknown rather than defaulting to the current user.

You can record that a field changed without keeping either value. The timeline shows previous and new values where retained. A value you didn't keep isn't an empty field, and it can't be restored. Current record and field permissions apply to both history and recovery previews. You can restrict access to history further.

**Reversing a saved change is a new edit.** Restoring a customer's old address should leave a later correction to their phone number intact. The preview shows what would change on the record as it stands today, including any conflicts with later edits.

Recovery always requires [human confirmation](actions.md#confirmation) of the proposed changes, even when an agent requests it. Applying them preserves unrelated edits, enforces current [write access](actions.md#write-access), validation, application rules, and [concurrent-edit protection](#live-editing-guarantees), and adds the new change to the timeline.

Recovery doesn't undo external effects. Restoring a payment record, for example, doesn't reverse the payment itself. You can offer recovery without introducing [proposals or approvals](work-and-reviews.md#stored-proposals).

## Presence and field focus

You can show who's on a page or working on a record and which field each person has in focus. You define that context and who may participate. Seeing that a colleague is editing the address doesn't lock the field, grant access, or mean you can see what they're typing.

## Page discussions

You decide where a discussion belongs. A question about a late delivery might stay with the order, while a conversation about the week's backlog belongs on the dispatch page.

Authorized participants can read and post messages, reply, mention others, link to individual messages, and resolve discussions. They can see which messages they've read and follow or unfollow a discussion for [notifications](notifications.md#lifecycle-and-access). Following, mentions, links, and notifications never grant access or reveal content the recipient can't otherwise see.

You can show messages, [record history](#record-history-and-recovery), and other application activity together in chronological order. Each item keeps its own access restrictions.

## Collaboration center

The collaboration center gives people one place in the panel to find conversations across pages. They can find discussions they've joined or followed, unread messages, and mentions, then open the original discussion where it happened.

If you enable agents, users can also resume their conversations and find ongoing and completed [delegated work](agent-interfaces.md#delegated-agent-work). Each conversation and result keeps its own audience and current access restrictions.

You can offer the center on its own or alongside [notifications](notifications.md) and the [work inbox](work-and-reviews.md#work-inbox). For instance, a conversation about a refund can still be useful long after the review has left the inbox.

## Collaborative rich-text editing

Collaborative rich-text editing is optional for implementations. Where supported, two editors can work on a product description together without changing what customers see. Authorized participants can tell their shared edits, saved drafts, and published content apart. Synchronizing edits doesn't apply them to the product record.

If you also enable discussions, editors can attach one to a passage. Editing the passage must never silently move the discussion to unrelated text.

Publishing applies the selected version under the application's current permissions and rules. Later edits stay in the draft. If someone changed the published description independently, keep the draft and show the conflict. Saving an unrelated field, such as the price, must neither publish nor replace the editors' work.

[Record history](#record-history-and-recovery) doesn't require a history of unsaved drafts.

---

Related: [Read identifiers](reading-data.md#read-identifiers) · [Work and reviews](work-and-reviews.md) · [Agent participation](agent-interfaces.md#participation-in-discussions)

[Back to the specification index](README.md)
