---
title: Actions and modals
---

## Introduction

Actions and their modals are configured on the backend, in [Laravel PHP](../../laravel-php/docs/06-actions/01-overview.md), [Laravel Rust](../../laravel-rust/docs/06-actions/01-overview.md) or [Laravel Go](../../laravel-go/docs/06-actions/01-overview.md). This page covers opening them from your own React components, and using Filament's modals in views that have no backend schema.

## Opening a modal from a custom component

A keyed backend component can own modals, registered with `surface('details', Modal::make())` in Laravel PHP, `surface("details", Modal::new())` in Laravel Rust or `Surface("details", actions.NewModal())` in Laravel Go. Open one from the component's renderer with `useSurface()`, passing the renderer's `key`:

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
    'status-card': (props: { status: string }, _children, _schema, key) => (
        <StatusCard {...props} componentKey={key} />
    ),
})
```

The second argument holds the arguments the backend receives. Treat them as untrusted input on the server. Pass `trigger` in the third argument to return focus to that control when the modal closes.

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

`Confirmation` asks the user to confirm before running an async `action`. It closes when the action resolves, and shows the error's message when it rejects:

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
