import {
    SegmentedControl,
    SegmentedControlItem,
} from '@ui-sdk/react/segmented-control'
import { Textarea } from '@ui-sdk/react/textarea'
import { useEffect, useId, useRef, useState } from 'react'

import type { DiscussionMessage, DiscussionProps } from '../core/contract'
import { Link } from './action-trigger'
import { Button } from './button'
import { useClipboard } from './clipboard'
import { useComponentMethod } from './component-methods'
import { focusFragment } from './follow-fragment'
import { Icon } from './icon'
import { InputWrapper } from './input-wrapper'
import {
    isMethodResponse,
    MethodError,
    needsRefresh,
    unconfirmed,
} from './method-error'
import { closeNotification, sendNotification } from './notification-queue'
import { Select } from './select'
import type { TimelineEntryProps, TimelineSourceProps } from './timeline-source'
import { useTranslations } from './translations'
import { trackUnsavedInput } from './unsaved-changes'

interface Mention {
    key: string
    name: string
}

const messageLink = {
    color: 'gray',
    size: 'sm',
} as const

function discussionLabel(key: string) {
    if (key === 'discussion') return undefined

    return key
        .replace(/([a-z])([A-Z])/g, '$1 $2')
        .replace(/[-_]+/g, ' ')
        .replace(/\b[a-z]/g, (letter) => letter.toUpperCase())
}

function useDiscussionWrite({
    component,
    disabled,
    sourceKey,
    props,
    refresh,
}: TimelineSourceProps) {
    const t = useTranslations()
    const methods = useComponentMethod(component)
    const [pending, setPending] = useState<string>()

    async function write(
        method: string,
        values: Record<string, unknown>,
        saved?: () => void,
    ) {
        // One popup per source, so a retry replaces or clears the previous failure.
        const id = `discussion-${component}-${sourceKey}`
        const fail = (title: string) =>
            sendNotification({ id, title, status: 'danger' })
        setPending(method)
        closeNotification(id)

        let shouldRefresh = false
        try {
            const response = await methods.write(`${sourceKey}:${method}`, {
                scope: props.scope,
                ...values,
            })
            if (
                !isMethodResponse(response) ||
                response.outcome ||
                response.errors ||
                response.formErrors
            ) {
                fail(
                    t(
                        'filament-schemas::components.discussion.errors.check_discussion',
                    ),
                )
                return
            }

            shouldRefresh =
                method === 'post' ||
                method === 'askAgent' ||
                method === 'resolve'
            if (method === 'askAgent' && response.result !== true) {
                fail(
                    t(
                        'filament-schemas::components.discussion.errors.answer_failed',
                    ),
                )
            }
            saved?.()
        } catch (error) {
            if (error instanceof MethodError && error.status === 422) {
                fail(
                    t(
                        'filament-schemas::components.discussion.errors.check_message',
                    ),
                )
                return
            }
            fail(
                unconfirmed(error)
                    ? t(
                          'filament-schemas::components.discussion.errors.unconfirmed',
                      )
                    : t(
                          'filament-schemas::components.discussion.errors.save_failed',
                      ),
            )
            shouldRefresh = needsRefresh(error)
        } finally {
            if (shouldRefresh) await refresh()
            setPending(undefined)
        }
    }

    return {
        disabled: disabled || !!pending,
        pending,
        write,
    }
}

function Composer({
    source,
    replyTo,
    close,
}: {
    source: TimelineSourceProps
    replyTo?: string
    close?: () => void
}) {
    const t = useTranslations()
    const methods = useComponentMethod(source.component)
    const { disabled, pending, write } = useDiscussionWrite(source)
    const { agent } = source.props as DiscussionProps
    const [asking, setAsking] = useState(false)
    const [body, setBody] = useState('')
    const latestBody = useRef(body)
    latestBody.current = body
    useEffect(
        () => trackUnsavedInput(() => latestBody.current.trim() !== ''),
        [],
    )
    const [mentioning, setMentioning] = useState(false)
    const [selected, setSelected] = useState<string[]>([])
    const searches = useRef(new Map<string, string>())
    const name = useId()

    if (asking && !agent) setAsking(false)

    if (mentioning && !source.props.mentionable) {
        setMentioning(false)
        setSelected([])
    }

    // People are only suggested once the participant types part of a name.
    async function search(
        search: string | null,
        _page: number,
        signal: AbortSignal,
    ) {
        if (search === null) return []
        let users: Mention[]
        try {
            users = await methods.call<Mention[]>(
                `${source.sourceKey}:searchMentions`,
                { scope: source.props.scope, search },
                signal,
            )
        } catch (error) {
            if (!signal.aborted && needsRefresh(error)) await source.refresh()
            throw error
        }
        signal.throwIfAborted()
        return users.map(({ key, name }) => {
            searches.current.set(key, search)
            return { value: key, label: name }
        })
    }

    function submit() {
        const mentions = selected.map((key) => ({
            key,
            search: searches.current.get(key),
        }))
        return write(
            asking ? 'askAgent' : 'post',
            { body, replyTo, ...(asking ? { agent } : { mentions }) },
            () => {
                setAsking(false)
                setBody('')
                setSelected([])
                setMentioning(false)
                searches.current.clear()
                close?.()
            },
        )
    }

    return (
        <div className="fi-discussion-composer">
            {agent && (
                <div className="fi-discussion-actions">
                    <SegmentedControl
                        aria-label={t(
                            'filament-schemas::components.discussion.agent.address',
                        )}
                        className="fi-discussion-recipient"
                        value={asking ? 'agent' : 'colleagues'}
                        disabled={source.disabled}
                        onValueChange={(value) => setAsking(value === 'agent')}
                    >
                        <SegmentedControlItem value="colleagues">
                            {t(
                                'filament-schemas::components.discussion.agent.colleagues',
                            )}
                        </SegmentedControlItem>
                        <SegmentedControlItem value="agent">
                            <Icon
                                alias="panels::topbar.open-agent-button"
                                size="sm"
                            />
                            {t('filament-panels::agent.heading')}
                        </SegmentedControlItem>
                    </SegmentedControl>
                    <span className="fi-discussion-meta" aria-live="polite">
                        {pending === 'askAgent'
                            ? t('filament-panels::agent.waiting')
                            : asking &&
                              (replyTo
                                  ? t(
                                        'filament-schemas::components.discussion.agent.reply',
                                    )
                                  : t(
                                        'filament-schemas::components.discussion.agent.question',
                                    ))}
                    </span>
                </div>
            )}
            <InputWrapper>
                <Textarea
                    className="fi-input"
                    rows={3}
                    maxLength={5000}
                    value={body}
                    onValueChange={setBody}
                    disabled={disabled}
                    aria-label={
                        replyTo
                            ? t(
                                  'filament-schemas::components.discussion.reply.label',
                              )
                            : t(
                                  'filament-schemas::components.discussion.message.label',
                              )
                    }
                    placeholder={
                        asking
                            ? t('filament-panels::agent.placeholder')
                            : replyTo
                              ? t(
                                    'filament-schemas::components.discussion.reply.placeholder',
                                )
                              : t(
                                    'filament-schemas::components.discussion.message.placeholder',
                                )
                    }
                />
            </InputWrapper>
            {mentioning && source.props.mentionable && (
                <div hidden={asking}>
                    <Select
                        name={name}
                        label={t(
                            'filament-schemas::components.discussion.mentions.label',
                        )}
                        multiple
                        searchable
                        options={search}
                        searchDebounce={250}
                        maxItems={10}
                        value={selected}
                        onValueChange={(value) =>
                            setSelected(Array.isArray(value) ? value : [])
                        }
                        disabled={disabled}
                        placeholder={t(
                            'filament-schemas::components.discussion.mentions.placeholder',
                        )}
                    />
                </div>
            )}
            <div className="fi-discussion-actions">
                {!asking && source.props.mentionable && !mentioning && (
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={() => setMentioning(true)}
                    >
                        {t(
                            'filament-schemas::components.discussion.actions.mention.label',
                        )}
                    </Button>
                )}
                {close && (
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={close}
                    >
                        {t('filament-actions::modal.actions.cancel.label')}
                    </Button>
                )}
                <Button
                    className="fi-discussion-submit"
                    type="button"
                    disabled={disabled || !body.trim()}
                    onClick={submit}
                >
                    {asking
                        ? t('filament-panels::agent.open')
                        : replyTo
                          ? t(
                                'filament-schemas::components.discussion.actions.post_reply.label',
                            )
                          : t(
                                'filament-schemas::components.discussion.actions.post_message.label',
                            )}
                </Button>
            </div>
        </div>
    )
}

export function DiscussionControls(source: TimelineSourceProps) {
    const t = useTranslations()
    const props = source.props as DiscussionProps
    const { disabled, write } = useDiscussionWrite(source)
    const [following, setFollowing] = useState(props.following)
    const label = discussionLabel(source.sourceKey)
    const controls = useRef<HTMLDivElement>(null)

    useEffect(() => {
        function openDiscussion() {
            const hash = new URLSearchParams(window.location.hash.slice(1))
            if (
                hash.get('timeline') === source.component &&
                hash.get('source') === source.sourceKey &&
                !hash.has('entry')
            ) {
                void focusFragment(controls.current)
            }
        }
        openDiscussion()
        window.addEventListener('hashchange', openDiscussion)
        return () => window.removeEventListener('hashchange', openDiscussion)
    }, [source.component, source.sourceKey])

    return (
        <div
            ref={controls}
            tabIndex={-1}
            className="fi-discussion-composer"
            role="group"
            aria-label={
                label ?? t('filament-schemas::components.discussion.label')
            }
        >
            <div className="fi-discussion-actions">
                {label && <strong>{label}</strong>}
                {props.resolved && (
                    <span className="fi-badge">
                        {t('filament-schemas::components.discussion.resolved')}
                    </span>
                )}
                <Button
                    type="button"
                    color="gray"
                    size="sm"
                    disabled={disabled}
                    onClick={() =>
                        write('follow', { following: !following }, () =>
                            setFollowing(!following),
                        )
                    }
                >
                    {following
                        ? t(
                              'filament-schemas::components.discussion.actions.unfollow.label',
                          )
                        : t(
                              'filament-schemas::components.discussion.actions.follow.label',
                          )}
                </Button>
                {props.resolvable && (
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={() =>
                            write('resolve', { resolved: !props.resolved })
                        }
                    >
                        {props.resolved
                            ? t(
                                  'filament-schemas::components.discussion.actions.reopen.label',
                              )
                            : t(
                                  'filament-schemas::components.discussion.actions.resolve.label',
                              )}
                    </Button>
                )}
            </div>
            {!props.readOnly && !props.resolved && (
                <Composer key={props.scope} source={source} />
            )}
        </div>
    )
}

export function DiscussionEntry(source: TimelineEntryProps) {
    const t = useTranslations()
    const {
        entry: { id },
        entryUrl: link,
    } = source
    const props = source.props as DiscussionProps
    const data = source.entry.data as DiscussionMessage
    const { disabled, write } = useDiscussionWrite(source)
    const [replying, setReplying] = useState(false)
    const [markedRead, setMarkedRead] = useState(false)
    const unread = !data.read && !markedRead
    const clipboard = useClipboard()
    const canReply = props.replyable && !props.resolved && !props.readOnly

    return (
        <div className="fi-discussion-message">
            <div className="fi-discussion-meta">
                <span className="fi-discussion-author">
                    {data.agent ? (
                        <>
                            <Icon
                                alias="panels::topbar.open-agent-button"
                                size="sm"
                            />
                            {t('filament-panels::agent.heading')}
                        </>
                    ) : (
                        (data.author ??
                        t(
                            'filament-schemas::components.discussion.former_participant',
                        ))
                    )}
                </span>
                {discussionLabel(source.sourceKey)}
                {unread && (
                    <span className="fi-badge">
                        {t('filament-schemas::components.discussion.unread')}
                    </span>
                )}
                {data.replyTo && (
                    <Link {...messageLink} href={link(data.replyTo)}>
                        {t(
                            'filament-schemas::components.discussion.in_reply_to',
                        )}
                    </Link>
                )}
            </div>
            <p className="fi-discussion-message-body" dir="auto">
                {data.body}
            </p>
            {data.mentions.length > 0 && (
                <div className="fi-discussion-meta">
                    {data.mentions.map((name) => `@${name}`).join(', ')}
                </div>
            )}
            <div className="fi-discussion-actions">
                {canReply && !replying && (
                    <Link
                        {...messageLink}
                        disabled={disabled}
                        onClick={() => setReplying(true)}
                    >
                        {t(
                            'filament-schemas::components.discussion.actions.reply.label',
                        )}
                    </Link>
                )}
                <Link
                    {...messageLink}
                    disabled={clipboard.pending}
                    onClick={() => clipboard.copy(link(id))}
                >
                    {t(
                        'filament-schemas::components.discussion.actions.copy_link.label',
                    )}
                </Link>
                {unread && (
                    <Link
                        {...messageLink}
                        disabled={disabled}
                        onClick={() =>
                            write('markRead', { ids: [id] }, () =>
                                setMarkedRead(true),
                            )
                        }
                    >
                        {t(
                            'filament-schemas::components.discussion.actions.mark_as_read.label',
                        )}
                    </Link>
                )}
                <span className="fi-discussion-meta" aria-live="polite">
                    {clipboard.feedback}
                </span>
            </div>
            {canReply && replying && (
                <Composer
                    key={props.scope}
                    source={source}
                    replyTo={id}
                    close={() => setReplying(false)}
                />
            )}
        </div>
    )
}
