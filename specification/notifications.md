# Notifications

[Specification index](README.md) · **Status: Draft**

## Introduction

Transient notifications give immediate feedback; stored notifications let recipients return to messages later. Both are core Filament capabilities, independent of broader collaboration or work-management features.

## Shared content

Transient and stored notifications share a reusable content definition with the following capabilities.

| Capability | Purpose |
| --- | --- |
| Title and optional body | Communicate what happened or needs attention. |
| Status | Express success, information, warning, or danger. |
| Optional icon | Reinforce the notification's meaning. |
| Optional actions | Offer navigation or configured interactions, subject to the usual safeguards. |

Displaying a notification immediately and storing it for later retrieval are separate choices. Developers may reuse content for either or both, while customizing it where the contexts differ. The specification does not prescribe how actions or their destinations are persisted.

## Lifecycle and access

| Area | Required behavior |
| --- | --- |
| Transient notifications | Support dismissal, configurable display duration, and remaining visible until dismissed. |
| Stored notifications | Provide a recipient-facing list, unread count, and controls to mark individual notifications read or unread and mark all as read. |
| Access | Enforce recipient access to stored notifications. Following a link or invoking an action still checks the destination's or action's current permissions. |

Receiving a notification does not grant lasting authority over its subject. Permissions and record state may change after it is sent. Destination and action checks remain application safeguards; this does not require the notification system to discover or re-evaluate application policies itself.

## Delivery capabilities

Implementations covered by this specification must support the following delivery capabilities.

| Capability | Required support |
| --- | --- |
| Flash feedback | Preserve notification feedback across navigation or a redirect so it can appear on the destination page. |
| Background delivery | Allow background work to send notifications to intended recipients without an active initiating request. |
| Configured live updates | Support receiving notifications and updating the stored list and unread count without a full page reload when live updating is configured. This does not require unconditional immediate delivery. |
| Retrieval after absence | Keep stored notifications retrievable when the recipient was offline or disconnected at the time they were sent. This does not require replaying missed transient popups. |

Storage schemas, UI placement, timeout defaults, and delivery transports remain implementation-owned. A formal lifecycle linking transient and stored counterparts, exactly-once popup delivery, and stronger lifecycle or delivery guarantees are not included in the base specification.

---

Related: [Action results](actions.md#results-and-response-mapping) · [Page discussions](collaboration.md#page-discussions) · [Work inbox](work-and-reviews.md#work-inbox)

[Back to the specification index](README.md)
