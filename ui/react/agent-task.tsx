import { Checkbox } from '@ui-sdk/react/checkbox'
import { Switch, SwitchThumb } from '@ui-sdk/react/switch'
import { Textarea } from '@ui-sdk/react/textarea'
import { useId, useLayoutEffect, useRef, useState } from 'react'

import type { AgentProps, AgentTask } from '../core/contract'
import { Badge } from './badge'
import { Button } from './button'
import { CheckboxMark } from './checkbox'
import { useComponentColor } from './colors'
import { InputWrapper } from './input-wrapper'
import { trackColors } from './toggle'
import { useTranslations, withDetails } from './translations'

export interface Delegation {
    question: string
    choices: string[]
    actions: string[]
    audience?: string
}

export type TaskMethod =
    'answer' | 'assign' | 'confirm' | 'decline' | 'resume' | 'cancel'

export function TaskComposer({
    source,
    draft,
    change,
    submit,
    busy,
}: {
    source: NonNullable<AgentProps['source']>
    draft: Delegation
    change: (draft: Delegation) => void
    submit: (request: Delegation) => void
    busy: boolean
}) {
    const t = useTranslations()
    const id = useId()
    const composer = useRef<HTMLTextAreaElement>(null)
    const shareColor = useComponentColor(
        draft.audience ? 'primary' : null,
        trackColors,
    )
    useLayoutEffect(() => composer.current?.focus(), [])

    if (!source.tasks) return null
    const { audience, actions, excludesTools } = source.tasks
    const choices = source.choices.filter(
        ({ kind, changes }) =>
            ['page', 'record', 'selection'].includes(kind) ||
            (kind === 'tool' && !excludesTools && !changes),
    )
    const tooMany = draft.choices.length > 50 || draft.actions.length > 50
    const disabled = busy || tooMany || !draft.question.trim()

    function option(group: 'choices' | 'actions', key: string, label: string) {
        const selected = draft[group]
        return (
            <label key={`${group}:${key}`}>
                <Checkbox
                    className="fi-checkbox-input"
                    disabled={busy}
                    checked={selected.includes(key)}
                    onCheckedChange={(checked) =>
                        change({
                            ...draft,
                            [group]: checked
                                ? [...selected, key]
                                : selected.filter((item) => item !== key),
                        })
                    }
                >
                    <CheckboxMark />
                </Checkbox>
                <bdi>{label}</bdi>
            </label>
        )
    }

    return (
        <form
            className="fi-agent-task"
            onSubmit={(event) => {
                event.preventDefault()
                if (disabled) return
                submit({
                    question: draft.question,
                    audience: draft.audience,
                    choices: draft.audience
                        ? []
                        : draft.choices.filter((key) =>
                              choices.some((choice) => choice.key === key),
                          ),
                    actions: draft.audience
                        ? []
                        : draft.actions.filter((action) =>
                              actions.some(({ key }) => key === action),
                          ),
                })
            }}
        >
            <p>{t('filament-panels::agent.task.description')}</p>
            {audience && (
                <div className="fi-agent-turn">
                    <label className="fi-agent-share">
                        <Switch
                            ref={shareColor}
                            className={
                                draft.audience
                                    ? 'fi-toggle fi-toggle-on fi-color'
                                    : 'fi-toggle fi-toggle-off'
                            }
                            checked={!!draft.audience}
                            aria-describedby={
                                draft.question ? `${id}-clear` : undefined
                            }
                            disabled={busy || !!draft.question}
                            onCheckedChange={(shared) =>
                                change({
                                    ...draft,
                                    choices: [],
                                    actions: [],
                                    audience: shared ? audience.key : undefined,
                                })
                            }
                        >
                            <SwitchThumb className="fi-toggle-thumb" />
                        </Switch>
                        <bdi>
                            {withDetails(
                                t('filament-panels::agent.task.share_with'),
                                { names: audience.names.join(', ') },
                            )}
                        </bdi>
                    </label>
                    {draft.question && (
                        <p id={`${id}-clear`} className="fi-agent-hint">
                            {t('filament-panels::agent.sharing.clear')}
                        </p>
                    )}
                    {draft.audience && (
                        <p>{t('filament-panels::agent.task.warning')}</p>
                    )}
                </div>
            )}
            <div className="fi-agent-composer">
                <label htmlFor={id}>
                    {t('filament-panels::agent.task.request')}
                </label>
                <InputWrapper>
                    <Textarea
                        ref={composer}
                        id={id}
                        className="fi-input"
                        dir={draft.question ? 'auto' : undefined}
                        rows={3}
                        maxLength={8000}
                        placeholder={t(
                            'filament-panels::agent.task.placeholder',
                        )}
                        readOnly={busy}
                        value={draft.question}
                        onValueChange={(question) =>
                            change({ ...draft, question })
                        }
                    />
                </InputWrapper>
            </div>
            {!draft.audience && (choices.length > 0 || actions.length > 0) && (
                <div className="fi-agent-context">
                    {choices.length > 0 && (
                        <p className="fi-agent-hint">
                            {t('filament-panels::agent.access.heading')}
                        </p>
                    )}
                    {choices.map(({ key, kind, label }) =>
                        option(
                            'choices',
                            key,
                            `${t(`filament-panels::agent.access.${kind}`)}: ${label}`,
                        ),
                    )}
                    {actions.length > 0 && (
                        <p className="fi-agent-hint">
                            {t('filament-panels::agent.task.actions')}
                        </p>
                    )}
                    {actions.map(({ key, label }) =>
                        option('actions', key, label),
                    )}
                </div>
            )}
            {tooMany && (
                <p role="alert">
                    {t('filament-panels::agent.access.limit', { limit: 50 })}
                </p>
            )}
            <div className="fi-agent-actions">
                {busy && (
                    <p role="status">
                        {t('filament-panels::agent.task.starting')}
                    </p>
                )}
                <Button type="submit" disabled={disabled}>
                    {t('filament-panels::agent.task.start')}
                </Button>
            </div>
        </form>
    )
}

export const taskColors: Record<AgentTask['status'], string> = {
    queued: 'gray',
    running: 'info',
    waiting: 'warning',
    confirming: 'warning',
    review: 'warning',
    cancelling: 'gray',
    stopped: 'gray',
    completed: 'success',
    failed: 'danger',
}

const outcomes = new Map([
    ['success', 'filament-actions::approval.outcomes.success'],
    ['partialSuccess', 'filament-actions::approval.outcomes.partial_success'],
    ['halt', 'filament-actions::approval.outcomes.halt'],
    ['cancel', 'filament-actions::approval.outcomes.cancel'],
    ['accepted', 'filament-panels::agent.task.outcomes.accepted'],
    ['failure', 'filament-panels::agent.task.outcomes.failure'],
    ['unknown', 'filament-panels::agent.task.outcomes.unknown'],
])

export function TaskView({
    task,
    audience,
    readOnly,
    busy,
    update,
}: {
    task: AgentTask
    audience?: string[]
    readOnly?: boolean
    busy: boolean
    update: (method: TaskMethod, data?: Record<string, string>) => void
}) {
    const t = useTranslations()
    const [answer, setAnswer] = useState('')
    const progress = useRef<HTMLSpanElement>(null)
    useLayoutEffect(() => progress.current?.focus(), [])
    const { status, confirmation } = task
    const canCancel =
        !readOnly &&
        !['cancelling', 'stopped', 'completed', 'failed'].includes(status)

    return (
        <div className="fi-agent-task">
            <div className="fi-agent-turn">
                <div className="fi-agent-actions">
                    <Badge
                        ref={progress}
                        tabIndex={-1}
                        role="status"
                        color={taskColors[status]}
                    >
                        {t(`filament-panels::agent.task.status.${status}`)}
                    </Badge>
                </div>
                {status === 'cancelling' && (
                    <p>{t('filament-panels::agent.task.cancelling')}</p>
                )}
                <p className="fi-agent-hint" dir="auto">
                    {withDetails(
                        t('filament-panels::agent.task.requested_by'),
                        {
                            name: task.requester,
                        },
                    )}
                </p>
                {audience && (
                    <p dir="auto">
                        {withDetails(
                            t('filament-panels::agent.task.shared_with'),
                            {
                                names: audience.join(', '),
                            },
                        )}
                    </p>
                )}
                <p dir="auto">{task.request}</p>
            </div>
            {task.questions.map(({ question, answer, answeredBy }, index) => (
                <div key={`${index}:${question}`} className="fi-agent-turn">
                    <strong dir="auto">{question}</strong>
                    {answeredBy && (
                        <p className="fi-agent-hint" dir="auto">
                            {withDetails(
                                t('filament-panels::agent.task.answered_by'),
                                { name: answeredBy },
                            )}
                        </p>
                    )}
                    {answer && <p dir="auto">{answer}</p>}
                </div>
            ))}
            {status === 'waiting' && (
                <div className="fi-agent-turn">
                    {task.assignee && (
                        <p dir="auto">
                            {withDetails(
                                t('filament-panels::agent.task.assigned_to'),
                                { name: task.assignee },
                            )}
                        </p>
                    )}
                    {task.canAnswer && (
                        <form
                            className="fi-agent-composer"
                            onSubmit={(event) => {
                                event.preventDefault()
                                if (answer.trim() && !busy)
                                    update('answer', { answer })
                            }}
                        >
                            <InputWrapper>
                                <Textarea
                                    className="fi-input"
                                    rows={2}
                                    maxLength={8000}
                                    readOnly={busy}
                                    aria-label={t(
                                        'filament-panels::agent.task.answer',
                                    )}
                                    dir={answer ? 'auto' : undefined}
                                    value={answer}
                                    onValueChange={setAnswer}
                                />
                            </InputWrapper>
                            <div className="fi-agent-actions">
                                <Button
                                    type="submit"
                                    disabled={busy || !answer.trim()}
                                >
                                    {t(
                                        'filament-panels::agent.task.send_answer',
                                    )}
                                </Button>
                            </div>
                        </form>
                    )}
                    {!readOnly && !!task.assignees?.length && (
                        <div className="fi-agent-actions">
                            {task.assignees.map(({ key, name }) => (
                                <Button
                                    key={key}
                                    dir="auto"
                                    color="gray"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        update('assign', { assignee: key })
                                    }
                                >
                                    {withDetails(
                                        t('filament-panels::agent.task.assign'),
                                        { name },
                                    )}
                                </Button>
                            ))}
                        </div>
                    )}
                </div>
            )}
            {(status === 'confirming' || status === 'review') &&
                confirmation &&
                !readOnly &&
                !audience && (
                    <div className="fi-agent-review">
                        <strong dir="auto">
                            {withDetails(
                                t(
                                    status === 'review'
                                        ? 'filament-panels::agent.task.review_action'
                                        : confirmation.proposal
                                          ? 'filament-panels::agent.task.confirm_proposal'
                                          : 'filament-panels::agent.task.confirm_action',
                                ),
                                {
                                    action: confirmation.action,
                                    target: confirmation.target,
                                },
                            )}
                        </strong>
                        {confirmation.input.map(({ label, value }, index) => (
                            <p key={`${index}:${label}`}>
                                <bdi>{label}</bdi>: <bdi>{value}</bdi>
                            </p>
                        ))}
                        {status === 'confirming' && !confirmation.available && (
                            <p className="fi-agent-hint">
                                {t('filament-panels::agent.task.unavailable')}
                            </p>
                        )}
                        {status === 'confirming' && (
                            <div className="fi-agent-actions">
                                <Button
                                    color="gray"
                                    disabled={busy}
                                    onClick={() => update('decline')}
                                >
                                    {t('filament-panels::agent.task.decline')}
                                </Button>
                                {confirmation.available && (
                                    <Button
                                        disabled={busy}
                                        onClick={() => update('confirm')}
                                    >
                                        {t(
                                            confirmation.proposal
                                                ? 'filament-panels::agent.task.submit_for_review'
                                                : 'filament-panels::agent.task.confirm',
                                        )}
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                )}
            {status === 'review' && !readOnly && (
                <div className="fi-agent-actions">
                    <Button disabled={busy} onClick={() => update('resume')}>
                        {t('filament-panels::agent.task.resume')}
                    </Button>
                </div>
            )}
            {task.result && (
                <div className="fi-agent-turn">
                    <strong>{t('filament-panels::agent.task.result')}</strong>
                    <p dir="auto">{task.result}</p>
                </div>
            )}
            {task.operations.length > 0 && (
                <div className="fi-agent-review">
                    <strong>
                        {t('filament-panels::agent.task.operations')}
                    </strong>
                    {task.operations.map(({ action, outcome }, index) => (
                        <p key={`${index}:${action}`} dir="auto">
                            <bdi>{action}</bdi>:{' '}
                            {t(
                                outcomes.get(outcome) ??
                                    'filament-panels::agent.task.outcomes.unavailable',
                            )}
                        </p>
                    ))}
                    <p className="fi-agent-hint">
                        {t('filament-panels::agent.task.independent')}
                    </p>
                </div>
            )}
            {canCancel && (
                <div className="fi-agent-actions">
                    <Button
                        size="sm"
                        color="danger"
                        variant="outlined"
                        disabled={busy}
                        onClick={() => update('cancel')}
                    >
                        {t('filament-panels::agent.task.cancel')}
                    </Button>
                </div>
            )}
        </div>
    )
}
