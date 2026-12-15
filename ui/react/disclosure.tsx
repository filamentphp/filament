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
    const reveals = useRef(new Set<() => void>()).current
    const open =
        !canCollapse ||
        !(choice?.identity === identity ? choice.collapsed : collapsed)
    const fullyOpen = useRef(open)

    useLayoutEffect(() => {
        if (!open) {
            fullyOpen.current = false
        }
    }, [open])

    useEffect(() => {
        if (!storageKey) {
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

    const panel = useCallback(
        (content: HTMLDivElement | null) => {
            if (!content) {
                return
            }

            const reveal = (event: Event) => {
                if (controller.isOpen() && fullyOpen.current) {
                    return
                }

                const pending = new Promise<void>((resolve) =>
                    reveals.add(resolve),
                )
                const revealEvent = event as CustomEvent<
                    Promise<void>[] | undefined
                >
                revealEvent.detail?.push(pending)

                if (!controller.isOpen() && !controller.open()) {
                    for (const resolve of reveals) resolve()
                    reveals.clear()
                }
            }
            content.addEventListener('filament:reveal', reveal)

            return () => {
                content.removeEventListener('filament:reveal', reveal)
                for (const resolve of reveals) resolve()
                reveals.clear()
            }
        },
        [controller, reveals],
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
                    for (const resolve of reveals) resolve()
                    reveals.clear()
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
