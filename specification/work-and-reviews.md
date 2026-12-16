# Work and reviews

[Specification index](README.md) · **Status: Draft**

## Introduction

**The work inbox shows what still needs attention.** For example, reading a [notification](notifications.md) about a refund request leaves the review outstanding. Once a reviewer decides, the request leaves the review queue even if the notification is still unread.

## Work inbox

Panels can offer a configurable personal inbox and reuse its views on dashboards and other pages. Applications can include their own work, such as leads awaiting follow-up, alongside review requests and [delegated agent work](agent-interfaces.md#delegated-agent-work) waiting for input.

| Capability | Required behavior |
| --- | --- |
| Assignments | Authorized users can assign and reassign responsibility to a person or an application-defined group. Assignment alone grants no access or authority. |
| Work views | Show outstanding work by person or group, including a queue of requested reviews. Link each item to the record, conversation, or operation that needs attention. |
| Access | Apply current access restrictions to items, counts, and destinations. Seeing a group queue does not authorize every member to decide a review. |
| Completion | Update the affected queues when work is reassigned, completed, or withdrawn. Resolving a shared item removes it from all outstanding work views. |

## Stored proposals

**A stored proposal lets someone return to suggested record changes later.** For example, a support representative can suggest a price adjustment for a manager to apply without having permission to change the price directly.

| Capability | Required behavior |
| --- | --- |
| Suggest | People and agents can propose changes without modifying the record. Applications control who can suggest, view, dismiss, and apply proposals separately. |
| Review | Show the proposed changes against the current record and identify conflicts with changes made since the suggestion. Respect current record and field access. |
| Apply or dismiss | Apply only the changes reviewed, through the normal action safeguards, or dismiss without changing the record. A stale proposal must not silently overwrite newer work. |

Submitting a proposal does not authorize execution. Applications can use proposals without requiring approval.

## Approval rounds

**Approval is a decision about specific work. It does not establish that the work succeeded.** For example, a manager can approve a refund that the payment provider later declines.

A round covers one request and its decision. It can stand alone, cover a stored proposal, or be required before an action runs.

| Stage | Required behavior |
| --- | --- |
| Request | Identify what is being reviewed, including any targets and proposed inputs. The application determines who may request a review and who may decide it. |
| Decision | An authorized reviewer can approve, reject, or request changes. Record what they reviewed, who decided, when, and any explanation. |
| Revision | Material changes require fresh approval. A revised request starts a new round. Earlier decisions remain on record but no longer authorize execution. |
| Execution | Each attempt to perform the action, including a [retry](actions.md#retries-and-unknown-outcomes), must satisfy the current approval requirement and the [action's safeguards](actions.md#write-access). Report the outcome separately. Failure does not change the recorded decision. |

Approval does not grant the reviewer's permissions to the caller or replace required [human confirmation](agent-interfaces.md#human-confirmation).

---

Related: [Action outcomes](actions.md#partial-success) · [Record history](collaboration.md#record-history-and-recovery) · [Agent suggestions](agent-interfaces.md#humanagent-handoff)

[Back to the specification index](README.md)
