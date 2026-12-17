import { router } from '@inertiajs/react'
import {
    createContext,
    type InvalidEvent,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type { FormValue, Page } from '../core/contract'
import { ownValue } from '../core/object'
import {
    FormContent,
    formElements,
    LocalFieldContext,
    revealInvalidFields,
    type SchemaFormProps,
} from './form'
import { submitters } from './form-targets'
import { mergeReloadedState, resetFormValues } from './form-updates'
import { fieldNames, reconcileValues, shownValues } from './schema-values'

type FieldErrors = Record<string, string | string[]>
export type PageErrors = Record<string, string | string[] | FieldErrors>

interface DirectSubmission {
    page: Extract<Page, { submitUrl: string }>
    errors?: PageErrors
}

export const DirectSubmissionContext = createContext<DirectSubmission | null>(
    null,
)

function submittedValues(
    form: HTMLFormElement,
    values: Record<string, FormValue>,
) {
    // Keep flat state paths and typed values, but read text from the controls
    // because the browser may have autofilled them outside React.
    const data: Record<string, FormValue> = Object.create(null)
    for (const [name, text] of new FormData(form)) {
        if (typeof text !== 'string') continue
        const value = ownValue(values, name)
        data[name] =
            value === undefined ||
            typeof value === 'string' ||
            (value === null && text !== '')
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
    for (const field of formElements(form, '[data-fi-empty-multiple]')) {
        data[field.getAttribute('data-fi-empty-multiple')!] = []
    }
    return data
}

function revealInvalidControl(event: InvalidEvent<HTMLFormElement>) {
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
        new CustomEvent('filament:reveal', { bubbles: true, detail: reveals }),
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
        )
            field.reportValidity()
    })
}

export function DirectForm({
    submission: { page, errors },
    state,
    schema,
    componentKey,
    ...props
}: SchemaFormProps & { submission: DirectSubmission }) {
    const element = useRef<HTMLFormElement>(null)
    const initial = useRef(state)
    const [values, setValues] = useState(state)
    const [processing, setProcessing] = useState(false)
    const [failure, setFailure] = useState<string>()
    const submitting = useRef(false)
    const passwordNames = useRef(new Set<string>())

    const fieldErrors = useMemo(() => {
        // The page's single form may receive a named Laravel validation bag.
        const fields: FieldErrors = Object.create(null)
        for (const [key, error] of Object.entries(errors ?? {})) {
            if (typeof error === 'string' || Array.isArray(error))
                fields[key] = error
            else Object.assign(fields, error)
        }
        return fields
    }, [errors])

    useEffect(() => {
        const form = element.current!
        const focused = document.activeElement
        return revealInvalidFields(
            form,
            () => document.activeElement === focused,
        )
    }, [errors])

    // An expression may hide a password field between editing and submitting it.
    useLayoutEffect(() => {
        for (const input of formElements<HTMLInputElement>(
            element.current!,
            'input[type="password"][name], input[data-slot="password-input-control"][name]',
        )) {
            passwordNames.current.add(input.name)
        }
    }, [schema, values])

    const update = (changes: Record<string, FormValue>) => {
        setValues(
            (current) =>
                reconcileValues(schema, current, schema, {
                    ...current,
                    ...changes,
                }).values,
        )
    }

    const submit = (form: HTMLFormElement) => {
        if (submitting.current) return
        const submitter = submitters.get(form)
        if (Object.keys(submitter?.arguments ?? {}).length) {
            setFailure(
                'Direct form submissions do not support action arguments. Use a page with `methodsUrl` instead.',
            )
            return
        }

        const retain = submitter?.resetFormAfterSubmit
        const data = submittedValues(form, values)
        const payload = { ...data, ...page.submitData }
        // Keep autofilled values for a retry, never passwords or extra POST data.
        for (const name of passwordNames.current) data[name] = null
        const sent = reconcileValues(schema, values, schema, {
            ...values,
            ...data,
        }).values

        router.post(page.submitUrl, payload, {
            onStart: () => {
                submitting.current = true
                setProcessing(true)
                setFailure(undefined)
                setValues(sent)
                passwordNames.current.clear()
            },
            onSuccess: () => {
                if (!retain) return
                const reset = resetFormValues(initial.current, sent, retain)
                setValues(
                    (current) =>
                        reconcileValues(
                            schema,
                            current,
                            schema,
                            mergeReloadedState(current, sent, reset),
                        ).values,
                )
            },
            onFinish: () => {
                submitting.current = false
                setProcessing(false)
            },
        })
    }

    return (
        <LocalFieldContext.Provider
            value={{
                componentKey,
                submitting: processing,
                values,
                shownValues: shownValues(values, fieldNames(schema)),
                errors: fieldErrors,
                setValue: (name, value) => {
                    update({ [name]: value })
                    return undefined
                },
            }}
        >
            <FormContent
                {...props}
                schema={schema}
                element={element}
                busy={processing}
                status={page.status}
                failure={failure}
                onInvalidCapture={revealInvalidControl}
                onSubmit={(event) => submit(event.currentTarget)}
            />
        </LocalFieldContext.Provider>
    )
}
