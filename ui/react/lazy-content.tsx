import DOMPurify from 'dompurify'
import { useContext, useEffect, useRef, useState } from 'react'

import type { FormValue, LazyLoading, SchemaComponent } from '../core/contract'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FormContext } from './form'
import { MethodError } from './method-error'
import { independentRead, nextRefreshSequence } from './poll'
import { denied } from './realtime'

type VisibleNode = Exclude<SchemaComponent, { hidden: true }>

export function LazyContent({
    component,
    definition,
    loading,
    replace,
}: {
    component: string
    definition: VisibleNode
    loading: LazyLoading
    replace: (node: VisibleNode | null, sequence: number) => void
}) {
    const element = useRef<HTMLDivElement>(null)
    const form = useContext(FormContext)
    const method = useComponentMethod(component)
    const errorNotifications = useContext(ErrorNotificationsContext)
    const latest = useRef({ method, replace, form, errorNotifications })
    latest.current = { method, replace, form, errorNotifications }
    const [failure, setFailure] = useState<VisibleNode>()
    const failed = failure === definition
    const invalid = loading.fields?.some((name) =>
        Object.hasOwn(form?.errors ?? {}, name),
    )

    useEffect(() => {
        if (failed) return
        const target = element.current!
        const controller = new AbortController()
        const observer = new IntersectionObserver(([entry]) => {
            if (entry?.isIntersecting) void load()
        })
        function linked() {
            const timeline = new URLSearchParams(location.hash.slice(1)).get(
                'timeline',
            )
            return (
                timeline === component || timeline?.startsWith(`${component}.`)
            )
        }
        function follow() {
            if (linked()) void load()
        }
        let started = false
        async function load() {
            if (started || controller.signal.aborted) return
            started = true
            observer.disconnect()
            const sequence = nextRefreshSequence()
            let sent: Record<string, FormValue> | undefined
            let node: SchemaComponent | null | undefined
            let status: number | undefined
            try {
                node = await independentRead((signal) => {
                    sent = latest.current.form?.currentValues()
                    return latest.current.method.call<SchemaComponent>(
                        'filament:load',
                        {},
                        signal,
                    )
                }, controller.signal)
                if (
                    !node ||
                    node.key !== component ||
                    node.type !== definition.type ||
                    (!node.hidden && node.lazyLoaded)
                ) {
                    throw new Error('Invalid lazy load response.')
                }
            } catch (error) {
                node = denied(error) ? null : undefined
                if (error instanceof MethodError) status = error.status
            }
            if (controller.signal.aborted || !target.isConnected) return
            // Coalesce edits made during this read into one request for the latest draft.
            if (latest.current.form?.currentValues() !== sent) {
                started = false
                if (invalid || linked()) void load()
                else observer.observe(target)
                return
            }
            if (node === undefined) {
                setFailure(definition)
                notifyRequestFailure(
                    latest.current.errorNotifications,
                    status,
                    {
                        title: 'Could not load this content.',
                    },
                )
            } else
                latest.current.replace(
                    node && !node.hidden ? node : null,
                    sequence,
                )
        }
        if (invalid) {
            target.dispatchEvent(
                new CustomEvent('filament:reveal', { bubbles: true }),
            )
            void load()
        } else {
            observer.observe(target)
            follow()
            window.addEventListener('hashchange', follow)
        }
        return () => {
            window.removeEventListener('hashchange', follow)
            observer.disconnect()
            controller.abort()
        }
    }, [component, definition, failed, invalid])

    return (
        <div
            ref={element}
            className="fi-sc fi-sc-loading"
            tabIndex={-1}
            aria-busy={!failed}
            data-fi-deferred-error={invalid && !failed ? '' : undefined}
        >
            {failed ? (
                <div className="fi-sc-loading-error">
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        onClick={() => {
                            const target = element.current!
                            const owner =
                                target.closest<HTMLElement>(
                                    '[data-fi-lazy-owner]',
                                ) ?? target
                            owner.tabIndex = -1
                            owner.focus({ preventScroll: true })
                            setFailure(undefined)
                        }}
                    >
                        Retry
                    </Button>
                </div>
            ) : (
                <div className="fi-sc-loading-indicator" role="status">
                    <span className="fi-sr-only">Loading…</span>
                    {loading.placeholder ? (
                        <div
                            className="fi-loading-placeholder-content"
                            aria-hidden="true"
                            inert
                            dangerouslySetInnerHTML={{
                                __html: DOMPurify.sanitize(
                                    loading.placeholder,
                                    {
                                        ALLOWED_TAGS: [
                                            'div',
                                            'span',
                                            'p',
                                            'strong',
                                            'em',
                                            'br',
                                        ],
                                        ALLOWED_ATTR: ['class'],
                                    },
                                ),
                            }}
                        />
                    ) : (
                        <span aria-hidden="true">Loading…</span>
                    )}
                </div>
            )}
        </div>
    )
}
