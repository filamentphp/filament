import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
    createCollapsibleController,
} from '@ui-sdk/react/collapsible'
import {
    type ComponentProps,
    createContext,
    type ReactElement,
    type ReactNode,
    type RefCallback,
    useCallback,
    useContext,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { DisclosureProps } from '../core/contract'

// A disabled fieldset prevents the trigger from revealing read-only content.
export const DisabledFieldsetContext = createContext(false)
const ScopeContext = createContext<string | null>(null)
const PanelContext = createContext<RefCallback<HTMLDivElement> | undefined>(
    undefined,
)

/** Scopes disclosure preferences to a panel and page, excluding query parameters. */
export function DisclosureScope({
    panelId,
    pageUrl,
    children,
}: {
    panelId: string
    pageUrl: string
    children: ReactNode
}) {
    const path = new URL(pageUrl, 'http://filament.local').pathname

    return (
        <ScopeContext.Provider value={JSON.stringify([panelId, path])}>
            {children}
        </ScopeContext.Provider>
    )
}

/** Return `true` from `requestOpen` when focus must wait for `completeReveal`. */
export function useDisclosureReveal(
    requestOpen: (content: HTMLDivElement) => boolean,
) {
    const reveals = useRef(new Set<() => void>()).current
    const completeReveal = useCallback(() => {
        for (const resolve of reveals) resolve()
        reveals.clear()
    }, [reveals])

    const panel = useCallback(
        (content: HTMLDivElement | null) => {
            if (!content) return

            const reveal = (event: Event) => {
                const pending = new Promise<void>((resolve) =>
                    reveals.add(resolve),
                )
                if (!requestOpen(content)) {
                    completeReveal()
                    return
                }

                const revealEvent = event as CustomEvent<
                    Promise<void>[] | undefined
                >
                revealEvent.detail?.push(pending)
            }
            content.addEventListener('filament:reveal', reveal)

            return () => {
                content.removeEventListener('filament:reveal', reveal)
                completeReveal()
            }
        },
        [requestOpen, completeReveal, reveals],
    )

    return { panel, completeReveal }
}

/** A mounted disclosure with scoped, best-effort persistence and validation reveal. */
export function Disclosure({
    collapsible = true,
    collapsed = false,
    persistCollapsed = false,
    componentKey = '',
    children,
    render,
    className,
}: DisclosureProps & {
    componentKey?: string
    children: ReactNode
    render?: ReactElement
    className?: ComponentProps<typeof Collapsible>['className']
}) {
    const scope = useContext(ScopeContext)
    const inDisabledFieldset = useContext(DisabledFieldsetContext)
    const canCollapse = collapsible && !inDisabledFieldset
    const storageKey =
        scope && componentKey && persistCollapsed
            ? `filament:disclosure:${JSON.stringify([scope, componentKey])}`
            : null
    const identity = JSON.stringify([scope, componentKey, storageKey])
    const [choice, setChoice] = useState<{
        identity: string
        collapsed: boolean
    } | null>(null)
    const [controller] = useState(createCollapsibleController)
    const open =
        !canCollapse ||
        !(choice?.identity === identity ? choice.collapsed : collapsed)
    const fullyOpen = useRef(open)
    const revealed = useRef(false)

    useLayoutEffect(() => {
        if (!open) {
            fullyOpen.current = false
        }
    }, [open])

    useEffect(() => {
        // A linked child can request a reveal before this parent restores its preference.
        if (!storageKey || revealed.current) {
            return
        }

        try {
            const stored = localStorage.getItem(storageKey)
            if (stored === 'true' || stored === 'false') {
                setChoice({ identity, collapsed: stored === 'true' })
            }
        } catch {
            // Storage may be blocked; disclosure remains usable in memory.
        }
    }, [identity, storageKey])

    const { panel, completeReveal } = useDisclosureReveal(
        useCallback(() => {
            revealed.current = true
            if (controller.isOpen()) return !fullyOpen.current
            return controller.open()
        }, [controller]),
    )

    useLayoutEffect(
        () => () => {
            revealed.current = false
        },
        [identity],
    )

    return (
        <PanelContext.Provider value={panel}>
            <Collapsible
                render={render}
                className={className}
                open={open}
                disabled={!canCollapse}
                onOpenChange={(next, details) => {
                    if (!canCollapse) {
                        details.cancel()
                        return
                    }

                    fullyOpen.current = false
                    setChoice({ identity, collapsed: !next })
                    // Revealing errors must not overwrite the user's preference.
                    if (storageKey && details.reason === 'trigger-press') {
                        try {
                            localStorage.setItem(storageKey, String(!next))
                        } catch {
                            // A full or unavailable store does not prevent toggling.
                        }
                    }
                }}
                onOpenChangeComplete={(opened) => {
                    fullyOpen.current = opened
                    completeReveal()
                }}
                controller={controller}
            >
                {children}
            </Collapsible>
        </PanelContext.Provider>
    )
}

/** Disclosure content stays mounted so collapsing never removes form state. */
export function DisclosurePanel({
    children,
    className,
}: {
    children: ReactNode
    className?: string
}) {
    const panel = useContext(PanelContext)

    return (
        <CollapsiblePanel ref={panel} keepMounted className={className}>
            {children}
        </CollapsiblePanel>
    )
}

export { CollapsibleTrigger as DisclosureTrigger }
