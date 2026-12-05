import { useForm } from '@inertiajs/react'
import {
    createContext,
    useContext,
    useEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react'

import type {
    FormProps,
    FormValue,
    Page,
    SchemaComponent,
    SelectOption,
} from '../core/contract'
import { mergeSavedState } from './merge-saved-state'

interface FormContextValue {
    values: Record<string, FormValue>
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    optionsUrl: string
    /** Counts the saved states the form has loaded, so selects take the page's new options. */
    loaded: number
    /** The values of the last saved state the form loaded, which the page's options match. */
    saved: Record<string, FormValue>
}

export const FormContext = createContext<FormContextValue | null>(null)

export function useFormContext(): FormContextValue {
    const form = useContext(FormContext)

    if (!form) {
        throw new Error('Filament fields must be inside a form.')
    }

    return form
}

/** A form from a page's schema: it holds its fields' values and submits them to `action`. */
export function Form({
    action,
    optionsUrl,
    state,
    submitLabel,
    children,
}: FormProps & { children?: ReactNode }) {
    const form = useForm<Record<string, FormValue>>(state)
    const element = useRef<HTMLFormElement>(null)
    const [loaded, setLoaded] = useState({ count: 0, saved: state })
    const focusesInvalidField = useRef(false)

    // Inertia keeps the form's own data when the page's props change, so after a save,
    // show the values the server stored, such as trimmed text, as the new defaults.
    // Only a save loads them: after a failed submit, the user's unsaved edits stay,
    // and so do fields edited while the save ran.
    const load = (
        submitted: Record<string, FormValue>,
        saved: Record<string, FormValue>,
    ) => {
        form.setDefaults(saved)
        form.setData((current) => mergeSavedState(current, submitted, saved))
        setLoaded(({ count }) => ({ count: count + 1, saved }))
    }

    // Once a failed submit's errors render, move focus to the first invalid field,
    // whose `aria-describedby` includes its error, and scroll it into view.
    useEffect(() => {
        if (!focusesInvalidField.current) {
            return
        }

        focusesInvalidField.current = false
        element.current
            ?.querySelector<HTMLElement>('[aria-invalid="true"]')
            ?.focus()
    }, [form.errors])

    return (
        <FormContext.Provider
            value={{
                values: form.data,
                // A callback, so a dot in `name` isn't read as a path into nested data.
                setValue: (name, value) =>
                    form.setData((current) => ({ ...current, [name]: value })),
                errors: form.errors,
                optionsUrl,
                loaded: loaded.count,
                saved: loaded.saved,
            }}
        >
            {/* Filament validates on the server, so the browser's own checks stay off. */}
            <form
                ref={element}
                className="fi-fo"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault()

                    if (form.processing) {
                        return
                    }

                    const submitted = form.data

                    form.post(action, {
                        preserveScroll: true,
                        // After a save, even when the stored values didn't change.
                        onSuccess: (page) => {
                            const saved = savedState(
                                (page.props.page as Page | undefined)?.schema,
                                action,
                            )

                            if (saved) {
                                load(submitted, saved)
                            }
                        },
                        onError: () => {
                            focusesInvalidField.current = true
                        },
                    })
                }}
            >
                {children}
                <div className="fi-sc-actions">
                    {/* Not `disabled`, which would drop focus from the button while it saves. */}
                    <button
                        type="submit"
                        className="fi-btn"
                        aria-disabled={form.processing || undefined}
                    >
                        {submitLabel}
                    </button>
                    {/* Always rendered, so screen readers announce the text when it appears. */}
                    <p className="fi-fo-actions-message" role="status">
                        {form.recentlySuccessful ? 'Saved.' : ''}
                    </p>
                </div>
            </form>
        </FormContext.Provider>
    )
}

/** The `state` of the form that submits to `action` in a page's schema. */
function savedState(
    schema: SchemaComponent[] | undefined,
    action: string,
): Record<string, FormValue> | undefined {
    for (const component of schema ?? []) {
        if (component.type === 'form' && component.props.action === action) {
            return component.props.state
        }

        const nested = savedState(component.schema, action)

        if (nested) {
            return nested
        }
    }

    return undefined
}

/** The CSRF token that the server sets in the `XSRF-TOKEN` cookie, as Inertia sends it. */
function xsrfToken(): string | undefined {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))

    return cookie && decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))
}

/**
 * Loads a select's options. It posts the form's values instead of putting
 * them in the URL, where logs would keep them.
 */
export async function fetchOptions(
    optionsUrl: string,
    body: {
        field: string
        search?: string
        state: Record<string, FormValue>
    },
    signal: AbortSignal,
): Promise<SelectOption[]> {
    const token = xsrfToken()
    const response = await fetch(optionsUrl, {
        method: 'POST',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(token && { 'X-XSRF-TOKEN': token }),
        },
        body: JSON.stringify(body),
    })

    if (!response.ok) {
        throw new Error(`Filament couldn't load options: ${response.status}`)
    }

    return ((await response.json()) as { options: SelectOption[] }).options
}
