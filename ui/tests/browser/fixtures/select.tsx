import { useState } from 'react'
import { createRoot } from 'react-dom/client'

import type { SchemaComponent } from '../../../core/contract'
import { MethodsUrlContext } from '../../../react/call-method'
import { registerComponents } from '../../../react/components'
import { Schema } from '../../../react/schema'
import { Select } from '../../../react/select'

registerComponents({
    'custom-layout': (_props, _children, schema, _key, columns) => (
        <Schema schema={schema} columns={columns} />
    ),
})

const options = [
    { value: 'draft', label: 'Draft' },
    { value: 'review', label: 'In review', disabled: true },
    { value: 'published', label: 'Published' },
]

function BoundExample() {
    const query = new URLSearchParams(location.search)
    const initiallyBlank = query.has('blank')
    const aliases = query.has('aliases')
    const inHeader = query.has('header')
    const name = inHeader ? 'header.topics' : 'topics'
    const selectProps = {
        name,
        label: 'Topics',
        options,
        multiple: true,
        placeholder: 'Choose topics',
        disabled: false,
        required: false,
        helperText: null,
        live: null,
        searchable: false,
        searchesServer: false,
        optionLabels: {},
        clearable: true,
        noOptionsMessage: null,
        noSearchResultsMessage: null,
        searchPrompt: null,
        searchingMessage: null,
        searchFailedMessage: null,
        searchResultsMessage: null,
        searchPlaceholder: null,
        searchInputLabel: null,
        removeOptionActionLabel: null,
        clearActionLabel: null,
    }
    const topics: SchemaComponent = {
        type: 'select',
        key: inHeader ? 'form.section.header.topics' : 'form.topics',
        hiddenWhen: { eq: [{ state: 'display' }, { value: 'off' }] },
        props: selectProps,
        expressions: {
            multiple: { eq: [{ state: 'mode' }, { value: 'multiple' }] },
        },
    }
    const header: SchemaComponent = {
        type: 'section',
        key: 'form.section',
        props: { heading: '', description: null },
        schema: [
            {
                type: 'slot',
                key: 'form.section.header',
                props: { slot: 'header' },
                schema: [topics],
            },
        ],
    }
    const layout: SchemaComponent = {
        type: 'custom-layout',
        props: {},
        hiddenWhen: { eq: [{ state: 'display' }, { value: 'closed' }] },
        schema: ['topics', 'mode'].map((name) => ({
            type: 'select',
            key: `form.alternate.${name}`,
            props: { ...selectProps, name },
            hiddenWhen: { eq: [{ state: 'display' }, { value: 'shown' }] },
            expressions:
                name === 'topics'
                    ? {
                          multiple: {
                              eq: [{ state: 'display' }, { value: 'closed' }],
                          },
                      }
                    : undefined,
        })),
    }

    return (
        <MethodsUrlContext.Provider value="/bound">
            <Schema
                schema={[
                    {
                        type: 'form',
                        key: 'form',
                        props: {
                            state: {
                                mode: initiallyBlank ? 'single' : 'multiple',
                                display: aliases ? 'closed' : 'shown',
                                [name]: initiallyBlank
                                    ? ''
                                    : aliases
                                      ? []
                                      : ['published', 'draft'],
                            },
                            submitActionLabel: 'Save',
                        },
                        schema: [
                            ...['mode', 'display'].map((name) => ({
                                type: 'text-input',
                                key: `form.${name}`,
                                props: {
                                    name,
                                    label: name === 'mode' ? 'Mode' : 'Display',
                                    type: 'text',
                                    disabled: false,
                                    required: false,
                                    helperText: null,
                                    live: null,
                                    placeholder: null,
                                    prefix: null,
                                    suffix: null,
                                    maxLength: null,
                                    datalist: [],
                                    revealable: false,
                                    minValue: null,
                                    maxValue: null,
                                    step: 1,
                                },
                            })),
                            inHeader ? header : topics,
                            ...(aliases ? [layout] : []),
                        ],
                    },
                ]}
            />
        </MethodsUrlContext.Provider>
    )
}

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
                    defaultValue={
                        initiallyEmpty ? undefined : ['published', 'draft']
                    }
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
        body: JSON.stringify({ query }),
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

if (location.pathname === '/translated') {
    document.documentElement.lang = 'pl'
} else if (['/fallback', '/localized'].includes(location.pathname)) {
    document.documentElement.lang = 'ru'
}

createRoot(document.getElementById('root')!).render(
    location.pathname === '/bound' ? (
        <BoundExample />
    ) : location.pathname === '/local' ? (
        <LocalExample />
    ) : location.pathname === '/messages' ? (
        <MessagesExample />
    ) : (
        <RemoteExample />
    ),
)
