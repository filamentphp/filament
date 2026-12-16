import { Form } from '@inertiajs/react'
import { useContext, useEffect, useLayoutEffect, useRef, useState } from 'react'

import type {
    AuthPage,
    FormValue,
    Panel,
    SchemaComponent,
} from '../../core/contract'
import { Button } from '../button'
import { DisclosureScope } from '../disclosure'
import {
    FormRendererContext,
    LocalFieldContext,
    revealInvalidFields,
    type SchemaFormProps,
} from '../form'
import { FormTargetsContext, useFormTarget } from '../form-targets'
import { withAttributes } from '../input-attributes'
import { Schema } from '../schema'
import { fieldNames, reconcileValues, shownValues } from '../schema-values'
import { SimpleLayout } from '../simple-layout'

type FieldErrors = Record<string, string | string[]>

interface AuthProps {
    panel: Panel
    authPage: AuthPage
    errors?: Record<string, string | string[] | FieldErrors>
}

// A named control can shadow the form's own DOM methods.
function formElements<T extends Element = Element>(
    form: HTMLFormElement,
    selector: string,
) {
    return Element.prototype.querySelectorAll.call(
        form,
        selector,
    ) as NodeListOf<T>
}

// Enter must not fall through to another action when the primary one is hidden.
function submitActionKey(
    schema: SchemaComponent[],
    target: string,
    enclosing?: string,
): string | undefined {
    for (const component of schema) {
        if (component.hidden) continue
        if (component.type === 'button') {
            const { submit } = component.props
            if (submit === target || (submit === true && enclosing === target))
                return component.key
        }
        if (component.schema) {
            const key = submitActionKey(
                component.schema,
                target,
                component.type === 'form' ? component.key : enclosing,
            )
            if (key) return key
        }
    }
}

function AuthForm({
    authPage: auth,
    errors,
    componentKey,
    state,
    schema,
    layout,
    extraAttributes,
    submitActionLabel,
}: SchemaFormProps & { authPage: AuthPage; errors: FieldErrors }) {
    const [values, setValues] = useState(state)
    const [summary, setSummary] = useState('')
    const status = useRef<HTMLParagraphElement>(null)
    const submitting = useRef(false)
    const passwordNames = useRef(new Set<string>())
    const { primarySubmitters } = useContext(FormTargetsContext)!
    useFormTarget(componentKey, status)

    // An expression may hide a password field between editing and submitting it.
    useLayoutEffect(() => {
        const form = status.current?.closest('form')
        if (!form) return
        for (const input of formElements<HTMLInputElement>(
            form,
            'input[type="password"][name], input[data-slot="password-input-control"][name]',
        )) {
            passwordNames.current.add(input.name)
        }
    }, [schema, values])

    // A field can be in the schema but absent from the current layout.
    useLayoutEffect(() => {
        const messages = new Set(Object.values(errors).flat())
        const form = status.current?.closest('form')
        if (messages.size && form) {
            for (const error of formElements(
                form,
                '.fi-fo-field-wrp-error-message',
            )) {
                messages.delete(error.textContent)
            }
        }
        setSummary([...messages].join(' '))
    }, [errors, schema, values])

    const names = fieldNames(schema)
    const update = (changes: Record<string, FormValue>) => {
        setValues(
            (current) =>
                reconcileValues(schema, current, schema, {
                    ...current,
                    ...changes,
                }).values,
        )
    }

    return (
        <Form
            {...withAttributes(extraAttributes, { className: 'fi-fo' })}
            action={auth.submitUrl}
            method="post"
            onInvalidCapture={(event) => {
                const form = event.currentTarget
                const field = event.target
                if (!(
                    field instanceof HTMLInputElement ||
                    field instanceof HTMLSelectElement ||
                    field instanceof HTMLTextAreaElement
                ))
                    return

                const reveals: Promise<void>[] = []
                field.dispatchEvent(
                    new CustomEvent('filament:reveal', {
                        bubbles: true,
                        detail: reveals,
                    }),
                )
                // Don't let a later invalid control take focus while the first one opens.
                if (
                    field !==
                    Element.prototype.querySelector.call(
                        form,
                        'input:invalid, select:invalid, textarea:invalid',
                    )
                ) {
                    event.preventDefault()
                    return
                }
                if (!reveals.length) return
                event.preventDefault()
                const focused = field.ownerDocument.activeElement
                void Promise.all(reveals).then(() => {
                    if (
                        field.isConnected &&
                        field.form === form &&
                        field.matches(':invalid') &&
                        field.ownerDocument.activeElement === focused
                    ) {
                        field.reportValidity()
                    }
                })
            }}
            onSubmitCapture={(event) => {
                if (!submitting.current) return
                event.preventDefault()
                event.stopPropagation()
            }}
            transform={() => {
                // Inertia nests dotted names. Filament expects flat state paths and typed
                // values, but text controls may have been autofilled outside React.
                const form = status.current!.closest('form')!
                const data: Record<string, FormValue> = Object.create(null)
                for (const [name, text] of new FormData(form)) {
                    if (typeof text !== 'string') continue
                    const value = values[name]
                    data[name] =
                        value == null || typeof value === 'string'
                            ? text
                            : value
                }
                for (const input of formElements<HTMLInputElement>(
                    form,
                    'input[type="checkbox"][name]:enabled',
                )) {
                    data[input.name] = input.checked
                }
                // Removing the last selection also removes its last named input.
                for (const field of formElements(
                    form,
                    '[data-fi-empty-multiple]',
                )) {
                    data[field.getAttribute('data-fi-empty-multiple')!] = []
                }
                if (auth.screen === 'resetPassword')
                    data.token = auth.token ?? ''
                return data
            }}
            onStart={() => {
                submitting.current = true
                update(
                    Object.fromEntries(
                        Array.from(passwordNames.current, (name) => [
                            name,
                            null,
                        ]),
                    ),
                )
                passwordNames.current.clear()
            }}
            onFinish={() => {
                submitting.current = false
            }}
        >
            {({ processing }) => (
                <>
                    {submitActionLabel === null && (
                        <button
                            type="submit"
                            hidden
                            disabled={processing}
                            onClick={(event) => {
                                event.preventDefault()
                                const primary =
                                    primarySubmitters.get(componentKey)
                                if (primary) return primary.click()
                                const key = submitActionKey(
                                    auth.schema,
                                    componentKey,
                                )
                                if (key)
                                    event.currentTarget
                                        .closest('main')
                                        ?.querySelector<HTMLElement>(
                                            `[data-fi-action="${CSS.escape(key)}"]`,
                                        )
                                        ?.click()
                            }}
                        />
                    )}
                    <p
                        ref={status}
                        className="fi-fo-actions-message"
                        role="status"
                    >
                        {auth.status}
                    </p>
                    <div className="fi-fo-actions-error" role="alert">
                        {summary}
                    </div>
                    <LocalFieldContext.Provider
                        value={{
                            componentKey,
                            submitting: processing,
                            values,
                            shownValues: shownValues(values, names),
                            errors,
                            setValue: (name, value) => {
                                update({ [name]: value })
                                return undefined
                            },
                        }}
                    >
                        <Schema schema={schema} layout={layout} />
                    </LocalFieldContext.Provider>
                    {submitActionLabel !== null && (
                        <Button
                            type="submit"
                            disabled={processing}
                            aria-busy={processing || undefined}
                        >
                            {submitActionLabel}
                        </Button>
                    )}
                </>
            )}
        </Form>
    )
}

export default function Auth({ panel, authPage: auth, errors }: AuthProps) {
    const main = useRef<HTMLElement>(null)
    // The single account form may receive a named Laravel validation bag.
    const fieldErrors: FieldErrors = Object.create(null)
    for (const [key, error] of Object.entries(errors ?? {})) {
        if (typeof error === 'string' || Array.isArray(error))
            fieldErrors[key] = error
        else Object.assign(fieldErrors, error)
    }

    useEffect(() => {
        const page = main.current
        if (!page) return

        const focused = page.ownerDocument.activeElement
        return revealInvalidFields(
            page,
            () => page.ownerDocument.activeElement === focused,
        )
    }, [errors])

    return (
        <SimpleLayout panel={panel} page={auth} ref={main}>
            <FormRendererContext.Provider
                key={auth.screen}
                value={(form) => (
                    <AuthForm authPage={auth} errors={fieldErrors} {...form} />
                )}
            >
                <DisclosureScope panelId={panel.id} pageUrl={auth.submitUrl}>
                    <Schema
                        className="fi-simple-page-content fi-auth-page-content"
                        schema={auth.schema}
                        layout={auth.schemaLayout}
                    />
                </DisclosureScope>
            </FormRendererContext.Provider>
        </SimpleLayout>
    )
}
