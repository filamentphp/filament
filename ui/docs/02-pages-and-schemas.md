---
title: Pages and schemas
---

## Introduction

Filament for Laravel PHP, Laravel Rust and Laravel Go send the same Inertia props to the same React components. You may import the props' TypeScript types from `@filament-hq/ui/react` when you build your own components.

## Rendering panel pages

Every panel page renders the Inertia page `filament/Page` with these props:

- `panel`: the panel's `id`, `path`, `brandName`, optional `brandLogo`, `darkModeBrandLogo` and `favicon` URLs, optional `actions` schema, optional `tenantMenu` and `agent`, and `navigation`, a list of groups. Each group has optional `key`, `label` and `icon` properties and a list of `items`.
- `page`: the page's `title`, `heading`, optional `subheading`, `schema`, optional `schemaLayout` and `methodsUrl`.
- `localization`: the request's `locale`, `direction` (`ltr` or `rtl`) and `translations` for browser controls. When a plural line comes from a fallback language, `pluralLocales` maps its key to that language.

When you navigate to another page within a panel, including with Back and Forward, Filament announces `page.title` to screen readers and focuses the main content unless the page has already set focus. Partial reloads don't automatically focus the main content or announce the title.

Components [call methods](custom-components#calling-methods-on-the-server) at `methodsUrl` and forms [sync changes](custom-fields#sending-changes-to-the-server) with the server by default.

For a resource table, `hasRecordUrl` on the table enables navigation for every row. A row may also set `hasRecordUrl: true` individually when the user can open its view page. Call `openRecord` with the row key and current table selection to resolve the destination.

Filament renders `panel.actions` in the topbar or below a simple page. Panel actions only support URLs, not server methods, form submissions or modals. With `postToUrl: true`, a panel action such as Sign out posts to its same-origin `url` through Inertia in the current tab.

### Rendering panel navigation

On desktop, `panel.topNavigation` replaces the sidebar with topbar links and group menus. On smaller screens, both layouts use a drawer.

`panel.sidebarCollapsibleOnDesktop` lets users collapse the sidebar to icons, while `panel.sidebarFullyCollapsibleOnDesktop` hides it completely when collapsed. The icon setting takes precedence if both are enabled. You can change the widths in your [theme](themes).

Groups with a label can start `collapsed` or stay open with `collapsible: false`. Filament remembers each group's state by `key` or, if omitted, by `label`. The `active` item's link has `aria-current="page"`, and its group stays open in the expanded sidebar and mobile drawer.

### Rendering navigation items

Each `NavigationItem` has a `label` and an `active` flag. Use `isNavigationItemActive(item)` to include active `childItems` when highlighting a parent. Only the current link gets `aria-current="page"`.

Use `TopbarItem`, `SidebarItem` or `NavigationMenuItem` from `@filament-hq/ui/react` to render an item in a custom layout. Use `item.key ?? item.url ?? item.label` as its React key.

For your own renderer, show the optional `icon`, `badge`, `badgeColor` and `badgeTooltip`. A badge of `"0"` is visible. A parent can omit `url`.

Render `custom` links as ordinary anchors with their `extraAttributes`, and use `target="_blank"` and `rel="noopener noreferrer"` when `openUrlInNewTab` is set. Allow relative, HTTP(S), `mailto:` and `tel:` links. Use Inertia only for page links.

### Translating browser controls

Panel pages set the document's `lang` and `dir`. In your own component, use `useTranslations()` to read a built-in label from the nearest panel or embedded schema:

```tsx
import { useTranslations } from '@filament-hq/ui/react'

function PageLink({ page }: { page: number }) {
    const t = useTranslations()

    return (
        <a href={`?page=${page}`}>
            {t('filament::components/pagination.actions.go_to_page.label', { page })}
        </a>
    )
}
```

Pass a number as `count` to select a form from a line such as `{0} No results|{1} One result|[2,*] :count results`. Filament replaces named placeholders such as `:page` with the values you pass.

Translate your application's labels on the server, since the panel only sends the built-in lines its browser controls use.

An embedded `<Schema>` uses the `localization` in its response and sets `lang` and `dir` on its own root. For standalone controls, wrap them in `<TranslationProvider {...localization}>` and set `lang` and `dir` on the surrounding HTML element. Without a provider, controls use English.

### Replacing the tenant menu

When the server sends `panel.tenantMenu`, Filament displays the current tenant beside the logo in the topbar. To replace the menu for one panel, call `registerTenantMenu()` with the panel ID and a React component before `createInertiaApp()`:

```tsx
import {
    registerTenantMenu,
    TenantMenu,
    type TenantMenuComponentProps,
} from '@filament-hq/ui/react'

function WorkspaceMenu(props: TenantMenuComponentProps) {
    return (
        <TenantMenu
            {...props}
            current={{ ...props.current, label: 'Workspace' }}
        />
    )
}

registerTenantMenu('admin', WorkspaceMenu)
```

`current` has a plain-text `name` and optional `label` and `avatarUrl`. The default menu uses initials when an avatar is unavailable. `tenants` contains only the other tenants, each with a `name`, `url` and optional `avatarUrl`. Use ordinary links for tenant URLs, which may point to another domain.

`searchable` enables local filtering of the tenant list. `before` is a schema of URL actions above the list, and `groups` contains one schema per group below it. These actions have the same restrictions as panel actions.

### Placing global search

The panel layout shows global search in the topbar with either sidebar or top navigation. In a custom layout, pass the panel's shortcuts and debounce delay to `GlobalSearch` with the current page's method URL:

```tsx
import { GlobalSearch, type Panel, type Page } from '@filament-hq/ui/react'

export function Search({ panel, page }: { panel: Panel; page: Page }) {
    if (!panel.globalSearch) return null

    return (
        <GlobalSearch
            key={page.methodsUrl}
            {...panel.globalSearch}
            methodsUrl={page.methodsUrl}
        />
    )
}
```

### Placing the database notifications trigger

The panel layout shows the notification bell in the topbar. In a custom layout, wrap the page in `Notifications` to receive [live pop-ups](12-notifications.md#receiving-broadcast-notifications), and place `DatabaseNotifications` where you want the bell:

```tsx
import { DatabaseNotifications, Notifications, type Panel, type Page } from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

export function Workspace({ panel, page, children }: { panel: Panel; page: Page; children: ReactNode }) {
    return (
        <Notifications
            {...panel.notifications}
            scope={panel.databaseNotifications?.scope}
            broadcastNotifications={panel.broadcastNotifications}
            methodsUrl={page.methodsUrl}
        >
            {panel.databaseNotifications && (
                <DatabaseNotifications
                    {...panel.databaseNotifications}
                    methodsUrl={page.methodsUrl}
                />
            )}
            {children}
        </Notifications>
    )
}
```

### Placing the assistant

When the server sends `panel.agent`, Filament shows **Ask assistant** in the topbar. In a custom layout, wrap the [assistant](custom-components#replacing-the-assistant) and page content in the same `AgentScope` so the assistant can access the page's forms, tables and collaboration center:

```tsx
import { Agent, AgentScope, type Panel, type Page } from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

export function Workspace({ panel, page, children }: { panel: Panel; page: Page; children: ReactNode }) {
    return (
        <AgentScope agent={panel.agent} methodsUrl={page.methodsUrl}>
            {panel.agent && <Agent {...panel.agent} />}
            {children}
        </AgentScope>
    )
}
```

### Asking before leaving with unsaved changes

When `page.unsavedDataChangesAlert` is set, the page's forms ask the user to confirm before an Inertia visit or a page load discards their edits. `panel.unsavedChangesAlerts` does the same for open modals that don't set their own `unsavedChangesAlert`. In a custom layout, wrap the page content in `UnsavedChangesAlerts`:

```tsx
import { UnsavedChangesAlerts, type Panel, type Page } from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

export function Workspace({ panel, page, children }: { panel: Panel; page: Page; children: ReactNode }) {
    return (
        <UnsavedChangesAlerts panel={panel} page={page}>
            {children}
        </UnsavedChangesAlerts>
    )
}
```

A form counts as unchanged when its values match those it loaded, refreshed or last saved. Back and Forward ask too. Partial reloads, prefetches, submissions to the current page and state-preserving visits to the current URL don't ask, and nor does a redirect after a save or an action.

### Rendering page headers

Filament renders `page.breadcrumbs` above the heading. Each item has a `label` and an optional `url`. The last item identifies the current page.

Use `page.headingSchema` and `page.subheadingSchema` to replace either line with components. `page.headerActions` appears beside the heading, or below it on narrow screens. Set `headingLayout`, `subheadingLayout` and `headerActionsLayout` independently.

The `page.header` schema and its optional `page.headerLayout` replace the entire header, including breadcrumbs. When either the heading or the whole header is a schema, Filament keeps `page.heading` as a visually hidden level-one heading. Supply a plain `page.title` for the browser tab and navigation announcements.

Use `page.footer` and `page.footerLayout` below the main schema. All areas share the page's `methodsUrl`, actions and forms.

For example, a button with the key `headerActions.save` and `submit: 'address'` submits the form keyed `address` in `page.schema`. A custom component can use [`openAction('footer.orders')`](actions-and-modals#opening-an-action-by-its-key) to open the `orders` action's dialog in the page footer.

### Rendering sub-navigation

`page.subNavigation` holds navigation groups in the same shape as `panel.navigation`, such as links between a record's pages. Filament sends it only when it has at least two links. Wide screens show it beside the content at the start, or where `page.subNavigationPosition` says: `end`, or `top` for tabs above the content. Small screens show a menu above the page header.

### Rendering list page tabs

On a list page, the table's `tabs` contain the available keys, labels and optional icons. `activeTab` identifies the selected tab. Pass its key as `tab` to `getRecords` and `openRecord`. Unknown keys return a 404 response.

When switching tabs, request the first page with the current filters, sort and page size. Omit the previous tab's cursor. If the new list rejects a setting with a 422 response, retry without the rejected sort, page size or filter. Update `?tab=` after the request succeeds.

If any tab has `hasBadge: true`, call `getTabBadges` separately. The result maps tab keys to counts as strings. Show `"0"` for an empty tab and no badge for a missing key.

### Rendering an inbox

An `inbox` contains `inbox-item` components. Each item's `InboxItemProps` supplies its `title` and an `assignee`, or `null` for unassigned work. The item's schema contains its actions.

The browser filters the items by assignee type and ID. **Mine** includes people and groups with `mine: true`. Only send items the viewer may see, including items outside **Mine**.

To open a delegated task from an inbox item, link to `#filament-agent-task=<id>` on a page with an [assistant](#placing-the-assistant). `AgentScope` selects the conversation on page load and when the fragment changes. The assistant checks access before showing it.

### Rendering a collaboration center

The `collaboration-center` component receives `CollaborationCenterProps` with `counts` for the four discussion tabs and the first page of **Joined** in `items`. **Joined** and **Following** show one item per discussion, while **Unread** and **Mentions** show individual messages.

Each item links to the discussion using its `url` without marking the message as read. Send a plain-text `preview` and an `occurredAt` timestamp, or `null` for both when a followed discussion has no messages.

Changing discussion tabs or pages calls `getDiscussions` with `tab` (`joined`, `following`, `unread` or `mentions`) and `page` (starting at `1`, with 25 items per page). Return the same props, limiting both counts and items to discussions the viewer can still access.

When `panel.agent` is present, **Conversations** calls the assistant's `list` method separately. It shows [delegated tasks](custom-components#delegating-tasks) with their current `taskStatus`. Selecting a conversation opens it in the assistant without prompting the agent again.

### Rendering simple pages

When `page.simple` is `true`, Filament renders the schema without the topbar or page header. Both submission modes work with either layout.

The `center` component centers its child schema in the available space and accepts an optional `maxWidth` from the `Width` scale. Use `simple-header` to display a `heading`, the panel's logo when `logo` is `true`, and a child schema for the subheading. To show the logo in your own component, render `<Logo />` from `@filament-hq/ui/react`. It displays the brand name when the panel has no logo or the image fails to load.

### Rendering multi-factor authentication

Place `multi-factor-authentication` outside any `form`. Its `MultiFactorAuthenticationProps` specify the `mode` (`challenge`, `setup` or `profile`), the available `providers` (each with an `id` of `app` or `email` and an `enabled` flag), `recoverable`, `regenerableRecoveryCodes` and `revealablePasswords`.

The challenge selects the first enabled provider and requests a code when email is first selected. Setup offers disabled providers only.

The profile lets users turn off enabled providers and regenerate recovery codes when allowed. Set `canDisable: false` on a provider to hide its removal action when the panel would reject all remaining methods.

The component calls `authenticate` at `page.methodsUrl`. Return validation errors under `password` or `code`, and send status messages as [notifications](notifications). Only return a setup key, QR image or recovery codes in `MultiFactorAuthenticationResult`, never in Inertia page props or form state.

After verification, the component follows a same-origin `redirectUrl` or reloads the page. Return `recoveryCodes` only when issuing or regenerating them. The component shows them once and waits for the user to save them and choose **Continue**.

### Rendering a form's submit action

A form renders its `header` and `footer` slots outside the body grid, inside the same form. The footer's `schemaLayout` arranges its components and the submit button together, with the submit button last.

On a full form update or submission, `schemaLayout` beside `schema` or `submitted` replaces the body layout. `gridPlacement` sets the form's position and query container in its parent grid. For either setting, `null` restores the defaults and omission keeps the current value. Partial updates replace only the requested nodes.

A form renders a customized submit button from its `submitAction` slot through the registered `button` renderer. If the slot is absent, `submitActionLabel` supplies the default button's text or `null` removes it.

Pressing Enter uses the primary action, including any confirmation. Hiding or disabling it prevents Enter from triggering an alternate action. Removing it lets Enter use the first action in schema order that submits the form.

A form reports its submission result with [popup notifications](notifications), and closes that popup when it submits again. `successNotification` is the popup after a successful submission, with the success status unless it sets one. The backend supplies its default; omitting the prop shows no popup. `failureNotification` is the popup when validation fails and the fallback for a failure without a reason, with the danger status unless it sets one. A failure's reason shows in a danger popup. Inside a modal, the action reports the submission's outcome with its own notifications.

Field errors stay at their fields. Errors without a visible field and connection errors stay beside the form's actions, which also repeat the field errors unless a `failureNotification` popup appeared.

A conflict, partial success or unknown outcome keeps its own feedback and recovery controls.

### Submitting a form directly

With `submitDirectly: true`, a form posts its named controls to `methodsUrl` through Inertia. The `X-Filament-Form` header identifies the form by its URL-encoded absolute key. [`useField()`](custom-fields#binding-a-field-to-its-state) keeps changes local. Other forms on the same page can still use live updates and component methods.

Give each input the field's full `name`, including any dots in the state path. An enabled named checkbox sends `true` or `false`, even when unchecked. Filament clears password fields bound to `useField()` when submission starts.

Only the submitted form displays the validation messages Inertia returns. You can include a `hidden` field to submit a value without displaying a control. Always validate hidden values on the server.

If the response is lost or the redirect fails, the submission may already have completed. Filament asks the user to check the result and blocks that form until the page reloads.

Submit actions may set `resetFormAfterSubmit` to an array of field paths to retain while resetting the other fields to their initial values after success. Passwords are never retained. Submit actions with `arguments` require an ordinary form.

### Resolving Filament's pages

`createPageResolver()` creates the `resolve` option of `createInertiaApp()`. It resolves Filament's pages itself, and your app's through the function you pass:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    ),
})
```

Each panel page loads its panel's [theme](themes) instead of your app's CSS. A visit between your app's pages and a panel's, or between two panels, loads the new page in full.

An Inertia visit with `preserveState: true` keeps a mounted form's edits while `methodsUrl` stays the same. Changing the URL, including its query string, resets the page's schema and edits. Changing the initial state of a direct form, such as its password reset token, resets that form.

## Receiving real-time updates

Install `pusher-js` with `npm install pusher-js` and pass `reverb()` to `createPageResolver()`. Set `VITE_REVERB_APP_KEY` to your public app key and keep the app secret on the server.

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { reverb } from '@filament-hq/ui/reverb'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
        { realtime: reverb() },
    ),
})
```

By default, `reverb()` uses the current hostname and HTTPS on port 443. Set `VITE_REVERB_HOST`, `VITE_REVERB_PORT` and `VITE_REVERB_SCHEME` to override the browser endpoint. Use `https` for secure pages.

Without a client or a Reverb app key, components with real-time updates enabled still refresh when they mount and when you return to the tab, but won't receive change signals. Read-only content also checks for changes every 30 seconds while it's visible.

Read-only components show a warning when the connection drops or a refresh fails. You can retry the read while disconnected. The warning clears after the connection recovers and the component refreshes. If you lose access, Filament removes the content.

For an editable form, put the subscription in `FormProps.realtime` instead of the outer component's `realtime`. This keeps the mounted draft and [refreshes untouched fields](04-custom-fields.md#refreshing-untouched-fields) instead of replacing the form.

For a custom connection, pass a function that receives `channelAuthorization` and returns a new Pusher client. Filament shares the client across listening components and disconnects it when the last one unmounts.

For example, with Laravel PHP you may use Pusher Channels instead of Reverb:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import type { ResolvedComponent } from '@inertiajs/react'
import Pusher from 'pusher-js'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

const resolve = createPageResolver(
    async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    {
        realtime: (channelAuthorization) =>
            new Pusher(import.meta.env.VITE_PUSHER_APP_KEY, {
                channelAuthorization,
                cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER,
            }),
    },
)
```

Enable real-time updates on the server for [Laravel PHP](../../laravel-php/docs/03-schemas/07-realtime.md), [Laravel Rust](../../laravel-rust/docs/03-schemas/07-realtime.md) or [Laravel Go](../../laravel-go/docs/03-schemas/07-realtime.md).

## Showing who is present

Configure presence in [Laravel PHP](../../laravel-php/docs/03-schemas/09-presence.md), [Laravel Rust](../../laravel-rust/docs/03-schemas/09-presence.md) or [Laravel Go](../../laravel-go/docs/03-schemas/09-presence.md). The `presence` component uses its own `props.subscription` to receive updates without refreshing a form. Eligible fields using `FieldWrapper` with their full `name` show who's focused on them automatically.

## Refreshing data at an interval

Configure polling on the server for [Laravel PHP](../../laravel-php/docs/03-schemas/08-polling.md), [Laravel Rust](../../laravel-rust/docs/03-schemas/08-polling.md) or [Laravel Go](../../laravel-go/docs/03-schemas/08-polling.md). Built-in and custom components use the same setting and need no polling code in their renderers.

Polling pauses while offline, in a hidden tab or inside hidden content. It refreshes only its read-only target, leaving sibling input and form values unchanged. When combined with real-time updates, both triggers share the target's refresh queue.

Components due together share a request within their page, form or mounted modal. Each target keeps its own result and access checks.

## Filtering a page's data

Configure page filters in [Laravel PHP](../../laravel-php/docs/02-panels/02-pages.md#filtering-the-pages-data), [Laravel Rust](../../laravel-rust/docs/02-panels/02-pages.md#filtering-the-pages-data) or [Laravel Go](../../laravel-go/docs/02-panels/02-pages.md#filtering-the-pages-data). `filament/Page` renders the filters above the content, or from a button in the page header, and sends the applied values with every method call from the page. It refreshes each component whose data reads them, so custom renderers need no filter code.

Filament applies only the newest change: a slower response to an earlier change never replaces it. Style the form using `.fi-page-filters`, and a chart's own filters using `.fi-wi-chart-filters`.

## Loading content lazily

Filament loads a deferred component or child schema when it comes into view. A [lazy entry](custom-entries#loading-entry-state-lazily) shows its label while it waits. When one entry in a group comes into view, Filament loads the group's mounted entries in the same page, form or modal together (up to 500 entries per group).

## Rendering a wizard

Configure a wizard in [Laravel PHP](../../laravel-php/docs/03-schemas/12-wizards.md), [Laravel Rust](../../laravel-rust/docs/03-schemas/12-wizards.md) or [Laravel Go](../../laravel-go/docs/03-schemas/12-wizards.md). Inactive steps keep their fields mounted, but deferred content waits until the step opens.

Moving between steps focuses the autofocus field or the step itself. If the selected key disappears, Filament selects the same position or the last remaining step.

Validation reveals and focuses the first new error, even inside repeaters and modals. **Next** prefers the current step but opens another step if the hook rejects a field there instead.

A writing method's `validatedPaths` lists the field paths whose errors it replaces. Errors elsewhere remain visible when you return to their steps, unless the schema removes those fields.

### Navigating from a custom component

Call `useWizard()` inside a wizard to read the zero-based index of its current visible step or move to another step by its absolute key. Like the step headers, `goToStep()` only moves forward if the wizard allows skipping.

```tsx
import { Button, useWizard } from '@filament-hq/ui/react'

function EditOrder() {
    const { getCurrentStepIndex, goToStep } = useWizard()

    if (getCurrentStepIndex() === 0) return null

    return (
        <Button type="button" onClick={() => goToStep('order.checkout.order')}>
            Edit order
        </Button>
    )
}
```

## Rendering a timeline

`TimelineProps.sources` contains one `TimelineSourcePage` per visible source. Each page supplies a `key`, renderer `type`, source `props`, `entries` and a `nextCursor` or `null`. An entry's `id` is unique within its source. The `text` renderer displays `entry.data.text` as plain text.

For sources that can change records or permissions between pages, set `props.scope` to a stable string identifying the current scope. When the scope changes during pagination, the timeline drops previous results and requests the first page again.

The timeline sorts entries by `occurredAt` (newest first), then source key and entry ID. To link to an entry on a page, use a URL fragment such as `#timeline=timeline&source=projects&entry=opened` with the absolute component key, source key and entry ID. The mounted timeline requests the entry from its source and focuses it only if the server returns it.

### Asking an agent in a discussion

For a `discussion` source, set `props.agent` to an opaque key only when the viewer can ask the agent. **Colleagues** calls `post` as usual. **Assistant** calls the source's `askAgent` method with `{ scope, agent, body, replyTo }`, omitting `replyTo` for a new question.

Verify the discussion and agent on the server. Send only the shared question and optional parent message, without tools or private history. Check access again before posting the answer with `data.agent` set to `true`, `author` set to `null` and `replyTo` set to the question's ID.

Return `true` when both messages were posted or `false` when only the question was posted. Either result refreshes the timeline. Switching back to **Colleagues** leaves the request running.

### Restoring previous values

The `history` renderer shows the source, requester, actor, group, reason and changed fields. When the server omits both `before` and `after`, the renderer shows only that the field changed. A single omitted side is unavailable, while `null` and an empty string are distinct values.

When `entry.data.canRecover` is `true`, **Restore previous values** calls the history source's `previewRecovery` method with `{ scope, id }`. Return a `HistoryRecoveryPreview` with a `token` and the fields the viewer may restore. Mark a field as `conflict` to require a choice between its saved and previous values.

Confirmation calls `recover` with `{ scope, id, token, restore }`. `restore` lists the field names to restore, including all fields without conflicts, never replacement values. Return `null` after restoring the values or a refreshed preview to clear the choices and require another confirmation.

### Requesting approval for a recovery

For a direct restore, omit `approval` from the preview. Set it to `request` to ask for approval instead. Return `{ requested: true }` from `recover` to refresh the timeline without reporting a restore.

Send each request in the same `history` source with the approval UUID as `entry.id` and `ApprovalTimelineEntryData` as `entry.data`. Set `recoveryOf` to the original history entry ID. Decisions use the history source's `decide` method with `{ scope, id, decision, explanation }`, where `id` is the approval UUID.

Both `canRun` and `canApply` open the recovery dialog. `previewRecovery` and `recover` take the original history entry ID as `id` and the approval UUID as `approvalId`:

- For a requester running an approved recovery, send `input` on the entry and `approval: 'run'` in the preview. The dialog restores exactly the approved fields without offering conflict choices. Return HTTP `409` if the requester needs fresh approval.
- For a reviewer applying the recovery, send `fields` on the entry and `approval: 'apply'` in the preview. The reviewer may resolve conflicts and include an optional `explanation` with `recover`, but can't enter replacement values.

### Reviewing action approvals

The `approvals` renderer reads `ApprovalTimelineEntryData`. For actions the requester runs, `input` lists the visible values and `canDecide` allows a decision. When `canRun` is true, `confirmation` supplies the action's heading, description, button labels and color.

The renderer records a decision with the source's `decide` method and `{ id, decision, explanation }`, where `decision` is `approve`, `reject` or `requestChanges` and `explanation` is optional. It runs an approved request with the source's `run` method and `{ id }`. Return the success redirect URL or `null` to reload the current page.

When the reviewer applies changes, send `fields` instead, leave `input` empty and count unreadable changes in `hiddenFields` without sending their values. Each visible field includes its `original`, `current` and `suggested` values. `canDecide` allows rejection or a request for changes. `canApply` opens the timeline's `applyApproval` surface with `{ id }`. Submitting the `approval` form adds the optional `explanation` to the mount arguments.

After approval, `reviewed` holds the value the reviewer applied, including `null` if they cleared the field. When it differs from `suggested`, the timeline shows the originally requested value beneath the applied change.

## Rendering schemas

A page's `schema` is a list of component nodes. Each node has:

- `type`, such as `section`, `text-input` or a [custom component](custom-components)'s type.
- `props`, the component's settings. `SchemaComponentProps` maps each built-in `type` to its props type, such as `SectionProps` or `SelectFieldProps`.
- `key`, when the component has one.
- `realtime`, when the component [receives real-time updates](#receiving-real-time-updates). Filament uses its private channel and viewer scope to refresh just this component.
- `pollingInterval`, when the component [refreshes at an interval](#refreshing-data-at-an-interval), in whole milliseconds.
- `lazyLoaded`, when Filament [loads content lazily](#loading-content-lazily). Its `target` is `component` or `schema`. For a deferred entry, `entry` supplies the label settings and `group` identifies a shared request, if configured.
- `schema`, when the component has children.
- `expressions`, when some props [follow other fields](custom-components#following-expressions).

Filament renders each node with the component [registered](custom-components#rendering-a-component) for its `type`.

A node hidden on the server keeps its place with `hidden: true`, empty `props` and no children. A node with `hiddenWhen` receives its props and children even while the expression hides it, so never use `hiddenWhen` to withhold private data.

### Laying out a schema

Outside a Filament page, pass the layout with the nodes for display only:

```tsx
import { Schema, type Page } from '@filament-hq/ui/react'

export function Content({ page }: { page: Page }) {
    return <Schema schema={page.schema} layout={page.schemaLayout} />
}
```

Use `schemaLayout.columns` to arrange a schema's immediate children, for example `{ default: 1, md: 2 }`. Both `group` and `grid` render an unstyled child schema. Set `gap` to `compact` for half spacing or `none` for no gap. Omit it for normal spacing.

`alignment` positions components in a row using `start`, `center`, `end` or `between`. To center a child schema on both axes, use the `center` component.

Each child node may set `columnSpan`, such as `{ default: 'full', xl: 2 }`, `columnStart` (from one) and `columnOrder` (lower numbers first). Keep the nodes in reading and keyboard order. Custom components get the same placement automatically.

`Responsive` maps take the breakpoints `default`, `sm` (40rem), `md` (48rem), `lg` (64rem), `xl` (80rem) and `2xl` (96rem). Each value applies until the next breakpoint you set. Set `gridContainer: true` on a node to size descendants against its width using `@3xs` through `@7xl`, such as `{ '@md': 2 }` for two columns from 28rem.

For columns and placement that follow form state, pass an array of maps and expressions that return maps. Later entries replace earlier values for the same breakpoint:

```tsx
import type { GridPlacement } from '@filament-hq/ui/react'

export const email: GridPlacement = {
    columnSpan: [
        {
            if: [
                { state: 'email_only' },
                { value: { default: 'full' } },
                { value: { default: 1 } },
            ],
        },
    ],
}
```

### Nesting headings in a custom layout

`schemaLayout.rootHeadingLevel` starts at 2. A titled section advances the level for its children, while a group or grid passes it through. In a custom layout, use `useHeading()` to select the heading tag and provide the next level to child schemas. Beyond `h6`, `Heading` renders a paragraph:

```tsx
import type { ReactNode } from 'react'
import { RootHeadingLevel, useHeading } from '@filament-hq/ui/react'

export function ContactDetails({ children }: { children: ReactNode }) {
    const { Heading, level } = useHeading()

    return (
        <section>
            <Heading>Contact details</Heading>
            <RootHeadingLevel.Provider value={level + 1}>
                {children}
            </RootHeadingLevel.Provider>
        </section>
    )
}
```

### Embedding an interactive schema

Fetch the schema from your application's embedding route ([Laravel PHP](../../laravel-php/docs/03-schemas/10-embedding.md), [Laravel Rust](../../laravel-rust/docs/03-schemas/10-embedding.md) or [Laravel Go](../../laravel-go/docs/03-schemas/10-embedding.md)) and pass its `methodsUrl` to `<Schema>`. Use only the same-origin path returned by your server. Never accept a URL or schema from a user or model.

```tsx
import { Schema, type EmbeddedSchema } from '@filament-hq/ui/react'

export function Directory({ directory }: { directory: EmbeddedSchema }) {
    return (
        <Schema
            schema={directory.schema}
            layout={directory.schemaLayout}
            methodsUrl={directory.methodsUrl}
            localization={directory.localization}
        />
    )
}
```

Each copy keeps its own field values, even for `live` fields. Copies of the same table share [column arrangements](custom-columns#managing-columns) saved in the session. Disable column persistence to keep them independent.

Give each copy a stable React `key` when rendering a list. Fetch the schema again when reopening it.

Use [`useComponentMethod().call()`](custom-components#calling-methods-on-the-server) in a custom renderer just as on a panel page. A searchable select sends its own form's current values with the search. Embedded schemas support reads only, so omit submit buttons, uploads and actions that change data.

### Building a schema in the browser

You may build a schema in the browser and read its records from a data source ([Laravel PHP](../../laravel-php/docs/08-resources/04-data-sources.md), [Laravel Rust](../../laravel-rust/docs/08-resources/04-data-sources.md) or [Laravel Go](../../laravel-go/docs/08-resources/04-data-sources.md)). Pass `dataMethods()` to `<Schema>`'s `methods`, binding each component by its `key` to a source's same-origin path. A lazy-loaded `table` requests only its columns as it loads, sorts, filters and pages. A `select` with `searchesPages` browses the source's options, valued by record key and labelled by record title.

```tsx
import {
    dataMethods,
    Schema,
    type SchemaComponent,
} from '@filament-hq/ui/react'
import { useMemo } from 'react'

export function ProjectBrowser({
    schema,
    projects,
}: {
    schema: SchemaComponent[]
    projects: string
}) {
    const methods = useMemo(
        () =>
            dataMethods(schema, {
                projects: { url: projects },
                'assignment.project': { url: projects, list: 'briefed' },
            }),
        [schema, projects],
    )

    return <Schema schema={schema} methods={methods} />
}
```

For a table bound to a searchable list, set `searchable: true` and `searchPlaceholder: 'Search projects'` in its props. Set `individuallySearchable: true` on each column with its own search. Use `searchDebounce` in milliseconds or `searchOnBlur: true` to control when the table sends `search` and `columnSearches` to the data source.

For a list with numbered or simple pagination, add the source's [grouping choices](custom-columns#grouping-rows) to `groups`. `dataMethods()` uses the source's default grouping and direction unless you set `grouping` and `groupingDirection`. Set `grouping: ''` to start ungrouped.

Place selects in a `form` and give them their absolute key, such as `assignment.project` inside the form keyed `assignment`. A `table` shows each value as text.

For a custom component, bind its key to a source and use [`useComponentMethod()`](custom-components#calling-methods-on-the-server) to `call('readData', { attributes: ['name'], perPage: 5 }, signal)`. The binding chooses the source and list.

Outside a bound component, use `readData()` directly, for example to read one record for an infolist. It throws a `MethodError` with the status when the source rejects the request:

```tsx
import { readData } from '@filament-hq/ui/react'

export async function projectName(projects: string, key: string) {
    const { record } = await readData(projects, {
        key,
        attributes: ['name'],
    })

    return record.attributes.name
}
```

To show a select's existing value, request its label with `readData(projects, { list: 'briefed', optionLabels: [key] })` and pass the result's `optionLabels` to the select's `optionLabels` prop.

For a table, set `paginationPageOptions` to the page sizes the source allows and `perPage` to one of those sizes. `dataMethods()` uses the navigation returned by the source. An empty `paginationPageOptions` array hides navigation.

When calling `readData()` yourself, check for `total` on counted pages, `hasMore` on simple pages or `nextCursor` and `previousCursor` on cursor pages. Pass a non-null cursor as `cursor` instead of `page`, keeping the same list, filters, sort and page size.

Use only paths your server provides. Never accept a URL from a user or model.

### Addressing components and field values

The backend works out two names for each component, so the frontend never builds either:

- A node's `key` addresses the component, such as `settings.billing.city`. Pass it to [`useComponentMethod()`](custom-components#calling-methods-on-the-server), [`useSurface()`](actions-and-modals#opening-a-modal-from-a-custom-component) and [`useUpload()`](uploads#uploading-from-your-own-control).
- A field's `name` prop is its state path in the form, such as `address.city`. [`useField()`](custom-fields#binding-a-field-to-its-state) reads and writes the value there.
