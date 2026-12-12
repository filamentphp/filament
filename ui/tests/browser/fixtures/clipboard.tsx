import { Schema, TextInput, useClipboard } from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { startTransition, useState } from 'react'
import { createRoot } from 'react-dom/client'

function CustomClipboard({ formAction = false }: { formAction?: boolean }) {
    const { copy, feedback, pending } = useClipboard()
    const label = formAction ? 'Form action copy' : 'Transition copy'

    return (
        <section aria-label={label}>
            {formAction ? (
                <form action={() => copy('Custom value')}>
                    <button disabled={pending}>{label}</button>
                </form>
            ) : (
                <button
                    disabled={pending}
                    onClick={() => startTransition(() => copy('Custom value'))}
                >
                    {label}
                </button>
            )}
            <p role="status" aria-atomic="true">
                {feedback}
            </p>
        </section>
    )
}

function Example() {
    const [disabled, setDisabled] = useState(false)
    const [copyable, setCopyable] = useState(true)
    const [shown, setShown] = useState(true)
    const [submissions, setSubmissions] = useState(0)

    return (
        <main>
            <h1>Copy input values</h1>
            <button onClick={() => setDisabled(!disabled)}>
                Toggle disabled
            </button>
            <button onClick={() => setCopyable(!copyable)}>
                Toggle copying
            </button>
            <button onClick={() => setShown(!shown)}>Toggle input</button>
            <form
                onSubmit={(event) => {
                    event.preventDefault()
                    setSubmissions(submissions + 1)
                }}
            >
                {shown && (
                    <TextInput
                        name="reference"
                        label="Reference"
                        defaultValue="INV-2043"
                        prefix="#"
                        suffix="USD"
                        copyable={copyable}
                        copyMessage="Reference copied"
                        copyMessageDuration={1500}
                        disabled={disabled}
                        helperText="Copy the reference to share it with your customer."
                    />
                )}
                <TextInput
                    name="readonly"
                    label="Read-only reference"
                    defaultValue="READ-42"
                    readOnly
                    copyable
                    copyMessage="   "
                    copyMessageDuration={2_147_483_648}
                />
                <TextInput
                    name="password"
                    label="Access token"
                    defaultValue="visible-browser-token"
                    type="password"
                    revealable
                    copyable
                    disabled={disabled}
                />
                <TextInput
                    name="plain"
                    label="Without copy control"
                    defaultValue="Not opted in"
                />
                <button type="submit">Submit</button>
            </form>
            <output aria-label="Submissions">{submissions}</output>
            <Schema
                key={`${disabled}-${copyable}`}
                schema={[
                    {
                        type: 'form',
                        key: 'numbers',
                        props: {
                            state: { amount: 1234.5 },
                            submitActionLabel: 'Save amount',
                        },
                        schema: [
                            {
                                type: 'text-input',
                                key: 'numbers.amount',
                                props: {
                                    name: 'amount',
                                    label: 'Amount',
                                    type: 'numeric',
                                    prefix: '$',
                                    suffix: 'per month',
                                    placeholder: null,
                                    helperText: null,
                                    required: false,
                                    disabled,
                                    minValue: null,
                                    maxValue: null,
                                    step: 0.01,
                                    maxLength: null,
                                    datalist: [],
                                    revealable: false,
                                    live: null,
                                    copyable,
                                },
                            },
                        ],
                    },
                ]}
            />
            <CustomClipboard />
            <CustomClipboard formAction />
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Example />)
