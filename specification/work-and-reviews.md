# Work and reviews

[Specification index](README.md) · **Status: Draft**

## Introduction

Suppose a customer asks for a refund. A [notification](notifications.md) tells you someone has requested your review. The [collaboration center](collaboration.md#collaboration-center) takes you back to the conversation about the order. **The work inbox tells you whether you still need to make a decision.**

Reading the notification leaves the review open. Once a reviewer decides, the request leaves the queue even if the notification is still unread. You can offer any of these three features on its own or combine them in the same panel.

## Work inbox

You can configure a personal inbox for each user and reuse its views on a dashboard or another page. Alongside a queue of requested reviews and [agent tasks waiting for input](agent-interfaces.md#delegated-agent-work), you can include work from your own application, such as leads due for a follow-up call.

Authorized users can assign and reassign work to a person or a group you define. Users can see what's outstanding by person or group and open the record, conversation, or operation that needs attention. Reassigning, completing, or withdrawing work updates the affected queues. When one person resolves a shared item, it leaves everyone's outstanding work views.

Current access restrictions apply to the items, their counts, and the destinations they link to. Assignment gives no extra permissions. A team might see the same refund queue even though only its managers can decide a review.

## Approval rounds

**Approval tells you whether the refund may go ahead, not whether it went through.** A manager can approve the refund and the payment provider can still decline it.

A round covers one request and the decision on it. People and agents can request a decision on its own or as a condition of running an action. You choose who can request a review and who can decide it. Nobody can decide their own request. You can let others view it without letting them decide.

Panels keep their reviews separate by default. You can share an approval between panels so a customer can request a refund in one and a manager can review it in another. Each person needs access only to their own panel. Both panels must agree on the tenant, and each checks its own permissions before showing or acting on the request.

The request identifies exactly what's up for review, including any targets and proposed inputs. A reviewer can approve, reject, or ask for changes. Filament records what they reviewed, who decided, when, and any explanation they gave.

If the amount changes from $50 to $500, the original approval no longer covers the refund. Material changes require fresh approval. A revised request starts a new round, and earlier decisions stay on record but no longer authorize execution.

Every attempt to run the action, including a [retry](actions.md#retries-and-unknown-outcomes), must satisfy the current approval requirement and the [action's safeguards](actions.md#write-access). Approval neither gives the caller the reviewer's permissions nor replaces required [confirmation](actions.md#confirmation). Filament reports the outcome separately. A failed attempt leaves the decision on record unchanged.

## Who runs the action

By default, the requester runs the approved action once in the panel where they requested it, with the exact input the reviewer approved. You can allow certain callers to run the same action directly without requesting approval.

For record edits, you can instead have the reviewer apply the changes. A support representative who can't change a price can suggest a correction without changing the record. A manager can adjust the price and approve and apply it in one step, using the manager's own permissions. Rejecting the request or asking for changes leaves the record alone.

The reviewer compares the requested changes with the current record, subject to current record and field access. If someone else changed the price, the reviewer must [resolve the conflict](collaboration.md#live-editing-guarantees) before applying the edit. Filament keeps both the requested and reviewed values, and [record history](collaboration.md#record-history-and-recovery) distinguishes the requester from the person who applied the edit.

---

Related: [Action outcomes](actions.md#partial-success) · [Record history](collaboration.md#record-history-and-recovery) · [Agent suggestions](agent-interfaces.md#humanagent-handoff)

[Back to the specification index](README.md)
