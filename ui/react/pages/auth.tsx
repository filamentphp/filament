import { Form, Head } from '@inertiajs/react'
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
import { LogoutButton } from '../panel-layout'
import { Schema } from '../schema'
import { fieldNames, reconcileValues, shownValues } from '../schema-values'

interface AuthProps {
    panel: Panel
    authPage: AuthPage
    errors?: Record<string, string | string[]>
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
    errors = {},
    componentKey,
    state,
    schema,
    layout,
    extraAttributes,
    submitActionLabel,
}: Omit<AuthProps, 'panel'> & SchemaFormProps) {
    const [values, setValues] = useState(state)
    const [summary, setSummary] = useState('')
    const status = useRef<HTMLParagraphElement>(null)
    const submitting = useRef(false)
    const { primarySubmitters } = useContext(FormTargetsContext)!
    useFormTarget(componentKey, status)

    // A field can be in the schema but absent from the current layout.
    useLayoutEffect(() => {
        const messages = new Set(Object.values(errors).flat())
        const form = status.current?.closest('form')
        if (messages.size && form) {
            for (const error of form.querySelectorAll<HTMLElement>(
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
                    form.querySelector(
                        'input:invalid, select:invalid, textarea:invalid',
                    )
                ) {
                    event.preventDefault()
                    return
                }
                if (!reveals.length) return
                event.preventDefault()
                const focused = form.ownerDocument.activeElement
                void Promise.all(reveals).then(() => {
                    if (
                        form.isConnected &&
                        form.contains(field) &&
                        field.matches(':invalid') &&
                        form.ownerDocument.activeElement === focused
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
            transform={(data) => {
                if (auth.screen === 'login' && names.has('remember'))
                    return { ...data, remember: !!data.remember }
                if (auth.screen === 'resetPassword')
                    return { ...data, token: auth.token }

                return data
            }}
            onStart={() => {
                submitting.current = true
                // The password inputs hide themselves on native submission.
                update({ password: null, password_confirmation: null })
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
    const wide = Object.values(auth.schemaLayout?.columns ?? {}).some(
        (columns) => columns > 1,
    )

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
        <div className="fi-simple-layout" data-panel={panel.id}>
            <Head title={`${auth.title} - ${panel.brandName}`} />
            <main
                className="fi-simple-main"
                data-wide={wide || undefined}
                ref={main}
            >
                <FormRendererContext.Provider
                    key={auth.screen}
                    value={(form) => (
                        <AuthForm authPage={auth} errors={errors} {...form} />
                    )}
                >
                    <DisclosureScope
                        panelId={panel.id}
                        pageUrl={auth.submitUrl}
                    >
                        <Schema
                            className="fi-simple-page-content"
                            schema={auth.schema}
                            layout={auth.schemaLayout}
                        />
                    </DisclosureScope>
                </FormRendererContext.Provider>
                {panel.logoutUrl && <LogoutButton url={panel.logoutUrl} />}
            </main>
        </div>
    )
}
