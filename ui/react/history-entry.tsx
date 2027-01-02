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
import { recoveryValue, reviewChoice, ReviewChoices } from './review-choices'
import { Schema } from './schema'
import type { TimelineEntryProps } from './timeline-source'
import { useTranslations, type Translate } from './translations'

function actor(value: FormValue, t: Translate) {
    if (!value || typeof value !== 'object' || Array.isArray(value))
        return t('filament-schemas::components.history.actor.unknown')
    const name = value.name
    if (typeof name !== 'string')
        return t('filament-schemas::components.history.actor.unknown')
    if (value.kind === 'user') {
        const guard = value.guard
        return typeof guard === 'string' && guard !== 'web'
            ? t('filament-schemas::components.history.actor.guarded_user', {
                  name,
                  guard,
              })
            : t('filament-schemas::components.history.actor.user', { name })
    }
    return value.kind === 'agent'
        ? t('filament-schemas::components.history.actor.agent', { name })
        : t('filament-schemas::components.history.actor.process', { name })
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
    const t = useTranslations()

    function format(value?: FormValue) {
        if (value === undefined)
            return (
                <em>
                    {t(
                        'filament-schemas::components.timeline.values.unavailable',
                    )}
                </em>
            )
        if (recovery) return recoveryValue(value, t)
        if (value === null)
            return (
                <em>
                    {t('filament-schemas::components.timeline.values.not_set')}
                </em>
            )
        if (value === '')
            return (
                <em>
                    {t('filament-schemas::components.timeline.values.blank')}
                </em>
            )
        return typeof value === 'string' ? value : JSON.stringify(value)
    }

    return (
        <div>
            <dt>{label}</dt>
            <dd>
                {before === undefined && after === undefined ? (
                    <em>{t('filament-schemas::components.history.hidden')}</em>
                ) : (
                    <>
                        <span>
                            <span className="fi-sr-only">
                                {reversal
                                    ? t(
                                          'filament-schemas::components.history.recovery.preview.current',
                                      )
                                    : t(
                                          'filament-schemas::components.history.before',
                                      )}{' '}
                            </span>
                            <bdi>{format(before)}</bdi>
                        </span>
                        <span aria-hidden="true">→</span>
                        <span>
                            <span className="fi-sr-only">
                                {reversal
                                    ? t(
                                          'filament-schemas::components.history.recovery.preview.previous',
                                      )
                                    : t(
                                          'filament-schemas::components.history.after',
                                      )}{' '}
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

const approvalActions = {
    request: {
        submit: 'filament-actions::approval.actions.request.label',
        description:
            'filament-schemas::components.history.recovery.approval.request',
    },
    run: {
        submit: 'filament-schemas::components.history.recovery.actions.run',
        description:
            'filament-schemas::components.history.recovery.approval.run',
    },
    apply: {
        submit: 'filament-actions::approval.modal.actions.apply.label',
        description:
            'filament-schemas::components.history.recovery.approval.apply',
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
    const t = useTranslations()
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
            hint: t(
                'filament-schemas::components.history.recovery.preview.conflict',
            ),
            disabled: busy,
            options: [
                {
                    value: 'saved',
                    label: t(
                        'filament-schemas::components.history.recovery.actions.keep',
                    ),
                },
                {
                    value: 'previous',
                    label: t(
                        'filament-schemas::components.history.recovery.actions.previous',
                    ),
                },
            ],
            descriptions: {
                saved: recoveryValue(current, t),
                previous: recoveryValue(previous, t),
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

    const staleApproval = t(
        'filament-schemas::components.history.recovery.notifications.stale_approval',
    )

    async function load() {
        closeNotification(notification)
        const controller = new AbortController()
        request.current = controller
        setPreview(undefined)
        setChanged(false)
        setChoices({})
        setExplanation('')
        const loadFailed = t(
            'filament-schemas::components.history.recovery.notifications.load_failed',
        )
        try {
            const result = await methods.call<HistoryRecoveryPreview>(
                `${sourceKey}:previewRecovery`,
                target,
                controller.signal,
            )
            if (controller.signal.aborted) return
            if (!isPreview(result, mode)) return fail(loadFailed)
            setPreview(result)
        } catch (error) {
            if (!controller.signal.aborted)
                fail(requiresNewApproval(error) ? staleApproval : loadFailed)
        }
    }

    async function confirm() {
        if (!preview || blocked) return
        setSaving(true)
        // A pending edit in an enclosing form can fail validation after the reversal commits.
        const invalid = t(
            'filament-schemas::components.history.recovery.notifications.invalid',
        )
        const unavailable = t(
            'filament-schemas::components.history.recovery.notifications.unavailable',
        )
        try {
            const response = await methods.write(`${sourceKey}:recover`, {
                ...target,
                token: preview.token,
                restore,
                ...(mode === 'apply' && { explanation }),
            })
            const { result } = response
            if (!isMethodResponse(response) || response.outcome) {
                fail(unknownOutcome(t).message)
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
                                ? t(
                                      'filament-schemas::components.history.recovery.notifications.restored',
                                  )
                                : t(
                                      'filament-schemas::components.history.recovery.notifications.requested',
                                  ),
                    })
                await refresh()
            } else fail(unknownOutcome(t).message)
        } catch (error) {
            if (requiresNewApproval(error)) return fail(staleApproval)
            fail(
                error instanceof MethodError && error.status === 422
                    ? invalid
                    : error instanceof MethodError &&
                        !error.staleAssets &&
                        [401, 403, 404, 409, 410, 419].includes(error.status)
                      ? unavailable
                      : unknownOutcome(t).message,
            )
        } finally {
            setSaving(false)
        }
    }

    const trigger =
        mode === 'apply'
            ? t('filament-actions::approval.actions.review.label')
            : mode === 'run'
              ? t(approvalActions.run.submit)
              : t(
                    'filament-schemas::components.history.recovery.actions.restore.label',
                )
    const action = preview?.approval && approvalActions[preview.approval]
    const description = conflicts.length
        ? [
              action && t(action.description),
              t('filament-schemas::components.history.recovery.preview.choose'),
          ]
              .filter(Boolean)
              .join(' ')
        : t(
              action?.description ??
                  'filament-schemas::components.history.recovery.preview.description',
          )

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
                        {t(
                            'filament-schemas::components.history.recovery.preview.changed',
                        )}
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
                            ? t(
                                  'filament-schemas::components.history.recovery.preview.empty',
                              )
                            : t(
                                  'filament-schemas::components.history.recovery.preview.loading',
                              )}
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
                        {t(
                            'filament-schemas::components.history.recovery.preview.kept_all',
                        )}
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
                        {t(
                            action?.submit ??
                                'filament-schemas::components.history.recovery.actions.restore.submit',
                        )}
                    </Button>
                )}
                <DialogClose disabled={saving} render={<Button color="gray" />}>
                    {t('filament-actions::modal.actions.cancel.label')}
                </DialogClose>
            </div>
        </Modal>
    )
}

export function HistoryEntry(context: TimelineEntryProps) {
    const t = useTranslations()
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
            {t(
                'filament-schemas::components.history.recovery.actions.original',
            )}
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
                <strong>{actor(performedBy, t)}</strong>
                {typeof source === 'string' && (
                    <Badge color="gray">
                        {['model', 'panel', 'approval', 'recovery'].includes(
                            source,
                        )
                            ? t(
                                  `filament-schemas::components.history.source.${source}`,
                              )
                            : source}
                    </Badge>
                )}
                {typeof group === 'string' &&
                    (source === 'recovery' ? (
                        original(group)
                    ) : (
                        <Badge>
                            {t('filament-schemas::components.history.group', {
                                group,
                            })}
                        </Badge>
                    ))}
            </div>
            {requestedBy != null && (
                <p>
                    {t('filament-schemas::components.history.requested_by', {
                        actor: actor(requestedBy, t),
                    })}
                </p>
            )}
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
