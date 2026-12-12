import { useEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

/** Local clipboard feedback, without form requests or global notifications. */
export function useClipboard({
    disabled = false,
    copyMessage = 'Copied!',
    copyMessageDuration = 2000,
}: {
    disabled?: boolean
    copyMessage?: string
    copyMessageDuration?: number
} = {}) {
    const [feedback, setFeedback] = useState('')
    const [pending, setPending] = useState(false)
    const operation = useRef(0)
    const busy = useRef(false)
    const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

    useEffect(() => {
        setFeedback('')
        setPending(false)
        busy.current = false

        return () => {
            operation.current++
            clearTimeout(timer.current)
        }
    }, [disabled])

    const copy = async (text: string) => {
        if (disabled || busy.current) {
            return
        }

        const current = ++operation.current
        clearTimeout(timer.current)
        busy.current = true
        // Commit the empty live region even when the caller starts a transition.
        flushSync(() => {
            setPending(true)
            setFeedback('')
        })

        try {
            if (!window.isSecureContext || !navigator.clipboard?.writeText) {
                throw new Error('Clipboard unavailable')
            }

            // Call before any await so browsers retain the user's activation.
            await navigator.clipboard.writeText(text)

            if (operation.current !== current) {
                return
            }

            setFeedback(
                typeof copyMessage === 'string' && copyMessage.trim()
                    ? copyMessage
                    : 'Copied!',
            )
            const duration =
                Number.isFinite(copyMessageDuration) &&
                copyMessageDuration >= 1 &&
                copyMessageDuration <= 2_147_483_647
                    ? copyMessageDuration
                    : 2000
            timer.current = setTimeout(() => setFeedback(''), duration)
        } catch {
            if (operation.current === current) {
                setFeedback(
                    'Could not copy. Select the text and copy it manually.',
                )
            }
        } finally {
            if (operation.current === current) {
                busy.current = false
                setPending(false)
            }
        }
    }

    return { copy, feedback, pending }
}
