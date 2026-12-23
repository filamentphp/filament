import { useState } from 'react'

import type { FormValue, ProposalEntry as Proposal } from '../core/contract'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { Confirmation } from './confirmation'
import { isMethodResponse, MethodError, unconfirmed } from './method-error'
import {
    closeNotification,
    redirectWithNotifications,
    sendNotification,
} from './notification-queue'
import type { TimelineEntryProps } from './timeline-source'
import { useSurface } from './use-surface'

const statuses = {
    open: 'Waiting for review',
    applied: 'Applied',
    dismissed: 'Dismissed',
} as const

function display(value: FormValue) {
    if (value === null || value === '') return 'Empty'
    if (typeof value === 'boolean') return value ? 'Yes' : 'No'

    return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

function same(left: FormValue, right: FormValue) {
    // Saved and submitted values can differ in type, such as `89` and `'89'`.
    return display(left) === display(right)
}

export function ProposalEntry({
    component,
    disabled,
    sourceKey,
    props,
    refresh,
    entry,
}: TimelineEntryProps) {
    const data = entry.data as Proposal
    const methods = useComponentMethod(component)
    const surface = useSurface(component)
    const [busy, setBusy] = useState(false)
    const notification = `proposal-${component}-${sourceKey}-${entry.id}`
    const mount = { scope: props.scope, proposal: entry.id }

    function review() {
        closeNotification(notification)
        surface.open('applyProposal', mount, {
            // Applying changes the record, so every component showing it is stale.
            succeeded: () =>
                redirectWithNotifications(location.pathname + location.search),
        })
    }

    async function dismiss() {
        setBusy(true)
        closeNotification(notification)
        let shouldRefresh = true
        try {
            const response = await methods.write(`${sourceKey}:dismiss`, mount)
            shouldRefresh = isMethodResponse(response)
        } catch (error) {
            sendNotification({
                id: notification,
                title: unconfirmed(error)
                    ? 'Could not confirm the change. Check the suggestion before trying again.'
                    : error instanceof MethodError && error.status === 409
                      ? 'Someone already reviewed this suggestion.'
                      : 'Could not dismiss the suggestion. Check your access and try again.',
                status: 'danger',
            })
        } finally {
            if (shouldRefresh) await refresh()
            setBusy(false)
        }
    }

    return (
        <div className="fi-proposal">
            <div className="fi-proposal-meta">
                <span className="fi-proposal-author">
                    {data.proposer ?? 'Former participant'}
                </span>
                suggested changes
                <Badge color={data.status === 'open' ? 'warning' : 'gray'}>
                    {statuses[data.status]}
                </Badge>
            </div>
            {data.fields.length > 0 && (
                <dl className="fi-proposal-changes">
                    {data.fields.map((field) => {
                        const changed =
                            data.status === 'open' &&
                            !same(field.original, field.current)

                        return (
                            <div key={field.name} className="fi-proposal-change">
                                <dt>{field.label}</dt>
                                <dd>
                                    {data.status === 'open' ? (
                                        <>
                                            <span>{display(field.current)}</span>
                                            <span aria-hidden="true">→</span>
                                            <span className="fi-sr-only">to</span>
                                            <strong>
                                                {display(field.suggested)}
                                            </strong>
                                        </>
                                    ) : (
                                        <>
                                            <span>
                                                {display(field.original)}
                                            </span>
                                            <span aria-hidden="true">→</span>
                                            <span className="fi-sr-only">to</span>
                                            <span>
                                                {display(field.suggested)}
                                            </span>
                                        </>
                                    )}
                                </dd>
                                {changed && (
                                    <dd className="fi-proposal-conflict">
                                        <Badge color="warning">Changed</Badge>
                                        It was {display(field.original)} when{' '}
                                        suggested.
                                    </dd>
                                )}
                            </div>
                        )
                    })}
                </dl>
            )}
            {data.hiddenFields > 0 && (
                <p className="fi-proposal-meta">
                    {data.hiddenFields === 1
                        ? 'Includes 1 change you can’t view.'
                        : `Includes ${data.hiddenFields} changes you can’t view.`}
                </p>
            )}
            {data.status !== 'open' && data.decidedBy && (
                <p className="fi-proposal-meta">
                    {statuses[data.status]} by {data.decidedBy}
                </p>
            )}
            {(data.canApply || data.canDismiss) && (
                <div className="fi-proposal-actions">
                    {data.canApply && (
                        <Button
                            size="sm"
                            disabled={disabled || busy}
                            onClick={review}
                        >
                            Review and apply
                        </Button>
                    )}
                    {data.canDismiss && (
                        <Confirmation
                            heading="Dismiss suggestion?"
                            description="It can't be applied after you dismiss it."
                            confirmLabel="Dismiss"
                            cancelLabel="Cancel"
                            color="danger"
                            disabled={disabled || busy}
                            action={dismiss}
                            trigger={
                                <Button
                                    size="sm"
                                    variant="outlined"
                                    color="gray"
                                    disabled={disabled || busy}
                                >
                                    Dismiss
                                </Button>
                            }
                        />
                    )}
                </div>
            )}
        </div>
    )
}
