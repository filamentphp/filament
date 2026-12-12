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
    const [publishedDisabled, setPublishedDisabled] = useState(false)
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
    const controlledOptions = options.map((option) => ({
        ...option,
        disabled:
            option.disabled ||
            (publishedDisabled && option.value === 'published'),
    }))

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
            <button onClick={() => setPublishedDisabled(!publishedDisabled)}>
                Change option eligibility
            </button>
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
                    options={controlledOptions}
                    value={single}
                    onValueChange={setSingle}
                    placeholder="Choose controlled status"
                    disabled={disabled}
                />
                <Select
                    name="controlledTopics"
                    label="Controlled topics"
                    options={controlledOptions}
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
        body: JSON.stringify({ query, startedAt: Date.now() }),
        signal,
    })

    if (!response.ok) {
        throw new Error('Search failed')
    }

    return response.json()
}

// Polish, whose result counts use the `one`, `few` and `many` forms.
const translated = {
    noOptionsMessage: 'Brak opcji.',
    noSearchResultsMessage: 'Nic nie pasuje.',
    searchPrompt: 'Zacznij pisać.',
    searchingMessage: 'Szukam…',
    searchFailedMessage: 'Wyszukiwanie nie powiodło się.',
    searchResultsMessage: {
        one: ':count wynik',
        few: ':count wyniki',
        other: ':count wyników',
    },
    searchPlaceholder: 'Szukaj…',
    searchInputLabel: 'Szukaj: :label',
    removeOptionActionLabel: 'Usuń :label',
    clearActionLabel: 'Wyczyść: :label',
}

function MessagesExample() {
    const [status, setStatus] = useState<string | string[] | null>('draft')

    return (
        <main>
            <h1>Select messages</h1>
            <Select name="empty" label="Empty" searchable />
            <Select
                name="translatedEmpty"
                label="Translated empty"
                searchable
                {...translated}
            />
            <Select
                name="status"
                label="Status"
                options={options}
                value={status}
                onValueChange={setStatus}
                placeholder="Choose status"
                required
            />
            <Select
                name="kept"
                label="Kept"
                options={options}
                defaultValue="draft"
                clearable={false}
            />
            <Select
                name="translatedStatus"
                label="Translated status"
                options={options}
                defaultValue="draft"
                searchable
                {...translated}
            />
            <Select
                name="translatedTopics"
                label="Translated topics"
                options={options}
                defaultValue={['draft']}
                multiple
                {...translated}
            />
            <Select
                name="plans"
                label="Plans"
                options={[{ value: 'premium', label: 'Premium ($$)' }]}
                defaultValue={['premium']}
                multiple
                {...translated}
            />
            <output aria-label="Status value">{JSON.stringify(status)}</output>
        </main>
    )
}

function RemoteExample() {
    const [owner, setOwner] = useState<string | string[] | null>(null)
    const [reviewers, setReviewers] = useState<string | string[] | null>(null)
    const locale = new URLSearchParams(location.search).get('locale') ?? ''
    const localized =
        location.pathname === '/localized'
            ? {
                  searchResultsMessage: {
                      locale,
                      one: ':count result',
                      other:
                          locale === 'de_DE'
                              ? ':count Treffer'
                              : locale === 'ar_EG'
                                ? ':count نتيجة'
                                : ':count results',
                  },
              }
            : {}

    return (
        <main>
            <h1>Remote select</h1>
            <Select
                name="owner"
                label="Owner"
                search={search}
                defaultValue={
                    location.pathname === '/labels'
                        ? 'existing'
                        : (new URLSearchParams(location.search).get('value') ??
                          undefined)
                }
                optionLabels={{ existing: 'Existing owner' }}
                onValueChange={setOwner}
                {...(location.pathname === '/translated' && translated)}
                {...localized}
            />
            <Select
                name="reviewers"
                label="Reviewers"
                multiple
                search={search}
                onValueChange={setReviewers}
                {...(location.pathname === '/translated' && translated)}
                {...localized}
            />
            <output aria-label="Owner change">{JSON.stringify(owner)}</output>
            <output aria-label="Reviewers change">
                {JSON.stringify(reviewers)}
            </output>
        </main>
    )
}

function TuningExample() {
    const [multiple, setMultiple] = useState(false)
    const [remote, setRemote] = useState(true)
    const [ownerLabel, setOwnerLabel] = useState('Ada Lovelace')

    return (
        <main
            onKeyDown={(event) => {
                if (event.key === 'F2') setMultiple(true)
                if (event.key === 'F3') setRemote(!remote)
            }}
        >
            <h1>Select tuning</h1>
            <Select
                name="country"
                label="Country"
                searchable
                optionsLimit={2}
                defaultValue="se"
                options={[
                    { value: 'fr', label: 'France' },
                    { value: 'de', label: 'Germany' },
                    { value: 'at', label: 'Österreich' },
                    { value: 'se', label: 'Sweden' },
                    { value: 'fo', label: 'Føroyar' },
                ]}
            />
            <Select
                name="code"
                label="Code"
                searchable
                caseSensitiveSearch
                options={[
                    { value: 'upper', label: 'ABC' },
                    { value: 'lower', label: 'abc' },
                ]}
            />
            <Select
                name="owner"
                label="Owner"
                searchable
                search={remote ? search : undefined}
                searchDebounce={600}
                multiple={multiple}
                optionsLimit={1}
                defaultValue={multiple ? ['grace'] : 'grace'}
                optionLabels={{ ada: ownerLabel, grace: 'Grace Hopper' }}
                options={[
                    { value: 'ada', label: 'Ada' },
                    { value: 'grace', label: 'Grace' },
                ]}
            />
            <button type="button" onClick={() => setOwnerLabel('ada')}>
                Mark Ada unavailable
            </button>
        </main>
    )
}

if (location.pathname === '/translated') {
    document.documentElement.lang = 'pl'
} else if (['/fallback', '/localized'].includes(location.pathname)) {
    document.documentElement.lang = 'ru'
}

createRoot(document.getElementById('root')!).render(
    location.pathname === '/local' ? (
        <LocalExample />
    ) : location.pathname === '/messages' ? (
        <MessagesExample />
    ) : location.pathname === '/tuning' ? (
        <TuningExample />
    ) : (
        <RemoteExample />
    ),
)
