import { useEffect, useRef, useState } from 'react'

import type { Notification } from '../core/contract'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { sendNotification } from './notification-queue'

const outcomes = {
    accepted: { title: 'Still processing', body: 'Check again later.', status: 'info' },
    success: { title: 'Completed', body: 'Reload the page to see the changes.', status: 'success' },
    partialSuccess: { title: 'Completed in part', body: 'Check the result before continuing.', status: 'warning', persistent: true },
    failure: { title: 'Failed', body: 'The action did not complete.', status: 'danger', persistent: true },
    unknown: { title: 'Outcome unknown', body: 'Check the result before continuing.', status: 'info' },
} satisfies Record<string, Notification>

/** Tells the user that the action accepted work, which finishes in the background. */
export function notifyAccepted(requestId: string) {
    sendNotification({ id: `action-status-${requestId}`, title: 'Accepted', body: 'The action finishes in the background.', status: 'info' })
}

export function ActionStatus({ componentKey, requestId }: {
    componentKey: string
    requestId: string
}) {
    const methods = useComponentMethod(componentKey)
    const pending = useRef<AbortController | null>(null)
    const [checking, setChecking] = useState(false)
    const [settled, setSettled] = useState(false)
    useEffect(() => () => pending.current?.abort(), [])

    const check = async () => {
        if (pending.current) return
        const controller = new AbortController()
        pending.current = controller
        setChecking(true)
        const receipt = await methods.call<{id: string; outcome: keyof typeof outcomes}>(
            'actionResult', { requestId }, controller.signal,
        ).catch(() => null)
        if (controller.signal.aborted) return
        pending.current = null
        setChecking(false)
        const id = `action-status-${requestId}`
        if (receipt?.id !== requestId || !Object.hasOwn(outcomes, receipt.outcome)) {
            sendNotification({ id, title: 'Unable to check the status', body: 'Try again later.', status: 'danger' })
            return
        }
        sendNotification({ id, ...outcomes[receipt.outcome] })
        setSettled(receipt.outcome !== 'accepted' && receipt.outcome !== 'unknown')
    }

    if (settled) return null

    return (
        <div className="fi-action-status">
            <Button type="button" size="sm" color="gray" variant="outlined" aria-busy={checking} disabled={checking} focusableWhenDisabled onClick={check}>
                {checking ? 'Checking…' : 'Check status'}
            </Button>
        </div>
    )
}
