import { useEffect, useState } from 'react'

/** Mount the live region before announcing loading, and delay the spinner for fast requests. */
export function LoadingIndicator({
    label,
    'aria-hidden': hidden,
}: {
    label?: string
    'aria-hidden'?: boolean
}) {
    const [ready, setReady] = useState(false)
    useEffect(() => {
        const frame = requestAnimationFrame(() => setReady(true))
        return () => cancelAnimationFrame(frame)
    }, [])

    return (
        <span
            className="fi-loading-indicator"
            role="status"
            aria-hidden={hidden}
        >
            <span className="fi-sr-only">
                {ready && (label ?? 'Loading...')}
            </span>
            <span aria-hidden="true">{label}</span>
        </span>
    )
}
