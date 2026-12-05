import { useForm } from '@inertiajs/react'
import { createContext, useContext, type ReactNode } from 'react'

import type { FormProps, FormValue, SelectOption } from '../core/contract'

interface FormContextValue {
    values: Record<string, FormValue>
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    optionsUrl: string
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

    return (
        <FormContext.Provider
            value={{
                values: form.data,
                setValue: (name, value) => form.setData(name, value),
                errors: form.errors,
                optionsUrl,
            }}
        >
            {/* Filament validates on the server, so the browser's own checks stay off. */}
            <form
                className="fi-fo"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault()
                    form.post(action, { preserveScroll: true })
                }}
            >
                {children}
                <div className="fi-fo-actions">
                    <button
                        type="submit"
                        className="fi-btn"
                        disabled={form.processing}
                    >
                        {submitLabel}
                    </button>
                    {form.recentlySuccessful && (
                        <p className="fi-fo-actions-message" role="status">
                            Saved.
                        </p>
                    )}
                </div>
            </form>
        </FormContext.Provider>
    )
}

export async function fetchOptions(
    optionsUrl: string,
    query: Record<string, string>,
    signal: AbortSignal,
): Promise<SelectOption[]> {
    const response = await fetch(
        `${optionsUrl}?${new URLSearchParams(query)}`,
        { signal, headers: { Accept: 'application/json' } },
    )

    if (!response.ok) {
        throw new Error(`Filament couldn't load options: ${response.status}`)
    }

    return ((await response.json()) as { options: SelectOption[] }).options
}
