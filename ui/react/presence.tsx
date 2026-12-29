import {
    createContext,
    type Dispatch,
    type ReactNode,
    type SetStateAction,
    useContext,
    useEffect,
    useId,
    useState,
} from 'react'

import type { RealtimeSubscription } from '../core/contract'
import { callMethod, MethodsUrlContext } from './call-method'
import { useFieldState } from './form'
import { closeNotification, sendNotification } from './notification-queue'
import { denied, listen } from './realtime'
import { MethodTransportContext } from './surface-context'
import { useTranslations } from './translations'

interface Participant {
    name: string
    fields: { form: string; path: string }[]
}

type Participants = Map<string, Participant[]>
// Presence components share one connection, so they share one popup.
const offlineComponents = new Set<string>()
const Scope = createContext<{ id: string; url: string | null } | null>(null)
const People = createContext<Participants>(new Map())
const Publish = createContext<Dispatch<SetStateAction<Participants>> | null>(
    null,
)

export function PresenceScope({ children }: { children: ReactNode }) {
    const [people, publish] = useState<Participants>(() => new Map())
    const id = useId()
    const url = useContext(MethodsUrlContext)
    if (useContext(Scope)) return children
    return (
        <Scope.Provider value={{ id, url }}>
            <Publish.Provider value={publish}>
                <People.Provider value={people}>{children}</People.Provider>
            </Publish.Provider>
        </Scope.Provider>
    )
}

export function useFieldPresence(path?: string) {
    const t = useTranslations()
    const scope = useContext(Scope)
    const form = useFieldState()?.componentKey
    const people = useContext(People)
    if (useContext(MethodTransportContext))
        return { attributes: {}, indicator: null }
    const names: string[] = []
    for (const participants of people.values()) {
        for (const person of participants) {
            if (
                person.fields.some(
                    (field) => field.form === form && field.path === path,
                )
            )
                names.push(person.name)
        }
    }
    return {
        attributes: {
            'data-fi-presence': scope?.id,
            'data-fi-form': form,
            'data-fi-path': path,
        },
        indicator: names.length ? (
            <span className="fi-presence-focus">
                {names.join(', ')}
                <span className="fi-sr-only">
                    {' '}
                    {t('filament-schemas::components.presence.focused', {
                        count: names.length,
                    })}
                </span>
            </span>
        ) : null,
    }
}

function tabId() {
    return Array.from(crypto.getRandomValues(new Uint8Array(18)), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('')
}

export function Presence({
    componentKey,
    subscription,
}: {
    componentKey: string
    subscription?: RealtimeSubscription
}) {
    const t = useTranslations()
    const form = useFieldState()?.componentKey
    const { id: root, url = null } = useContext(Scope) ?? {}
    const publish = useContext(Publish)
    const surface = useContext(MethodTransportContext)
    const { channel, scope } = (!surface && subscription) || {}
    const people = useContext(People).get(scope ?? '')
    const [offline, setOffline] = useState(false)
    const instance = useId()

    useEffect(() => {
        if (!offline) return
        offlineComponents.add(instance)
        sendNotification({
            id: 'filament.presence',
            title: t('filament-schemas::components.presence.unavailable'),
            status: 'warning',
            persistent: true,
        })
        return () => {
            offlineComponents.delete(instance)
            if (!offlineComponents.size) closeNotification('filament.presence')
        }
    }, [offline, instance, t])

    useEffect(() => {
        if (!channel || !scope || !publish || !url) return
        const controller = new AbortController()
        const { signal } = controller
        let tab = tabId()
        let pending = false
        let dirty = false
        let connected = false
        let suspended = false
        let generation = 0

        const update = (next?: Participant[]) => {
            publish((previous) => {
                if (
                    JSON.stringify(previous.get(scope)) === JSON.stringify(next)
                )
                    return previous
                const copy = new Map(previous)
                if (next) copy.set(scope, next)
                else copy.delete(scope)
                return copy
            })
        }

        async function request<Result>(
            parameters: Record<string, unknown>,
            abort?: AbortSignal,
        ) {
            const response = await callMethod<Result>(
                url,
                {
                    component: componentKey,
                    form,
                    method: 'filament:presence',
                    arguments: { scope, tab, ...parameters },
                    state: {},
                },
                abort,
                'manual',
                { keepalive: parameters.leave === true },
            )
            return response.result
        }

        function unavailable() {
            cleanup()
            setOffline(false)
        }

        function disconnect() {
            generation++
            update()
            setOffline(true)
        }

        async function refresh() {
            if (!connected || suspended || signal.aborted || !navigator.onLine)
                return
            if (pending) {
                dirty = true
                return
            }
            pending = true
            const current = generation
            const field =
                document.activeElement?.closest<HTMLElement>(
                    '[data-fi-presence]',
                )?.dataset
            const focus =
                field &&
                field.fiPresence === root &&
                field.fiForm &&
                field.fiPath
                    ? { form: field.fiForm, path: field.fiPath }
                    : null
            try {
                const result = await request<Participant[]>(
                    { focus },
                    AbortSignal.any([signal, AbortSignal.timeout(5000)]),
                )
                if (!signal.aborted && current === generation) {
                    update(result)
                    setOffline(false)
                }
            } catch (error) {
                if (!signal.aborted) {
                    if (denied(error)) unavailable()
                    else disconnect()
                }
            } finally {
                pending = false
                if (dirty) {
                    dirty = false
                    void refresh()
                }
            }
        }

        function leave() {
            if (!signal.aborted) void request({ leave: true }).catch(() => {})
        }

        let timer: number
        function changed() {
            clearTimeout(timer)
            timer = window.setTimeout(refresh, 50)
        }
        document.addEventListener('focusin', changed, { signal })
        document.addEventListener('focusout', changed, { signal })
        window.addEventListener('offline', disconnect, { signal })
        window.addEventListener('online', refresh, { signal })
        window.addEventListener(
            'pagehide',
            () => {
                suspended = true
                generation++
                update()
                leave()
            },
            { signal },
        )
        window.addEventListener(
            'pageshow',
            () => {
                if (!suspended) return
                tab = tabId()
                suspended = false
                void refresh()
            },
            { signal },
        )
        const unsubscribe = listen(
            channel,
            controller,
            {
                async authorize(socketId) {
                    try {
                        const result = await request<{ auth: string }>(
                            { socketId },
                            AbortSignal.any([
                                signal,
                                AbortSignal.timeout(5000),
                            ]),
                        )
                        return { result, sequence: 0 }
                    } catch (error) {
                        if (denied(error)) return { result: null, sequence: 0 }
                        throw error
                    }
                },
                unavailable,
            },
            refresh,
            () => {
                connected = true
            },
            () => {
                connected = false
                disconnect()
            },
            refresh,
            10000,
        )
        function cleanup() {
            if (signal.aborted) return
            clearTimeout(timer)
            unsubscribe()
            update()
        }
        return () => {
            leave()
            cleanup()
        }
    }, [channel, scope, root, componentKey, form, publish, url])

    if (!channel) return null
    return (
        <div className="fi-presence">
            {!!people?.length && (
                <div className="fi-presence-avatars" aria-hidden="true">
                    {people.slice(0, 4).map(({ name }, index) => (
                        <span className="fi-avatar" key={`${name}-${index}`}>
                            {name
                                .trim()
                                .split(/\s+/)
                                .slice(0, 2)
                                .map((word) => Array.from(word)[0])
                                .join('')
                                .toUpperCase()}
                        </span>
                    ))}
                </div>
            )}
            <span aria-live="polite">
                {people?.length
                    ? t('filament-schemas::components.presence.also_here', {
                          names: people.map((person) => person.name).join(', '),
                      })
                    : null}
            </span>
        </div>
    )
}
