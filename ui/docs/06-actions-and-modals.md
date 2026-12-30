---
title: Actions and modals
---

## Introduction

Actions and their modals are configured on the backend, in [Laravel PHP](../../laravel-php/docs/06-actions/01-overview.md), [Laravel Rust](../../laravel-rust/docs/06-actions/01-overview.md) or [Laravel Go](../../laravel-go/docs/06-actions/01-overview.md). This page covers opening them from your own React components, and using Filament's modals in views that have no backend schema.

## Opening a modal from a custom component

A keyed backend component can own modals, registered with `surface('details', Modal::make())` in Laravel PHP, `surface("details", Modal::new())` in Laravel Rust or `Surface("details", schemas.NewModal())` in Laravel Go. Open one from the component's renderer with `useSurface()`, passing the renderer's `key`:

```tsx
import { Button, registerComponents, useSurface } from '@filament-hq/ui/react'

interface StatusCardProps {
    componentKey: string
    status: string
}

export function StatusCard({ componentKey, status }: StatusCardProps) {
    const { open } = useSurface(componentKey)

    return (
        <div className="app-status-card">
            <p>{status}</p>
            <Button
                onClick={(event) =>
                    open('details', { source: 'status-card' }, { trigger: event.currentTarget })
                }
            >
                View details
            </Button>
        </div>
    )
}

registerComponents({
    'status-card': (props: { status: string }, { key }) => (
        <StatusCard {...props} componentKey={key} />
    ),
})
```

The second argument holds the arguments the backend receives. Treat them as untrusted input on the server. Pass `trigger` in the third argument to return focus to that control when the modal closes.

To use the value returned by the modal's apply callback, pass `succeeded` in the third argument. Its arguments are whether to skip the redirect, the action's success settings and the result. Check the result's shape before applying it to your control.

`open()` returns `false` when it can't open the modal, such as when it's already open, and throws if the component has no modal with that name. Call `canOpen('details')` first to skip slow work in a click handler.

## Opening an action by its key

`openAction()` opens a mounted action's modal by its absolute key, with optional arguments:

```tsx
import { openAction } from '@filament-hq/ui/react'

export function Invite() {
    return (
        <button type="button" onClick={() => openAction('tools.invite', { team: 42 })}>
            Invite
        </button>
    )
}
```

Filament looks for the key in the open modal first, then its parents up to the page. Pass `{ scope: 'page' }` as the third argument to look only on the page. A footer action's key is `footer.<name>`, such as `footer.submit`. `openAction()` returns `false` when it can't open the modal, and never runs an action without one.

### Handling action outcomes

Use `Action` in a custom renderer to get the built-in feedback and submission controls. To run a writing action yourself, call `const { write } = useComponentMethod(key)` in your component, then `const response = await write('action', {})` in the click handler.

Skip success effects if `response.outcome` is set, including `halt` and `cancel`, or if `errors` or `formErrors` contain messages. The application `result` doesn't tell you whether the action succeeded.

For `halt`, keep the draft open and show `message` as plain text if supplied. A halt without a message is silent.

For `accepted`, keep the trigger disabled and use `response.requestId` to check the work. The **Check status** button calls the same component's `actionResult` read method with `{ requestId }`. Check that the returned `id` matches before showing its `outcome` in a popup. A failed read doesn't mean the job failed.

Show `message` as plain text for `failure`, `partialSuccess` and `unknown`, with a fallback if the message is missing or blank. The built-in button [sends a notification](notifications) for each. Allow corrections after a failure. After partial success or an unknown outcome, including a lost response, disable the action until reload and don't repeat the write.

For a `retryable` action, the built-in button sends a unique `requestId` and checks `actionResult` once if the outcome is unknown. In a custom renderer, generate the ID before the write and use `write('action', { requestId })`. For `applySurface`, put the ID in `mount.requestId` instead.

To check a retryable action's result, call `call('actionResult', { requestId }, signal)` from the same `useComponentMethod(key)` and check that the returned `id` matches. The receipt confirms the application outcome, but can't restore lost form updates or redirects.

When a form has `requiresRequestId`, send `requestId` in the `submit` arguments alongside any button arguments. Reuse it only for the same submission. **Create & create another** starts a new draft, so its next submission needs a new ID.

The form displays `errors` beside fields with matching state paths and below wrapped `layoutOnly` components with matching form-relative keys. The summary lists the messages that no displayed field or component shows.

### Rendering table header and toolbar actions

Use the built-in `Action` renderer for buttons in the `headerActions` and `toolbarActions` slots. The table sends applied filters, grouping, sort, tab and pagination with action and modal requests separately from your application arguments. Ordinary actions receive no row key or selection token. After a successful write, the table refreshes without applying pending filter edits.

The `header` and `footer` slots replace the default areas above and below the records. Within either schema, `table-header-actions` and `table-toolbar-actions` place the configured actions. You can also put buttons and groups directly in a `table-toolbar` row.

### Rendering bulk actions

A resource table enables record selection when its rendered header, toolbar or footer contains a visible button with `bulk: true`. Bulk buttons, including those nested in action groups, appear only while records are selected. Only bulk buttons receive the server-owned selection token. Do not copy selected record keys or selection tokens into action arguments.

The table displays each record's `completed`, `rejected`, `failed`, `unknown` or `unattempted` status from `BulkActionResult`, including partial outcomes. Completion refreshes only the owning table, preserving other forms and unapplied filter drafts; the server decides whether to retain the selection.

An export returns one background action receipt for the whole file. The download appears in the requesting user's database notifications when the file is ready.

### Selecting an action in browser tests

Each action's button has a `data-fi-action` attribute holding its absolute key, such as `[data-fi-action="tools.invite"]`. Scope the selector to the open dialog when several modals use the same footer key.

## Using modals in custom views

`Modal` renders Filament's modal around your own content. Control it with `open` and `onOpenChange`:

```tsx
import { Button, Modal } from '@filament-hq/ui/react'
import { useState } from 'react'

export function DeliveryDetails() {
    const [open, setOpen] = useState(false)

    return (
        <>
            <Button onClick={() => setOpen(true)}>
                Delivery details
            </Button>
            <Modal open={open} onOpenChange={setOpen} heading="Delivery details">
                <p>Delivery takes 3–5 working days.</p>
                <Button color="gray" onClick={() => setOpen(false)}>
                    Close
                </Button>
            </Modal>
        </>
    )
}
```

Set `slideOver` to open it from the side of the page, and pass `afterHeader` to show something beside the heading, such as a count. Return `false` from `onOpenChange` to keep it open. Your view handles its own loading, errors and footer buttons.

### Asking for confirmation

`Confirmation` asks the user to confirm before running an async `action`. It closes when the action resolves. When the action rejects, it stays open and sends the error's message as a notification:

```tsx
import { Button, Confirmation } from '@filament-hq/ui/react'

export function DeleteProject({ deleteProject }: { deleteProject: () => Promise<void> }) {
    return (
        <Confirmation
            heading="Delete project?"
            description="This can't be undone."
            confirmLabel="Delete"
            cancelLabel="Cancel"
            color="danger"
            trigger={<Button color="danger">Delete project</Button>}
            action={deleteProject}
        />
    )
}
```

The rejected error's message is shown to the user, so keep it safe to display. A confirmation doesn't authorize anything: check access on the server.
