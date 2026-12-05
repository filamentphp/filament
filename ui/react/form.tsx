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
    SelectFieldProps,
    SelectOption,
    TextInputFieldProps,
} from '../core/contract'
import { Select } from './select'
import { TextInput } from './text-input'

interface FormContextValue {
    values: Record<string, FormValue>
    setValue: (name: string, value: FormValue) => void
    errors: Partial<Record<string, string>>
    optionsUrl: string
}

const FormContext = createContext<FormContextValue | null>(null)

function useFormContext(): FormContextValue {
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

async function fetchOptions(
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

export function TextInputField({
    name,
    placeholder,
    helperText,
    prefix,
    suffix,
    maxLength,
    ...props
}: TextInputFieldProps) {
    const form = useFormContext()

    return (
        <TextInput
            {...props}
            name={name}
            placeholder={placeholder ?? undefined}
            helperText={helperText ?? undefined}
            prefix={prefix ?? undefined}
            suffix={suffix ?? undefined}
            maxLength={maxLength ?? undefined}
            value={(form.values[name] as string | null) ?? ''}
            onValueChange={(value) => form.setValue(name, value)}
            error={form.errors[name]}
        />
    )
}

export function SelectField({
    name,
    placeholder,
    helperText,
    searchesServer,
    dependsOn,
    options: initialOptions,
    ...props
}: SelectFieldProps) {
    const form = useFormContext()
    const [options, setOptions] = useState(initialOptions)
    const value = form.values[name] ?? (props.multiple ? [] : null)
    const dependencies = JSON.stringify(
        dependsOn.map((field) => form.values[field]),
    )
    const loadedDependencies = useRef(dependencies)

    // The server decides the options from the other fields' values, so reload
    // them when one this select depends on changes, and only then.
    useEffect(() => {
        if (dependencies === loadedDependencies.current) {
            return
        }

        loadedDependencies.current = dependencies
        const controller = new AbortController()

        fetchOptions(
            form.optionsUrl,
            { field: name, state: JSON.stringify(form.values) },
            controller.signal,
        )
            .then((loaded) => {
                setOptions(loaded)

                // Drop chosen values that the new options don't include.
                const kept = [value]
                    .flat()
                    .filter(
                        (chosen): chosen is string =>
                            chosen !== null &&
                            loaded.some((option) => option.value === chosen),
                    )

                form.setValue(name, props.multiple ? kept : (kept[0] ?? null))
            })
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    throw error
                }
            })

        return () => controller.abort()
    }, [dependencies])

    return (
        <Select
            {...props}
            name={name}
            options={options}
            placeholder={placeholder ?? undefined}
            helperText={helperText ?? undefined}
            value={value}
            onValueChange={(next) => form.setValue(name, next)}
            search={
                searchesServer
                    ? (search, signal) =>
                          fetchOptions(
                              form.optionsUrl,
                              {
                                  field: name,
                                  search,
                                  state: JSON.stringify(form.values),
                              },
                              signal,
                          )
                    : undefined
            }
            error={form.errors[name]}
        />
    )
}
