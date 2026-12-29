import { useEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

import { useTranslations } from './translations'

/** Local clipboard feedback, without form requests or global notifications. */
export function useClipboard({
    disabled = false,
    copyMessage,
}: {
    disabled?: boolean
    copyMessage?: string
} = {}) {
    const t = useTranslations()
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

            // An expression may work out empty text, which the server replaces too.
            setFeedback(
                copyMessage ||
                    t('filament::components/copyable.messages.copied'),
            )
            timer.current = setTimeout(() => setFeedback(''), 2000)
        } catch {
            if (operation.current === current) {
                setFeedback(t('filament::components/copyable.messages.failed'))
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

/** A copy control's tooltip state: new feedback opens it, then it closes on Escape, blur or leaving like any other. */
export function useFeedbackTooltip(feedback: string) {
    const [open, setOpen] = useState(false)
    const [shownFeedback, setShownFeedback] = useState(feedback)

    if (feedback !== shownFeedback) {
        setShownFeedback(feedback)
        if (feedback) setOpen(true)
    }

    return [open, setOpen] as const
}
