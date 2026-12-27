import { DialogClose } from '@ui-sdk/react/dialog'
import { useEffect, useRef, useState } from 'react'

import type { FormValue, HistoryRecoveryPreview } from '../core/contract'
import { ownValue } from '../core/object'
import { ApprovalEntry, Explanation } from './approval-entry'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { hasValidationErrors } from './form-updates'
import { isMethodResponse, MethodError, unknownOutcome } from './method-error'
import { Modal } from './modal'
import { closeNotification, sendNotification } from './notification-queue'
import { reviewChoice, ReviewChoices, reviewValue } from './review-choices'
import { Schema } from './schema'
import type { TimelineEntryProps } from './timeline-source'

function actor(value: FormValue) {
    if (!value || typeof value !== 'object' || Array.isArray(value))
        return 'Unknown actor'
    const name = value.name
    if (typeof name !== 'string') return 'Unknown actor'
    if (value.kind === 'user') {
        const guard = value.guard
        return typeof guard === 'string' && guard !== 'web'
            ? `User #${name} (${guard})`
            : `User #${name}`
    }
    return `${value.kind === 'agent' ? 'Agent' : 'Process'}: ${name}`
}

function Comparison({
    label,
    before,
    after,
    reversal = false,
    recovery = reversal,
}: {
    label: string
    before?: FormValue
    after?: FormValue
    reversal?: boolean
    recovery?: boolean
}) {
    function format(value?: FormValue) {
        if (value === undefined) return <em>Unavailable</em>
        if (recovery) return reviewValue(value) ?? JSON.stringify(value)
        if (value === null) return <em>Not set</em>
        if (value === '') return <em>Blank</em>
        return typeof value === 'string' ? value : JSON.stringify(value)
    }

    return (
        <div>
            <dt>{label}</dt>
            <dd>
                {before === undefined && after === undefined ? (
                    <em>Changed · Values hidden</em>
                ) : (
                    <>
                        <span>
                            <span className="fi-sr-only">
                                {reversal ? 'Current: ' : 'Before: '}
                            </span>
                            <bdi>{format(before)}</bdi>
                        </span>
                        <span aria-hidden="true">→</span>
                        <span>
                            <span className="fi-sr-only">
                                {reversal ? 'Previous: ' : 'After: '}
                            </span>
                            <bdi>{format(after)}</bdi>
                        </span>
                    </>
                )}
            </dd>
        </div>
    )
}

function isPreview(
    value: unknown,
    mode?: 'run' | 'apply',
): value is HistoryRecoveryPreview {
    const preview = value as HistoryRecoveryPreview | null
    return (
        typeof preview?.token === 'string' &&
        (preview.approval === mode ||
            (!mode && preview.approval === 'request')) &&
        Array.isArray(preview.fields) &&
        preview.fields.every(
            (field) =>
                typeof field?.name === 'string' &&
                typeof field.label === 'string' &&
                typeof field.conflict === 'boolean' &&
                field.current !== undefined &&
                field.previous !== undefined,
        )
    )
}

const staleApproval =
    'This approval is no longer valid. Request approval again to restore these values.'

const approvalActions = {
    request: {
        submit: 'Request approval',
        description:
            'This sends a recovery request for review without changing the record.',
    },
    run: {
        submit: 'Restore approved values',
        description:
            'This restores exactly the values approved by the reviewer.',
    },
    apply: {
        submit: 'Approve and apply',
        description:
            'Approving this request restores the selected values immediately.',
    },
}

function Recovery({
    component,
    sourceKey,
    entry,
    props,
    disabled,
    refresh,
    recoveryOf,
}: TimelineEntryProps & { recoveryOf?: string }) {
    const methods = useComponentMethod(component)
    const request = useRef<AbortController | null>(null)
    const warning = useRef<HTMLSpanElement>(null)
    const [open, setOpen] = useState(false)
    const [saving, setSaving] = useState(false)
    const [preview, setPreview] = useState<HistoryRecoveryPreview>()
    const [changed, setChanged] = useState(false)
    const [choices, setChoices] = useState<Record<string, string>>({})
    const [explanation, setExplanation] = useState('')
    const mode =
        recoveryOf === undefined
            ? undefined
            : entry.data.canApply
              ? 'apply'
              : 'run'
    const target = {
        scope: props.scope,
        id: recoveryOf ?? entry.id,
        ...(mode && { approvalId: entry.id }),
    }
    const notification = `history-${component}-${sourceKey}-${entry.id}`
    const fields = preview?.fields ?? []
    const conflicts =
        mode === 'run' ? [] : fields.filter((field) => field.conflict)
    const comparisons =
        mode === 'run' ? fields : fields.filter((field) => !field.conflict)
    const restore = fields
        .filter(
            ({ name, conflict }) =>
                mode === 'run' ||
                !conflict ||
                ownValue(choices, name) === 'previous',
        )
        .map(({ name }) => name)
    const incomplete = conflicts.some(({ name }) => !ownValue(choices, name))
    const busy = disabled || saving
    const blocked = busy || incomplete || !restore.length
    const cards = conflicts.map(({ name, label, current, previous }) =>
        reviewChoice({
            name,
            label,
            hint: 'Changed since this entry',
            disabled: busy,
            options: [
                { value: 'saved', label: 'Keep saved value' },
                { value: 'previous', label: 'Restore previous value' },
            ],
            descriptions: {
                saved: reviewValue(current) ?? JSON.stringify(current),
                previous: reviewValue(previous) ?? JSON.stringify(previous),
            },
        }),
    )

    useEffect(() => () => request.current?.abort(), [])
    useEffect(() => warning.current?.focus(), [preview])

    function fail(title: string) {
        setOpen(false)
        setPreview(undefined)
        sendNotification({ id: notification, status: 'danger', title })
        void refresh()
    }

    function requiresNewApproval(error: unknown) {
        return (
            mode === 'run' &&
            error instanceof MethodError &&
            error.status === 409
        )
    }

    async function load() {
        closeNotification(notification)
        const controller = new AbortController()
        request.current = controller
        setPreview(undefined)
        setChanged(false)
        setChoices({})
        setExplanation('')
        try {
            const result = await methods.call<HistoryRecoveryPreview>(
                `${sourceKey}:previewRecovery`,
                target,
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (!isPreview(result, mode)) throw new Error('Incomplete preview')
            setPreview(result)
        } catch (error) {
            if (!controller.signal.aborted)
                fail(
                    requiresNewApproval(error)
                        ? staleApproval
                        : 'Could not load previous values. Check your access and try again.',
                )
        }
    }

    async function confirm() {
        if (!preview || blocked) return
        setSaving(true)
        // A pending edit in an enclosing form can fail validation after the reversal commits.
        const invalid =
            'Validation failed. Check the record history before trying again.'
        const unavailable =
            'These values are no longer available. Check your access and the latest changes.'
        try {
            const response = await methods.write(`${sourceKey}:recover`, {
                ...target,
                token: preview.token,
                restore,
                ...(mode === 'apply' && { explanation }),
            })
            const { result } = response
            if (!isMethodResponse(response) || response.outcome) {
                fail(unknownOutcome.message)
            } else if (response.conflict) {
                fail(unavailable)
            } else if (hasValidationErrors(response)) {
                fail(invalid)
            } else if (isPreview(result, mode)) {
                setChoices({})
                setExplanation('')
                setChanged(true)
                setPreview(result)
            } else if (
                result === null ||
                (typeof result === 'object' &&
                    'requested' in result &&
                    result.requested === true)
            ) {
                setOpen(false)
                if (!response.notifications?.length)
                    sendNotification({
                        id: notification,
                        status: 'success',
                        title:
                            result === null
                                ? 'Values restored'
                                : 'Recovery requested',
                    })
                await refresh()
            } else fail(unknownOutcome.message)
        } catch (error) {
            if (requiresNewApproval(error)) return fail(staleApproval)
            fail(
                error instanceof MethodError && error.status === 422
                    ? invalid
                    : error instanceof MethodError &&
                        [401, 403, 404, 409, 410, 419].includes(error.status)
                      ? unavailable
                      : unknownOutcome.message,
            )
        } finally {
            setSaving(false)
        }
    }

    const trigger =
        mode === 'apply'
            ? 'Review and apply'
            : mode === 'run'
              ? approvalActions.run.submit
              : 'Restore previous values'
    const action = preview?.approval && approvalActions[preview.approval]
    const description = conflicts.length
        ? [
              action?.description,
              'Choose which value to keep for each field that changed later.',
          ]
              .filter(Boolean)
              .join(' ')
        : (action?.description ??
          'The current values will be replaced with the previous values shown.')

    return (
        <Modal
            open={open}
            disabled={busy}
            onOpenChange={(next) => {
                if (saving || (disabled && next)) return false
                setOpen(next)
                if (next) void load()
                else request.current?.abort()
            }}
            trigger={
                <Button color={mode ? 'primary' : 'gray'} size="sm">
                    {trigger}
                </Button>
            }
            heading={trigger}
            description={fields.length ? description : null}
            width="3xl"
            closeButton={!saving}
            afterHeader={
                changed && (
                    <Badge
                        ref={warning}
                        role="alert"
                        color="warning"
                        tabIndex={-1}
                    >
                        Record changed. Review again.
                    </Badge>
                )
            }
        >
            <div
                className="fi-sc-history-review fi-fo-review-fields"
                key={preview?.token}
            >
                {!fields.length && (
                    <div role="status">
                        {preview
                            ? 'There is nothing to restore.'
                            : 'Loading previous values…'}
                    </div>
                )}
                {comparisons.length > 0 && (
                    <dl className="fi-sc-history-changes">
                        {comparisons.map(
                            ({ name, label, current, previous }) => (
                                <Comparison
                                    key={name}
                                    label={label}
                                    before={current}
                                    after={previous}
                                    reversal
                                />
                            ),
                        )}
                    </dl>
                )}
                {cards.length > 0 && (
                    <ReviewChoices
                        disabled={busy}
                        choices={choices}
                        choose={(name, choice) => {
                            if (choice === 'saved' || choice === 'previous')
                                setChoices({ ...choices, [name]: choice })
                        }}
                    >
                        <Schema layout={{ gap: 'none' }} schema={cards} />
                    </ReviewChoices>
                )}
                {fields.length > 0 && !incomplete && !restore.length && (
                    <div role="status">
                        You kept all saved values. There is nothing to restore.
                    </div>
                )}
                {mode === 'apply' && fields.length > 0 && (
                    <Explanation disabled={busy} onChange={setExplanation} />
                )}
            </div>
            <div className="fi-modal-footer">
                {preview && fields.length > 0 && (
                    // An agent may preview. Only a person confirms: the token checks freshness.
                    <Button
                        data-agent-hidden
                        disabled={blocked}
                        onClick={confirm}
                    >
                        {action?.submit ?? 'Restore values'}
                    </Button>
                )}
                <DialogClose disabled={saving} render={<Button color="gray" />}>
                    Cancel
                </DialogClose>
            </div>
        </Modal>
    )
}

export function HistoryEntry(context: TimelineEntryProps) {
    const { entry } = context
    const {
        recoveryOf,
        source,
        requestedBy,
        performedBy,
        group,
        reason,
        fields,
    } = entry.data
    const original = (id: string) => (
        <Button
            className="fi-btn-link"
            variant="outlined"
            size="sm"
            render={<a href={context.entryUrl(id)} />}
        >
            View original change
        </Button>
    )

    if (typeof recoveryOf === 'string')
        return (
            <ApprovalEntry
                {...context}
                recovery={{
                    link: original(recoveryOf),
                    action: <Recovery {...context} recoveryOf={recoveryOf} />,
                }}
            />
        )

    return (
        <div className="fi-sc-history-entry">
            <div>
                <strong>{actor(performedBy)}</strong>
                {typeof source === 'string' && (
                    <Badge color="gray">
                        {source === 'model'
                            ? 'Model change'
                            : source === 'panel'
                              ? 'Panel'
                              : source === 'recovery'
                                ? 'Restored'
                                : source}
                    </Badge>
                )}
                {typeof group === 'string' &&
                    (source === 'recovery' ? (
                        original(group)
                    ) : (
                        <Badge>Group: {group}</Badge>
                    ))}
            </div>
            {requestedBy != null && <p>Requested by {actor(requestedBy)}</p>}
            {typeof reason === 'string' && (
                <p>
                    <bdi>{reason}</bdi>
                </p>
            )}
            <dl className="fi-sc-history-changes">
                {Array.isArray(fields) &&
                    fields.map((field) => {
                        if (
                            !field ||
                            typeof field !== 'object' ||
                            Array.isArray(field) ||
                            typeof field.name !== 'string'
                        )
                            return null
                        return (
                            <Comparison
                                key={field.name}
                                label={field.name.replaceAll('_', ' ')}
                                before={field.before}
                                after={field.after}
                                recovery={
                                    source === 'recovery' ||
                                    entry.data.canRecover === true
                                }
                            />
                        )
                    })}
            </dl>
            {entry.data.canRecover === true && <Recovery {...context} />}
        </div>
    )
}
