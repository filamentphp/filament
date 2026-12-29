import {
    builtInRenderers,
    openAction,
    registerComponents,
    Schema,
    type RadioFieldProps,
    type SchemaComponent,
    useComponentMethod,
    useField,
    useSurface,
    useWizard,
    type FormValue,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { type ReactNode, StrictMode, useState } from 'react'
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

function StepLink({ target }: { target: string }) {
    const { goToStep, getCurrentStepIndex } = useWizard()
    return (
        <button type="button" onClick={() => goToStep(target)}>
            Jump from {getCurrentStepIndex()}
        </button>
    )
}

function RepresentationField({ name }: { name: string }) {
    const field = useField({ name, live: null })
    return <output aria-label={name}>{JSON.stringify(field.value)}</output>
}

// A disabled fieldset blocks native controls but not a custom editor.
function EditableField({ name, label }: { name: string; label: string }) {
    const field = useField({ name, live: null })
    return (
        <div
            role="textbox"
            aria-label={label}
            contentEditable
            suppressContentEditableWarning
            onInput={(event) => field.setValue(event.currentTarget.textContent)}
        >
            {typeof field.value === 'string' ? field.value : ''}
        </div>
    )
}

function CustomValidationField({
    name,
    disabled,
}: {
    name: string
    disabled?: boolean
}) {
    const field = useField({ name, live: null })
    return (
        <input
            aria-label="Custom member name"
            aria-invalid={field.error ? true : undefined}
            disabled={disabled}
            value={typeof field.value === 'string' ? field.value : ''}
            onChange={(event) => field.setValue(event.target.value)}
        />
    )
}

function CustomAction({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)
    const [controller] = useState(() => new AbortController())
    const [status, setStatus] = useState('Ready')
    return (
        <>
            <button
                type="button"
                onClick={() => {
                    void write(
                        'action',
                        {},
                        { signal: controller.signal },
                    ).then(
                        (response) => setStatus(response.outcome ?? 'success'),
                        () => setStatus('cancelled'),
                    )
                }}
            >
                Place order
            </button>
            <button type="button" onClick={() => controller.abort()}>
                Stop waiting
            </button>
            <output aria-label="Order outcome">{status}</output>
        </>
    )
}

function ConditionalLayout({ children }: { children: ReactNode }) {
    const [shown, setShown] = useState(true)
    return (
        <>
            <button type="button" onClick={() => setShown(!shown)}>
                Toggle content
            </button>
            {shown && children}
        </>
    )
}

registerComponents({
    heading: ({ text }: { text: string }) => (
        <h2>
            <a href="#heading">{text}</a>
        </h2>
    ),
    radio: (props: RadioFieldProps, context) =>
        builtInRenderers.radio(
            {
                ...props,
                extraAttributes: {
                    ...props.extraAttributes,
                    'data-application-radio': true,
                },
            },
            context,
        ),
    'editable-field': (props: { name: string; label: string }) => (
        <EditableField {...props} />
    ),
    'custom-validation-field': (props: {
        name: string
        disabled?: boolean
    }) => <CustomValidationField {...props} />,
    'custom-action': (_props, { key }) => <CustomAction componentKey={key} />,
    'step-link': (props: { target: string }) => <StepLink {...props} />,
    conditional: (_props, { children }) => (
        <ConditionalLayout>{children}</ConditionalLayout>
    ),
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
        { key },
    ) => <SurfaceLauncher componentKey={key} {...props} />,
    'surface-writer': (props: { queued: boolean }, { key }) => (
        <SurfaceWriter componentKey={key} queued={props.queued} />
    ),
    tasks: (_props, { children }) => (
        <section aria-label="Tasks">{children}</section>
    ),
    task: (props: { done: boolean }, { children }) => (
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
