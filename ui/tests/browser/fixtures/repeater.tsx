import {
    openAction,
    registerComponents,
    Schema,
    type SchemaComponent,
    useComponentMethod,
    useField,
    useSurface,
    type FormValue,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { StrictMode, useState } from 'react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
        openAction: typeof openAction
    }
}

window.openAction = openAction

function SurfaceLauncher({
    componentKey,
    ownerKey,
    argumentFailure,
}: {
    componentKey: string
    ownerKey?: string
    argumentFailure?: 'clone' | 'collision'
}) {
    const surface = useSurface(ownerKey ?? componentKey)
    const [count, setCount] = useState(0)
    const [error, setError] = useState('')

    return (
        <>
            <button
                type="button"
                onClick={() => surface.open('modal', { source: 'custom' })}
            >
                Open custom surface
            </button>
            <button
                type="button"
                onClick={() => setCount((current) => current + 1)}
            >
                Increment launcher count
            </button>
            <output aria-label="Launcher count">{count}</output>
            {argumentFailure && (
                <>
                    <button
                        type="button"
                        onClick={() => {
                            try {
                                surface.open(
                                    'modal',
                                    argumentFailure === 'clone'
                                        ? { callback: () => {} }
                                        : { identity: 'configured twice' },
                                )
                            } catch (failure) {
                                setError(
                                    failure instanceof Error
                                        ? failure.message
                                        : String(failure),
                                )
                            }
                        }}
                    >
                        Open invalid surface
                    </button>
                    <output aria-label="Launcher error">{error}</output>
                </>
            )}
        </>
    )
}

function SurfaceWriter({
    componentKey,
    queued,
}: {
    componentKey: string
    queued: boolean
}) {
    const methods = useComponentMethod(componentKey)
    const [status, setStatus] = useState('Ready')

    return (
        <>
            <button
                type="button"
                onClick={() => {
                    setStatus('Writing')
                    const writes = [methods.write('first', {})]
                    if (queued) writes.push(methods.write('second', {}))
                    void Promise.all(writes).then(
                        () => setStatus('Finished'),
                        () => setStatus('Failed'),
                    )
                }}
            >
                Write descendant
            </button>
            <output aria-label="Descendant write status">{status}</output>
        </>
    )
}

function RepresentationField({ name }: { name: string }) {
    const field = useField({ name, live: null })
    return <output aria-label={name}>{JSON.stringify(field.value)}</output>
}

registerComponents({
    'representation-field': Object.assign(
        (props: { name: string; mode: string }) => (
            <RepresentationField {...props} />
        ),
        {
            convertValue: (
                previous: { mode: string },
                next: { mode: string },
                value: FormValue,
            ): FormValue =>
                previous.mode === next.mode
                    ? value
                    : `${next.mode}:${typeof value === 'string' ? value : JSON.stringify(value)}`,
        },
    ),
    'surface-launcher': (
        props: { ownerKey?: string; argumentFailure?: 'clone' | 'collision' },
        _children,
        _schema,
        key,
    ) => <SurfaceLauncher componentKey={key} {...props} />,
    'surface-writer': (props: { queued: boolean }, _children, _schema, key) => (
        <SurfaceWriter componentKey={key} queued={props.queued} />
    ),
    tasks: (_props, children) => (
        <section aria-label="Tasks">{children}</section>
    ),
    task: (props: { done: boolean }, children) => (
        <fieldset>
            <legend>{props.done ? 'Done' : 'Pending'}</legend>
            {children}
        </fieldset>
    ),
})

const example = (
    <MethodsUrlContext.Provider value="/">
        <button>Before repeater</button>
        <Schema schema={window.exampleSchema} />
    </MethodsUrlContext.Provider>
)
createRoot(document.getElementById('root')!).render(
    document.body.hasAttribute('data-strict') ? (
        <StrictMode>{example}</StrictMode>
    ) : (
        example
    ),
)
