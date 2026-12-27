import { Textarea } from '@ui-sdk/react/textarea'
import { type ReactElement, useEffect, useId, useState } from 'react'

import type { ApprovalTimelineEntryData, FormValue } from '../core/contract'
import { navigationUrl } from './action-effects'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { Confirmation } from './confirmation'
import { InputWrapper } from './input-wrapper'
import { MethodError, needsRefresh } from './method-error'
import { redirectWithNotifications, toaster } from './notification-queue'
import { reviewValue } from './review-choices'
import type { TimelineEntryProps, TimelineSourceProps } from './timeline-source'
import { extraFields, useSurface } from './use-surface'

function displayInput(value: FormValue) {
    if (value === null) return 'Not set'
    if (value === '') return 'Blank'
    if (typeof value === 'boolean') return value ? 'Yes' : 'No'

    return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

const statuses: Record<
    ApprovalTimelineEntryData['status'],
    [label: string, color: string]
> = {
    pending: ['Awaiting review', 'warning'],
    approved: ['Approved', 'success'],
    rejected: ['Rejected', 'danger'],
    changesRequested: ['Changes requested', 'info'],
}

const outcomes: Record<
    NonNullable<ApprovalTimelineEntryData['outcome']>,
    string
> = {
    success: 'Completed.',
    accepted: 'Running in the background.',
    partialSuccess: 'Completed in part.',
    failure: 'Request approval again to retry.',
    unknown: 'Check the result before continuing.',
    halt: 'The action stopped before it completed.',
    cancel: 'The action was cancelled.',
}

export function ApprovalControls({ refresh }: TimelineSourceProps) {
    useEffect(() => {
        const request = () =>
            toaster
                .toasts()
                .find(({ id }) => id === 'filament:approval-requested')?.data
        let previous = request()
        return toaster.subscribe(() => {
            const current = request()
            if (current && current !== previous) void refresh()
            previous = current
        })
    }, [refresh])
    return null
}

export function Explanation({
    onChange,
    disabled,
}: {
    onChange: (value: string) => void
    disabled?: boolean
}) {
    const id = useId()
    const [atLimit, setAtLimit] = useState(false)
    return (
        <div className="fi-sc-approval-explanation">
            <label htmlFor={id} className="fi-fo-field-label">
                <span className="fi-fo-field-label-content">
                    Explanation (optional)
                </span>
            </label>
            <InputWrapper>
                <Textarea
                    id={id}
                    className="fi-input"
                    disabled={disabled}
                    rows={3}
                    maxLength={2000}
                    onValueChange={(value) => {
                        setAtLimit(value.length >= 2000)
                        onChange(value)
                    }}
                />
            </InputWrapper>
            {atLimit && (
                <span role="status">2,000 character limit reached.</span>
            )}
        </div>
    )
}

const decisions = {
    approve: ['Approve', 'success', 'Approve this request?'],
    requestChanges: ['Request changes', 'gray', 'Request changes?'],
    reject: ['Reject', 'danger', 'Reject this request?'],
} as const

export function ApprovalEntry({
    component,
    sourceKey,
    props,
    disabled,
    refresh,
    entry,
    recovery,
}: TimelineEntryProps & {
    recovery?: { link: ReactElement; action: ReactElement }
}) {
    const data = entry.data as unknown as ApprovalTimelineEntryData
    const { fields, hiddenFields = 0, confirmation } = data
    const display = recovery ? reviewValue : displayInput
    const title = recovery ? `Recovery request: ${data.action}` : data.action
    const canRun = data.canRun && !fields
    const recoveryAction = (data.canApply || canRun) && recovery?.action
    const pending = data.status === 'pending' && !data.superseded
    const surface = useSurface(component)
    const method = useComponentMethod(component)
    const [explanation, setExplanation] = useState('')
    const [label, color] = statuses[data.status]

    // Running an action can change every component showing this record.
    const reload = () =>
        redirectWithNotifications(location.pathname + location.search)

    // Someone else may have decided or used the request, so a refusal reloads the entry.
    const write = async (
        name: 'run' | 'decide',
        methodArguments: Record<string, unknown>,
    ) => {
        try {
            const { result } = await method.write(
                `${sourceKey}:${name}`,
                methodArguments,
            )
            if (name === 'run') {
                const url = navigationUrl(
                    typeof result === 'string' ? result : null,
                )
                return url ? redirectWithNotifications(url) : reload()
            }
        } catch (failure) {
            if (needsRefresh(failure)) await refresh()
            if (name === 'decide') {
                throw new Error(
                    failure instanceof MethodError && failure.status === 409
                        ? 'This request changed. Check it before deciding again.'
                        : 'The decision could not be saved. Check your access and try again.',
                    { cause: failure },
                )
            }
            throw failure
        }
        await refresh()
    }

    const review = () => {
        surface.open(
            'applyApproval',
            { id: entry.id },
            {
                succeeded: reload,
                [extraFields]: (setArguments) => (
                    <>
                        <div className="fi-sc-approval-requested-values">
                            <strong>Requested changes</strong>
                            {fields?.map(
                                ({ name, label, original, suggested }) => (
                                    <div key={name}>
                                        <bdi>{label}</bdi>:{' '}
                                        <bdi>{display(original)}</bdi>{' '}
                                        <span aria-hidden="true">→</span>
                                        <span className="fi-sr-only">
                                            to
                                        </span>{' '}
                                        <bdi>{display(suggested)}</bdi>
                                    </div>
                                ),
                            )}
                        </div>
                        <Explanation
                            onChange={(explanation) =>
                                setArguments({ explanation })
                            }
                        />
                    </>
                ),
            },
        )
    }

    const decide = (decision: keyof typeof decisions) => {
        const [label, color, heading] = decisions[decision]
        return (
            <Confirmation
                heading={heading}
                description={`${title} · Requested by ${data.requester ?? 'a former user'}`}
                confirmLabel={label}
                cancelLabel="Cancel"
                color={color}
                disabled={disabled}
                trigger={
                    <Button size="sm" color={color}>
                        {label}
                    </Button>
                }
                onOpenChange={(open) => {
                    if (open) setExplanation('')
                }}
                action={() =>
                    write('decide', {
                        ...(recovery && { scope: props.scope }),
                        id: entry.id,
                        decision,
                        explanation,
                    })
                }
            >
                <Explanation onChange={setExplanation} />
            </Confirmation>
        )
    }

    return (
        <article
            className="fi-sc-approval-entry"
            aria-label={`${title}, ${new Date(entry.occurredAt).toLocaleString()}`}
        >
            <header>
                <strong>{title}</strong>
                {(!data.superseded || data.status !== 'pending') && (
                    <Badge color={color}>{label}</Badge>
                )}
                {data.outcome === 'failure' && (
                    <Badge color="danger">Run failed</Badge>
                )}
                {data.superseded && <Badge>Replaced by a newer request</Badge>}
                {recovery?.link}
            </header>
            <p>
                Requested by <bdi>{data.requester ?? 'a former user'}</bdi>
            </p>
            {(fields ?? data.input).length > 0 && (
                <dl>
                    {data.input.map(({ name, label, value }) => (
                        <div key={name}>
                            <dt>{label}</dt>
                            <dd>
                                <bdi>{display(value)}</bdi>
                            </dd>
                        </div>
                    ))}
                    {fields?.map((field) => {
                        const original = display(field.original)
                        const before = pending
                            ? display(field.current)
                            : original
                        const requested = display(field.suggested)
                        const after =
                            field.reviewed === undefined
                                ? requested
                                : display(field.reviewed)

                        return (
                            <div key={field.name}>
                                <dt>{field.label}</dt>
                                <dd>
                                    <bdi>{before}</bdi>
                                    <span aria-hidden="true">→</span>
                                    <span className="fi-sr-only">to</span>
                                    {pending || after !== requested ? (
                                        <strong>
                                            <bdi>{after}</bdi>
                                        </strong>
                                    ) : (
                                        <bdi>{after}</bdi>
                                    )}
                                </dd>
                                {after !== requested && (
                                    <dd>
                                        <span>
                                            Originally requested:{' '}
                                            <bdi>{requested}</bdi>
                                        </span>
                                    </dd>
                                )}
                                {before !== original && (
                                    <dd>
                                        <Badge color="warning">Changed</Badge>
                                        <span>
                                            It was <bdi>{original}</bdi> when
                                            requested.
                                        </span>
                                    </dd>
                                )}
                            </div>
                        )
                    })}
                </dl>
            )}
            {hiddenFields > 0 && (
                <p>
                    {hiddenFields === 1
                        ? 'Includes 1 change you can’t view.'
                        : `Includes ${hiddenFields} changes you can’t view.`}
                </p>
            )}
            {data.decidedAt && (
                <p>
                    {label} by <bdi>{data.reviewer ?? 'a former user'}</bdi> on{' '}
                    <time dateTime={data.decidedAt}>
                        {new Date(data.decidedAt).toLocaleString(undefined, {
                            dateStyle: 'medium',
                            timeStyle: 'short',
                        })}
                    </time>
                </p>
            )}
            {data.explanation && (
                <blockquote>
                    <bdi>{data.explanation}</bdi>
                </blockquote>
            )}
            {data.outcome && <p>{outcomes[data.outcome]}</p>}
            {recovery &&
                !data.superseded &&
                data.status === 'changesRequested' && (
                    <p>Open the original change to request recovery again.</p>
                )}
            {data.canRun && (
                <p>
                    {recovery
                        ? 'A new recovery request for this action replaces this approval.'
                        : 'Submitting a new request for this action replaces this approval.'}
                </p>
            )}
            {(data.canDecide || data.canApply || recoveryAction) && (
                <div className="fi-sc-approval-entry-actions">
                    {recoveryAction}
                    {!recovery && data.canApply && (
                        <Button size="sm" disabled={disabled} onClick={review}>
                            Review and apply
                        </Button>
                    )}
                    {data.canDecide && !fields && decide('approve')}
                    {data.canDecide && decide('requestChanges')}
                    {data.canDecide && decide('reject')}
                </div>
            )}
            {!recovery && canRun && (
                <div className="fi-sc-approval-entry-actions">
                    <Confirmation
                        heading={confirmation?.heading ?? data.action}
                        description={
                            confirmation?.description ??
                            'Are you sure you would like to do this?'
                        }
                        confirmLabel={
                            confirmation?.submitActionLabel ?? data.action
                        }
                        cancelLabel={
                            confirmation?.cancelActionLabel ?? 'Cancel'
                        }
                        color={confirmation?.color ?? undefined}
                        disabled={disabled}
                        trigger={
                            <Button
                                size="sm"
                                color={confirmation?.color ?? undefined}
                            >
                                {data.action}
                            </Button>
                        }
                        action={() => write('run', { id: entry.id })}
                    />
                </div>
            )}
        </article>
    )
}
