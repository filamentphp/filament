import { TextInput } from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

function Example() {
    const [type, setType] = useState<'password' | 'text'>('password')
    const [revealable, setRevealable] = useState(true)
    const [disabled, setDisabled] = useState(false)
    const [value, setValue] = useState('controlled default')
    const [lastChange, setLastChange] = useState('')
    const [submission, setSubmission] = useState('Not submitted')
    const [errorStep, setErrorStep] = useState(0)
    const errors = [
        undefined,
        'Use a longer passphrase.',
        'Choose a different passphrase.',
    ]
    const [suggestionSubmission, setSuggestionSubmission] =
        useState('Not submitted')
    const [recentTags, setRecentTags] = useState<string[] | null>([
        'Ford',
        'Toyota',
    ])

    return (
        <main>
            <h1>Text input</h1>
            <button
                onClick={() =>
                    setType(type === 'password' ? 'text' : 'password')
                }
            >
                Change type
            </button>
            <button onClick={() => setRevealable(!revealable)}>
                Change revealable
            </button>
            <button onClick={() => setDisabled(!disabled)}>
                Change disabled
            </button>
            <button onClick={() => setErrorStep((errorStep + 1) % 3)}>
                Change error
            </button>
            <form
                onSubmit={(event) => {
                    event.preventDefault()
                    setSubmission(
                        JSON.stringify(
                            Object.fromEntries(
                                new FormData(event.currentTarget),
                            ),
                        ),
                    )
                }}
            >
                <TextInput
                    name="uncontrolled"
                    label="Uncontrolled"
                    defaultValue="original default"
                    datalist={['Ignored while a password']}
                    type={type}
                    revealable={revealable}
                    disabled={disabled}
                    onValueChange={setLastChange}
                    helperText="Use a unique passphrase."
                    error={errors[errorStep]}
                />
                <TextInput
                    name="empty"
                    label="Initially empty"
                    type={type}
                    revealable={revealable}
                    disabled={disabled}
                />
                <TextInput
                    name="controlled"
                    label="Controlled"
                    type={type}
                    revealable={revealable}
                    disabled={disabled}
                    value={value}
                    onValueChange={setValue}
                />
                <button type="reset">Reset</button>
                <button type="submit">Submit</button>
            </form>
            <output aria-label="Last change">{lastChange}</output>
            <output aria-label="Submission">{submission}</output>
            <form
                aria-label="Suggestions"
                onSubmit={(event) => {
                    event.preventDefault()
                    setSuggestionSubmission(
                        JSON.stringify(
                            Object.fromEntries(
                                new FormData(event.currentTarget),
                            ),
                        ),
                    )
                }}
            >
                <TextInput
                    name="manufacturer"
                    label="Manufacturer"
                    datalist={['BMW', 'Ford', 'Toyota']}
                />
                <TextInput
                    name="model"
                    label="First model"
                    datalist={['Fiesta', 'Focus']}
                />
                <TextInput
                    name="other_model"
                    label="Second model"
                    datalist={['Corolla', 'Yaris']}
                />
                <TextInput
                    name="tag"
                    label="Recent tag"
                    // An expression can send `null` where the prop holds a list.
                    datalist={recentTags as string[]}
                />
                <TextInput name="nickname" label="Nickname" datalist={[]} />
                <button type="submit">Submit suggestions</button>
            </form>
            <button onClick={() => setRecentTags(['Toyota', 'Ford', 'Toyota'])}>
                Repeat recent tags
            </button>
            <button onClick={() => setRecentTags(null)}>
                Clear recent tags
            </button>
            <output aria-label="Suggested values sent">
                {suggestionSubmission}
            </output>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Example />)
