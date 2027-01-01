import { useContext, useLayoutEffect, useRef, useState } from 'react'

import type { FormValue, PageFiltersProps } from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { FiltersForm, type FiltersFormResult } from './filters-form'
import { setPageState } from './page-state'
import { useTranslations } from './translations'

/** The page's filters, whose applied values every component on the page reads. */
export function PageFilters({ filters }: { filters: PageFiltersProps }) {
    const t = useTranslations()
    const url = useContext(MethodsUrlContext)!
    const writes = useRef<Promise<unknown>>(Promise.resolve())
    // Store the values before the content sends its first read.
    useState(() =>
        setPageState(url, 'pageFilters', filters.applied, { notify: false }),
    )
    // The server rendered the content with these values.
    useLayoutEffect(() => {
        setPageState(url, 'pageFilters', filters.applied, { notify: false })
    }, [url, filters])
    useLayoutEffect(
        () => () =>
            setPageState(url, 'pageFilters', undefined, { notify: false }),
        [url],
    )

    async function call(
        method: 'apply' | 'reset',
        methodArguments: { filters?: Record<string, FormValue> },
        signal: AbortSignal,
    ) {
        // A dispatched request can still write the session after its fetch aborts.
        // Finish it before sending the newest edit, skipping superseded pending edits.
        const write = writes.current
            .catch(() => undefined)
            .then(async () => {
                signal.throwIfAborted()
                const response = await callMethod<FiltersFormResult>(url, {
                    component: 'filament:pageFilters',
                    method,
                    arguments: methodArguments,
                    state: {},
                })
                return response.result
            })
        writes.current = write
        return write
    }

    return (
        <FiltersForm
            componentKey="pageFilters"
            filters={filters}
            layout={filters.layout ?? 'inline'}
            className="fi-page-filters"
            defaultTriggerIcon="panels::pages.dashboard.actions.filter"
            labels={{
                heading: t(
                    'filament-panels::pages/dashboard.actions.filter.modal.heading',
                ),
                apply: t(
                    'filament-panels::pages/dashboard.actions.filter.modal.actions.apply.label',
                ),
                reset: t(
                    'filament-panels::pages/dashboard.actions.filter.modal.actions.reset.label',
                ),
                cancel: t('filament-actions::modal.actions.cancel.label'),
            }}
            apply={(values, signal) =>
                call('apply', { filters: values }, signal)
            }
            reset={(signal) => call('reset', {}, signal)}
            onApplied={(applied) => setPageState(url, 'pageFilters', applied)}
        />
    )
}
