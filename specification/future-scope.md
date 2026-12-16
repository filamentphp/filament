# Future scope and open questions

[Specification index](README.md) · **Status: Draft**

## Introduction

This document separates approved later features from ideas that still need discussion. Neither category adds requirements to the initial specification.

## Pending scope and unanswered questions

**This section is a discussion backlog, not additional requirements.** New ideas are discussed before being adopted into the [initial specification](README.md#reading-guide).

### Open decisions

| Topic | What remains unresolved |
| --- | --- |
| Language-specific APIs | Each implementation needs APIs suited to its language. Those APIs should express the concepts here without requiring matching methods across implementations. Their design belongs to each implementation. |

Component catalogues, page composition and save customization, notification scope, initial collaboration, ongoing-work status, and computed or related read values are defined in the [topic documents](README.md#reading-guide). Further additions need a specific proposal rather than reopening these areas as undefined.

## Approved features for later versions

These capabilities belong in Filament's direction, but are not requirements of the initial specification. Their detailed behavior and delivery order still need discussion. Inclusion here does not set a release date or require the initial implementation to build their infrastructure in advance.

| Capability | Intended scope |
| --- | --- |
| Long-running agent workflows | User-requested agent work that continues beyond a conversational response and can resume across later steps or human input. This is distinct from an ordinary background application action. |
| Approval rounds | Review, request changes, and record approval decisions over one or more rounds. Rounds may stand alone or apply to [stored proposals](collaboration-and-agents.md#stored-proposals). |

## Ideas still under consideration

These are possibilities, not approved requirements for a future version. Keeping them separate avoids turning every discussed idea into a commitment.

| Idea | Possible scope |
| --- | --- |
| Editing locks | Optional locking alongside the stale-save protection already included. |
| Advanced conflict resolution | Automatic merging and more involved conflict-resolution workflows. |
| Expanded conversations | Channels, direct messages, central conversations, and a collaboration centre beyond [page discussions](collaboration-and-agents.md#page-discussions). |
| Work management | Assignments, review queues, and personal or team work views. |
| Autonomous agent work | Agent work without a requesting user and its authority model. This is separate from the approved later capability for long-running user-requested work. |
| Soft-delete integration | Shared support for excluding, reading, restoring, and permanently deleting soft-deleted records as host-framework support develops. Existing implementation-specific support is allowed. |

---

Related: [Initial collaboration scope](collaboration-and-agents.md#initial-collaboration-scope) · [Agent confirmation](collaboration-and-agents.md#human-confirmation) · [Ongoing application work](actions.md#ongoing-work)

[Back to the specification index](README.md)
