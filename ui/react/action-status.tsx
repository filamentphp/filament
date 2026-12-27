import { useEffect, useRef, useState } from 'react'

import type { Notification } from '../core/contract'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { sendNotification } from './notification-queue'
import { useTranslations, type Translate } from './translations'

const outcomes = {
    accepted: { status: 'info' },
    success: { status: 'success' },
    partialSuccess: { status: 'warning', persistent: true },
    failure: { status: 'danger', persistent: true },
    unknown: { status: 'info' },
} satisfies Record<string, Pick<Notification, 'status' | 'persistent'>>

/** Tells the user that the action accepted work, which finishes in the background. */
export function notifyAccepted(requestId: string, t: Translate) {
    sendNotification({
        id: `action-status-${requestId}`,
        title: t('filament-actions::status.notifications.accepted.title'),
        body: t('filament-actions::status.notifications.accepted.body'),
        status: 'info',
    })
}

export function ActionStatus({
    componentKey,
    requestId,
}: {
    componentKey: string
    requestId: string
}) {
    const t = useTranslations()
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
        const receipt = await methods
            .call<{ id: string; outcome: keyof typeof outcomes }>(
                'actionResult',
                { requestId },
                controller.signal,
            )
            .catch(() => null)
        if (controller.signal.aborted) return
        pending.current = null
        setChecking(false)
        const id = `action-status-${requestId}`
        if (
            receipt?.id !== requestId ||
            !Object.hasOwn(outcomes, receipt.outcome)
        ) {
            sendNotification({
                id,
                title: t(
                    'filament-actions::status.notifications.unavailable.title',
                ),
                body: t(
                    'filament-actions::status.notifications.unavailable.body',
                ),
                status: 'danger',
            })
            return
        }
        sendNotification({
            id,
            ...outcomes[receipt.outcome],
            title: t(
                `filament-actions::status.outcomes.${receipt.outcome}.title`,
            ),
            body: t(
                `filament-actions::status.outcomes.${receipt.outcome}.body`,
            ),
        })
        setSettled(
            receipt.outcome !== 'accepted' && receipt.outcome !== 'unknown',
        )
    }

    if (settled) return null

    return (
        <div className="fi-action-status">
            <Button
                type="button"
                size="sm"
                color="gray"
                variant="outlined"
                aria-busy={checking}
                disabled={checking}
                focusableWhenDisabled
                onClick={check}
            >
                {checking
                    ? t('filament-actions::status.actions.check.checking')
                    : t('filament-actions::status.actions.check.label')}
            </Button>
        </div>
    )
}
