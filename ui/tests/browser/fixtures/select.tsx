import { useState } from 'react'
import { createRoot } from 'react-dom/client'

import { Select } from '../../../react/select'

const options = [
    { value: 'draft', label: 'Draft' },
    { value: 'review', label: 'In review', disabled: true },
    { value: 'published', label: 'Published' },
]

function LocalExample() {
    const initiallyEmpty = new URLSearchParams(location.search).has('empty')
    const [disabled, setDisabled] = useState(false)
    const [searchable, setSearchable] = useState(false)
    const [error, setError] = useState(false)
    const [single, setSingle] = useState<string | string[] | null>('published')
    const [multiple, setMultiple] = useState<string | string[] | null>([
        'published',
    ])
    const [lastSingle, setLastSingle] = useState<string | string[] | null>(null)
    const [lastMultiple, setLastMultiple] = useState<string | string[] | null>(
        null,
    )
    const [submission, setSubmission] = useState('Not submitted')

    return (
        <main>
            <h1>Select</h1>
            <button onClick={() => setDisabled(!disabled)}>
                Change disabled
            </button>
            <button onClick={() => setSearchable(!searchable)}>
                Change searchable
            </button>
            <button onClick={() => setError(!error)}>Change error</button>
            <button
                onClick={() => {
                    setSingle('draft')
                    setMultiple(['draft', 'published'])
                }}
            >
                Replace controlled values
            </button>
            <button
                onClick={() => {
                    setSingle(null)
                    setMultiple([])
                }}
            >
                Clear controlled values
            </button>
            <form
                onSubmit={(event) => {
                    event.preventDefault()
                    setSubmission(
                        JSON.stringify([
                            ...new FormData(event.currentTarget).entries(),
                        ]),
                    )
                }}
            >
                <Select
                    name="status"
                    label="Status"
                    options={options}
                    defaultValue={initiallyEmpty ? undefined : 'draft'}
                    placeholder="Choose status"
                    disabled={disabled}
                    searchable={searchable}
                    onValueChange={setLastSingle}
                    id="status"
                    descriptionId="status-description"
                    errorId="status-error"
                    helperText="Choose the publication status."
                    error={error ? 'Choose a valid status.' : undefined}
                    required
                />
                <Select
                    name="topics"
                    label="Topics"
                    options={options}
                    defaultValue={initiallyEmpty ? undefined : ['draft']}
                    placeholder="Choose topics"
                    disabled={disabled}
                    onValueChange={setLastMultiple}
                    multiple
                />
                <Select
                    name="controlledStatus"
                    label="Controlled status"
                    options={options}
                    value={single}
                    onValueChange={setSingle}
                    placeholder="Choose controlled status"
                    disabled={disabled}
                />
                <Select
                    name="controlledTopics"
                    label="Controlled topics"
                    options={options}
                    value={multiple}
                    onValueChange={setMultiple}
                    placeholder="Choose controlled topics"
                    disabled={disabled}
                    multiple
                />
                <button type="reset">Reset</button>
                <button type="submit">Submit</button>
            </form>
            <output aria-label="Single change">
                {JSON.stringify(lastSingle)}
            </output>
            <output aria-label="Multiple change">
                {JSON.stringify(lastMultiple)}
            </output>
            <output aria-label="Controlled values">
                {JSON.stringify({ single, multiple })}
            </output>
            <output aria-label="Submission">{submission}</output>
        </main>
    )
}

async function search(query: string, signal: AbortSignal) {
    const response = await fetch('/search', {
        method: 'POST',
        body: JSON.stringify({ query }),
        signal,
    })

    if (!response.ok) {
        throw new Error('Search failed')
    }

    return response.json()
}

function RemoteExample() {
    const [owner, setOwner] = useState<string | string[] | null>(null)
    const [reviewers, setReviewers] = useState<string | string[] | null>(null)

    return (
        <main>
            <h1>Remote select</h1>
            <Select
                name="owner"
                label="Owner"
                search={search}
                defaultValue={
                    location.pathname === '/labels' ? 'existing' : undefined
                }
                optionLabels={{ existing: 'Existing owner' }}
                onValueChange={setOwner}
            />
            <Select
                name="reviewers"
                label="Reviewers"
                multiple
                search={search}
                onValueChange={setReviewers}
            />
            <output aria-label="Owner change">{JSON.stringify(owner)}</output>
            <output aria-label="Reviewers change">
                {JSON.stringify(reviewers)}
            </output>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(
    location.pathname === '/local' ? <LocalExample /> : <RemoteExample />,
)
