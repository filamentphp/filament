---
title: Shared controls
---

## Introduction

Import Filament's controls from `@filament-hq/ui/react` in a [custom component](custom-components) or on an application page. Outside a panel, [set up the Vite plugin](overview#configuring-the-vite-plugin) and import `@filament-hq/ui/components.css` to style the controls without changing the rest of the page. Add the `dark` class to `<html>` for dark mode.

## Opening a dropdown with an icon button

Pass a button to `trigger`. An `IconButton` needs a `label` for screen readers, even when you add a `tooltip`. Use `onClick` for commands and `href` for links.

```tsx
import { Dropdown, DropdownItem, IconButton } from '@filament-hq/ui/react'

<Dropdown trigger={<IconButton icon="heroicon-o-ellipsis-horizontal" label="Invoice actions" />}>
    <DropdownItem href="/invoices/create">New invoice</DropdownItem>
    <DropdownItem onClick={() => window.print()}>Print</DropdownItem>
</Dropdown>
```

For a labeled `Button` trigger, set `tooltip` on `Dropdown`. For an `IconButton` trigger, set `tooltip` on the button itself.

Use `disabled` on an item to prevent selection. To move focus to another element when the menu closes, pass `finalFocus` to `Dropdown`, for example `finalFocus={() => input.current}`.

## Opening a dropdown from a custom component

The `assign-team` component in [Laravel PHP](../../laravel-php/docs/03-schemas/05-custom-components.md#using-a-dropdown-to-update-a-field), [Laravel Rust](../../laravel-rust/docs/03-schemas/05-custom-components.md#using-a-dropdown-to-update-a-field) and [Laravel Go](../../laravel-go/docs/03-schemas/05-custom-components.md#using-a-dropdown-to-update-a-field) sets the `team` field on a form. Register this renderer in the `components` option of [`createPageResolver()`](custom-components#introduction):

```tsx
import {
    type ComponentRenderer, Dropdown, DropdownDivider, DropdownItem,
    IconButton, LoadingIndicator, useComponentMethod,
} from '@filament-hq/ui/react'
import { useState } from 'react'

function AssignTeam({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)
    const [pending, setPending] = useState(false)

    async function assign(team: string) {
        setPending(true)
        try {
            await write('assign', { team })
        } catch {
            // The form shows the error.
        } finally {
            setPending(false)
        }
    }

    return (
        <>
            <Dropdown
                placement="bottom-end"
                trigger={
                    <IconButton
                        icon="heroicon-o-user-plus"
                        label="Assign to team"
                        tooltip="Choose a team to review invoices"
                        disabled={pending}
                        focusableWhenDisabled
                    />
                }
            >
                <DropdownItem icon="heroicon-o-banknotes" badge={3} badgeColor="success" onClick={() => assign('Finance')}>
                    Finance
                </DropdownItem>
                <DropdownItem icon="heroicon-o-lifebuoy" onClick={() => assign('Support')}>
                    Support
                </DropdownItem>
                <DropdownDivider />
                <DropdownItem href="/teams" color="primary">Manage teams</DropdownItem>
            </Dropdown>
            {pending && <LoadingIndicator label="Assigning…" />}
        </>
    )
}

export const components: Record<string, ComponentRenderer> = {
    'assign-team': (_props, { key }) => <AssignTeam componentKey={key} />,
}
```

## Showing a loading indicator

`<LoadingIndicator />` announces loading to screen readers. Pass a `label` to show text beside the spinner. The spinner appears after a short delay so quick requests don't flash.

## Styling a link as a button

`Link` displays inline text. To style a link as a button, pass an anchor to `Button`'s `render` prop. Both accept `onClick` instead of a destination to run a command.

```tsx
import { Button, Link } from '@filament-hq/ui/react'

<>
    <Link href="/invoices">All invoices</Link>
    <Button render={<a href="/invoices/create" />}>New invoice</Button>
</>
```

## Paginating an application page

Pass the current `page`, `perPage` and `total` to `Pagination`. `getHref` makes the page numbers and arrows links. To let users change the page size, set `pageOptions` and return to the first page in `onPerPageChange`:

```tsx
import { Button, Link, Pagination } from '@filament-hq/ui/react'
import '@filament-hq/ui/components.css'

interface Invoices {
    data: { id: number; number: string }[]
    current_page: number
    per_page: number
    total: number
}

export function RecentInvoices({ invoices }: { invoices: Invoices }) {
    const url = (page: number, size = invoices.per_page) =>
        `/invoices?page=${page}&per_page=${size}`

    return (
        <main>
            <h1>Recent invoices</h1>
            <Button render={<a href="/invoices/create" />}>New invoice</Button>
            <ul>
                {invoices.data.map((invoice) => (
                    <li key={invoice.id}>
                        <Link href={`/invoices/${invoice.id}`}>{invoice.number}</Link>
                    </li>
                ))}
            </ul>
            <Pagination
                label="Invoices"
                page={invoices.current_page}
                perPage={invoices.per_page}
                total={invoices.total}
                pageOptions={[10, 25, 50]}
                getHref={(page) => url(page)}
                onPerPageChange={(size) => location.assign(url(1, size))}
            />
        </main>
    )
}
```

### Changing pages without navigating

Pass `onPageChange` instead of `getHref` to load pages yourself. Set `loading` while a request is pending and update the records and pagination props together when it finishes. Use `compact` to show just the page count and arrows.

### Paginating without a total

For simple pagination, pass `hasMore` instead of `total`. For cursor pagination, pass `previousCursor` and `nextCursor` instead of page numbers. Use `null` when there is no page in that direction. Both modes only need `perPage` when you offer `pageOptions`:

```tsx
import { Pagination } from '@filament-hq/ui/react'

export function SimplePages({ page, hasMore }: { page: number; hasMore: boolean }) {
    return <Pagination page={page} hasMore={hasMore} getHref={(page) => `/invoices?page=${page}`} />
}

interface Cursors {
    previousCursor: string | null
    nextCursor: string | null
}

export function CursorPages({ cursors, load }: { cursors: Cursors; load: (cursor: string) => void }) {
    return <Pagination {...cursors} onCursorChange={load} />
}
```

You may also pass `getHref` instead of `onCursorChange`. It receives the cursor string. Encode it with `encodeURIComponent()` when including it in a URL.
