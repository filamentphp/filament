import { Textarea } from '@ui-sdk/react/textarea'
import { useEffect, useId, useRef, useState } from 'react'

import type { DiscussionMessage, DiscussionProps } from '../core/contract'
import { Button } from './button'
import { useClipboard } from './clipboard'
import { useComponentMethod } from './component-methods'
import { focusFragment } from './follow-fragment'
import { InputWrapper } from './input-wrapper'
import { isMethodResponse, MethodError, unconfirmed } from './method-error'
import { closeNotification, sendNotification } from './notification-queue'
import { Select } from './select'
import type { TimelineEntryProps, TimelineSourceProps } from './timeline-source'

interface Mention {
    key: string
    name: string
}

const messageLink = {
    className: 'fi-btn-link',
    variant: 'outlined',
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

function needsRefresh(error: unknown) {
    return (
        error instanceof MethodError &&
        (error.redirected ||
            [401, 403, 404, 409, 410, 419].includes(error.status))
    )
}

function useDiscussionWrite({
    component,
    disabled,
    sourceKey,
    props,
    refresh,
}: TimelineSourceProps) {
    const methods = useComponentMethod(component)
    const [busy, setBusy] = useState(false)

    async function write(
        method: string,
        values: Record<string, unknown>,
        saved?: () => void,
    ) {
        // One popup per source, so a retry replaces or clears the previous failure.
        const id = `discussion-${component}-${sourceKey}`
        const fail = (title: string) =>
            sendNotification({ id, title, status: 'danger' })
        setBusy(true)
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
                fail('Check the discussion before trying again.')
                return
            }

            shouldRefresh = method === 'post' || method === 'resolve'
            saved?.()
        } catch (error) {
            if (error instanceof MethodError && error.status === 422) {
                fail('Check your message and any mentions, then try again.')
                return
            }
            fail(
                unconfirmed(error)
                    ? 'Could not confirm the change. Check the discussion before trying again.'
                    : 'Could not save the change. Check your access and try again.',
            )
            shouldRefresh = needsRefresh(error)
        } finally {
            if (shouldRefresh) await refresh()
            setBusy(false)
        }
    }

    return {
        disabled: disabled || busy,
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
    const methods = useComponentMethod(source.component)
    const { disabled, write } = useDiscussionWrite(source)
    const [body, setBody] = useState('')
    const [mentioning, setMentioning] = useState(false)
    const [selected, setSelected] = useState<string[]>([])
    const searches = useRef(new Map<string, string>())
    const name = useId()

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
        return write('post', { body, replyTo, mentions }, () => {
            setBody('')
            setSelected([])
            setMentioning(false)
            searches.current.clear()
            close?.()
        })
    }

    return (
        <div className="fi-discussion-composer">
            <InputWrapper>
                <Textarea
                    className="fi-input"
                    rows={3}
                    maxLength={5000}
                    value={body}
                    onValueChange={setBody}
                    disabled={disabled}
                    aria-label={replyTo ? 'Reply' : 'Message'}
                    placeholder={
                        replyTo ? 'Write a reply…' : 'Write a message…'
                    }
                />
            </InputWrapper>
            {mentioning && source.props.mentionable && (
                <Select
                    name={name}
                    label="Mention people"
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
                    placeholder="Search by name"
                />
            )}
            <div className="fi-discussion-actions">
                {source.props.mentionable && !mentioning && (
                    <Button
                        type="button"
                        color="gray"
                        size="sm"
                        disabled={disabled}
                        onClick={() => setMentioning(true)}
                    >
                        @ Mention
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
                        Cancel
                    </Button>
                )}
                <Button
                    className="fi-discussion-submit"
                    type="button"
                    disabled={disabled || !body.trim()}
                    onClick={submit}
                >
                    {replyTo ? 'Post reply' : 'Post message'}
                </Button>
            </div>
        </div>
    )
}

export function DiscussionControls(source: TimelineSourceProps) {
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
            aria-label={label ?? 'Discussion'}
        >
            <div className="fi-discussion-actions">
                {label && <strong>{label}</strong>}
                {props.resolved && <span className="fi-badge">Resolved</span>}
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
                    {following ? 'Unfollow' : 'Follow'}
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
                        {props.resolved ? 'Reopen' : 'Resolve'}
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
                    {data.author ?? 'Former participant'}
                </span>
                {discussionLabel(source.sourceKey)}
                {unread && <span className="fi-badge">Unread</span>}
                {data.replyTo && (
                    <Button
                        {...messageLink}
                        render={<a href={link(data.replyTo)} />}
                    >
                        In reply to an earlier message
                    </Button>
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
                    <Button
                        {...messageLink}
                        disabled={disabled}
                        onClick={() => setReplying(true)}
                    >
                        Reply
                    </Button>
                )}
                <Button
                    {...messageLink}
                    disabled={clipboard.pending}
                    onClick={() => clipboard.copy(link(id))}
                >
                    Copy link
                </Button>
                {unread && (
                    <Button
                        {...messageLink}
                        disabled={disabled}
                        onClick={() =>
                            write('markRead', { ids: [id] }, () =>
                                setMarkedRead(true),
                            )
                        }
                    >
                        Mark as read
                    </Button>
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
