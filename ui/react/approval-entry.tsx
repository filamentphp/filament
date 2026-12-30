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
import { recoveryValue } from './review-choices'
import type { TimelineEntryProps, TimelineSourceProps } from './timeline-source'
import { useTranslations, type Translate, withDetails } from './translations'
import { extraFields, useSurface } from './use-surface'

function displayInput(value: FormValue, t: Translate) {
    if (value === null)
        return t('filament-schemas::components.timeline.values.not_set')
    if (value === '')
        return t('filament-schemas::components.timeline.values.blank')
    if (typeof value === 'boolean')
        return value
            ? t('filament-infolists::components.entries.icon.true')
            : t('filament-infolists::components.entries.icon.false')

    return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

const statuses: Record<
    ApprovalTimelineEntryData['status'],
    [label: string, color: string]
> = {
    pending: ['filament-actions::approval.status.pending', 'warning'],
    approved: ['filament-actions::approval.status.approved', 'success'],
    rejected: ['filament-actions::approval.status.rejected', 'danger'],
    changesRequested: [
        'filament-actions::approval.status.changes_requested',
        'info',
    ],
}

const outcomes: Record<
    NonNullable<ApprovalTimelineEntryData['outcome']>,
    string
> = {
    success: 'filament-actions::approval.outcomes.success',
    accepted: 'filament-actions::approval.outcomes.accepted',
    partialSuccess: 'filament-actions::approval.outcomes.partial_success',
    failure: 'filament-actions::approval.outcomes.failure',
    unknown: 'filament-actions::action.errors.unknown',
    halt: 'filament-actions::approval.outcomes.halt',
    cancel: 'filament-actions::approval.outcomes.cancel',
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
    const t = useTranslations()
    const id = useId()
    const [atLimit, setAtLimit] = useState(false)
    return (
        <div className="fi-sc-approval-explanation">
            <label htmlFor={id} className="fi-fo-field-label">
                <span className="fi-fo-field-label-content">
                    {t('filament-actions::approval.explanation.label')}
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
                <span role="status">
                    {t('filament-actions::approval.explanation.limit')}
                </span>
            )}
        </div>
    )
}

const decisions = {
    approve: ['approve', 'success'],
    requestChanges: ['request_changes', 'gray'],
    reject: ['reject', 'danger'],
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
    const t = useTranslations()
    const data = entry.data as unknown as ApprovalTimelineEntryData
    const { fields, hiddenFields = 0, confirmation } = data
    const display = recovery ? recoveryValue : displayInput
    const title = recovery
        ? t('filament-schemas::components.history.recovery.approval.title', {
              action: data.action,
          })
        : data.action
    const canRun = data.canRun && !fields
    const recoveryAction = (data.canApply || canRun) && recovery?.action
    const pending = data.status === 'pending' && !data.superseded
    const surface = useSurface(component)
    const method = useComponentMethod(component)
    const [explanation, setExplanation] = useState('')
    const [status, color] = statuses[data.status]
    const label = t(status)
    const requester =
        data.requester ?? t('filament-actions::approval.former_user')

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
                        ? t(
                              'filament-actions::approval.errors.decision_conflict',
                          )
                        : t(
                              'filament-actions::approval.errors.decision_failed',
                          ),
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
                            <strong>
                                {t(
                                    'filament-actions::approval.requested_changes',
                                )}
                            </strong>
                            {fields?.map(
                                ({ name, label, original, suggested }) => (
                                    <div key={name}>
                                        <bdi>{label}</bdi>:{' '}
                                        <bdi>{display(original, t)}</bdi>{' '}
                                        <span aria-hidden="true">→</span>
                                        <span className="fi-sr-only">
                                            {t('filament-actions::approval.to')}
                                        </span>{' '}
                                        <bdi>{display(suggested, t)}</bdi>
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
        const [name, color] = decisions[decision]
        const label = t(`filament-actions::approval.actions.${name}.label`)
        return (
            <Confirmation
                heading={t(
                    `filament-actions::approval.actions.${name}.modal.heading`,
                )}
                description={t(
                    data.agent
                        ? 'filament-actions::approval.decision_description_agent'
                        : 'filament-actions::approval.decision_description',
                    { action: title, requester },
                )}
                confirmLabel={label}
                cancelLabel={t('filament-actions::modal.actions.cancel.label')}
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
            aria-label={t('filament-actions::approval.entry_label', {
                action: title,
                date: new Date(entry.occurredAt).toLocaleString(),
            })}
        >
            <header>
                <strong>{title}</strong>
                {(!data.superseded || data.status !== 'pending') && (
                    <Badge color={color}>{label}</Badge>
                )}
                {data.outcome === 'failure' && (
                    <Badge color="danger">
                        {t('filament-actions::approval.run_failed')}
                    </Badge>
                )}
                {data.superseded && (
                    <Badge>{t('filament-actions::approval.superseded')}</Badge>
                )}
                {recovery?.link}
            </header>
            <p>
                {withDetails(
                    t(
                        data.agent
                            ? 'filament-actions::approval.requested_by_agent'
                            : 'filament-actions::approval.requested_by',
                    ),
                    { requester },
                )}
            </p>
            {(fields ?? data.input).length > 0 && (
                <dl>
                    {data.input.map(({ name, label, value }) => (
                        <div key={name}>
                            <dt>{label}</dt>
                            <dd>
                                <bdi>{display(value, t)}</bdi>
                            </dd>
                        </div>
                    ))}
                    {fields?.map((field) => {
                        const original = display(field.original, t)
                        const before = pending
                            ? display(field.current, t)
                            : original
                        const requested = display(field.suggested, t)
                        const after =
                            field.reviewed === undefined
                                ? requested
                                : display(field.reviewed, t)

                        return (
                            <div key={field.name}>
                                <dt>{field.label}</dt>
                                <dd>
                                    <bdi>{before}</bdi>
                                    <span aria-hidden="true">→</span>
                                    <span className="fi-sr-only">
                                        {t('filament-actions::approval.to')}
                                    </span>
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
                                            {withDetails(
                                                t(
                                                    'filament-actions::approval.originally_requested',
                                                ),
                                                { value: requested },
                                            )}
                                        </span>
                                    </dd>
                                )}
                                {before !== original && (
                                    <dd>
                                        <Badge color="warning">
                                            {t(
                                                'filament-actions::approval.changed',
                                            )}
                                        </Badge>
                                        <span>
                                            {withDetails(
                                                t(
                                                    'filament-actions::approval.original_value',
                                                ),
                                                { value: original },
                                            )}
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
                    {t('filament-actions::approval.hidden_fields', {
                        count: hiddenFields,
                    })}
                </p>
            )}
            {data.decidedAt && (
                <p>
                    {withDetails(
                        t('filament-actions::approval.decision'),
                        {
                            label,
                            reviewer:
                                data.reviewer ??
                                t('filament-actions::approval.former_user'),
                            date: new Date(data.decidedAt).toLocaleString(
                                undefined,
                                {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                },
                            ),
                        },
                        data.decidedAt,
                    )}
                </p>
            )}
            {data.explanation && (
                <blockquote>
                    <bdi>{data.explanation}</bdi>
                </blockquote>
            )}
            {data.outcome && <p>{t(outcomes[data.outcome])}</p>}
            {recovery &&
                !data.superseded &&
                data.status === 'changesRequested' && (
                    <p>
                        {t(
                            'filament-schemas::components.history.recovery.approval.request_again',
                        )}
                    </p>
                )}
            {data.canRun && (
                <p>
                    {recovery
                        ? t(
                              'filament-schemas::components.history.recovery.approval.replacement_warning',
                          )
                        : t('filament-actions::approval.replacement_warning')}
                </p>
            )}
            {(data.canDecide || data.canApply || recoveryAction) && (
                <div className="fi-sc-approval-entry-actions">
                    {recoveryAction}
                    {!recovery && data.canApply && (
                        <Button size="sm" disabled={disabled} onClick={review}>
                            {t(
                                'filament-actions::approval.actions.review.label',
                            )}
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
                            t('filament-actions::modal.confirmation')
                        }
                        confirmLabel={
                            confirmation?.submitActionLabel ?? data.action
                        }
                        cancelLabel={
                            confirmation?.cancelActionLabel ??
                            t('filament-actions::modal.actions.cancel.label')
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
