import type { MouseEvent } from 'react'

export function followFragment(event: MouseEvent) {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    )
        return
    const link =
        event.target instanceof Element && event.target.closest('a[href]')
    if (
        !(link instanceof HTMLAnchorElement) ||
        !link.hash ||
        link.origin !== location.origin ||
        link.pathname !== location.pathname ||
        link.search !== location.search
    )
        return

    // A fragment alone skips destination authorization, even when the link hasn't changed.
    event.preventDefault()
    if (location.hash !== link.hash) location.hash = link.hash
    location.reload()
}

export async function focusFragment(target: HTMLElement | null) {
    if (!target) return
    const fragment = location.hash
    const focused = document.activeElement
    const reveals: Promise<void>[] = []
    target.dispatchEvent(
        new CustomEvent('filament:reveal', { bubbles: true, detail: reveals }),
    )
    await Promise.all(reveals)
    if (
        target.isConnected &&
        location.hash === fragment &&
        document.activeElement === focused
    )
        target.focus()
}
