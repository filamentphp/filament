import { createContext } from 'react'

import type { FormValue, MethodResponse, TableProps } from '../core/contract'
import { xsrfToken } from '../core/xsrf'
import { loadedAssetVersion } from './asset-version'
import type { WriteRequest } from './form-updates'
import { isMethodResponse, MethodError } from './method-error'
import { sendNotification } from './notification-queue'
import { getPageState } from './page-state'
import { confirmLeavingPage } from './unsaved-changes'

/** The page's `methodsUrl`, which runs its components' methods. */
export const MethodsUrlContext = createContext<string | null>(null)
export const EmbeddedSchemaContext = createContext<string | null>(null)

const reloadedForAssets = 'filament:reloaded-for-assets'

/**
 * Reloads the page for the host's new assets, unless it would discard
 * unsaved input the user doesn't agree to lose. It tries once per version,
 * so neither a host that keeps answering with them nor a user who stayed
 * loops or is asked again. Returns whether the page is reloading.
 */
function reloadForAssets(version: string) {
    try {
        if (sessionStorage.getItem(reloadedForAssets) === version) return false
        sessionStorage.setItem(reloadedForAssets, version)
    } catch {
        // Without storage, reloading on every stale request is the only way to pick up the new assets.
    }
    if (!confirmLeavingPage()) return false
    window.location.reload()
    return true
}

/**
 * Runs a component's method on the server. It posts the values of the form
 * around the component instead of putting them in the URL, where logs would
 * keep them, along with the page's state, such as its applied filters.
 * `afterStateUpdated` sends the changed fields, whose hooks run, and renders
 * the form again. A response other than a success rejects with
 * a {@link MethodError}, except that a host with newer assets than the
 * page's reloads it, unless the user keeps their unsaved changes.
 */
export async function callMethod<Result>(
    methodsUrl: string | null,
    body: Pick<
        WriteRequest,
        'editBaseline' | 'resolutions' | 'loadedSchemas'
    > & {
        component: string
        form?: string
        table?:
            | WriteRequest['table']
            | (Pick<
                  TableProps,
                  | 'cursor'
                  | 'perPage'
                  | 'sort'
                  | 'direction'
                  | 'grouping'
                  | 'groupingDirection'
                  | 'search'
                  | 'columnSearches'
              > & {
                  component: string
                  selection?: string
                  page?: number
                  tab?: string
                  filters: Record<string, FormValue>
              })
        method: string
        arguments: Record<string, unknown>
        state: Record<string, FormValue>
        /** The fields changed since the server last saw them, whose hooks run. */
        updated?: string[]
        /** The value of each field in `updated` when the server last saw it. */
        old?: Record<string, FormValue>
    },
    signal?: AbortSignal,
    redirect: RequestRedirect = [
        'filament:authorizeForm',
        'filament:refreshForm',
        'filament:refresh',
        'filament:load',
        'getRecords',
        'getTabBadges',
        'getTimeline',
        'getDiscussions',
        'readSurface',
    ].includes(body.method)
        ? 'manual'
        : 'follow',
    {
        keepalive = false,
        deferNotifications = false,
    }: Pick<RequestInit, 'keepalive'> & { deferNotifications?: boolean } = {},
): Promise<MethodResponse<Result>> {
    if (methodsUrl === null) {
        throw new Error('Filament components with methods must be on a page.')
    }

    // An abort before dispatch is a cancellation. Once sent, a missing
    // response cannot tell a writing caller whether the server committed.
    signal?.throwIfAborted()
    const token = xsrfToken()
    const version = loadedAssetVersion()
    const response = await fetch(methodsUrl, {
        method: 'POST',
        keepalive,
        signal,
        redirect,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(token && { 'X-XSRF-TOKEN': token }),
            ...(version && { 'X-Inertia-Version': version }),
        },
        body: JSON.stringify({ ...getPageState(methodsUrl), ...body }),
    }).catch(() => {
        throw new MethodError('The server did not respond.', 0)
    })

    // The host deployed new assets, and answers as Inertia answers a stale visit.
    if (response.status === 409 && response.headers.has('X-Inertia-Location')) {
        if (reloadForAssets(response.headers.get('X-Inertia-Version') ?? ''))
            return new Promise<never>(() => {})
        // 419, Laravel's "page expired", asks the user to reload, while callers read 409 as a conflict.
        throw new MethodError(
            `Filament couldn't run the method \`${body.method}\`: the page's assets are out of date.`,
            419,
            { staleAssets: true },
        )
    }

    if (!response.ok) {
        const validation =
            response.status === 422
                ? await response.json().catch(() => null)
                : null
        throw new MethodError(
            `Filament couldn't run the method \`${body.method}\`: ${response.status}`,
            response.status,
            {
                errors: validation?.errors,
                recordUnavailable:
                    !!body.table &&
                    'key' in body.table &&
                    [403, 404].includes(response.status),
                csrfTokenMismatch:
                    response.status === 403 &&
                    response.headers.get('X-CSRF-Error') === 'token-mismatch',
                operationRefused:
                    response.headers
                        .get('X-Filament-Edit-Refusal')
                        ?.toLowerCase() === 'operation',
                redirected: response.type === 'opaqueredirect',
            },
        )
    }

    const data = await response.json().catch(() => null)
    if (!isMethodResponse(data)) {
        throw new MethodError('The server response was incomplete.', 0)
    }

    signal?.throwIfAborted()
    if (!deferNotifications) data.notifications?.forEach(sendNotification)
    return data as MethodResponse<Result>
}
