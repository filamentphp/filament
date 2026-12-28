import { useCallback, useState } from 'react'
import { createRoot } from 'react-dom/client'

import type { SchemaComponent } from '../../../core/contract'
import { MethodsUrlContext } from '../../../react/call-method'
import { registerComponents } from '../../../react/components'
import { Schema } from '../../../react/schema'
import { Select } from '../../../react/select'
import { TranslationProvider } from '../../../react/translations'

registerComponents({
    'custom-layout': (_props, { schema, layout }) => (
        <Schema schema={schema} layout={layout} />
    ),
})

const options = [
    { value: 'draft', label: 'Draft' },
    { value: 'review', label: 'In review', disabled: true },
    { value: 'published', label: 'Published' },
]

function BoundExample() {
    const query = new URLSearchParams(location.search)
    const aliases = query.has('aliases')
    const inHeader = query.has('header')
    const name = inHeader ? 'header.topics' : 'topics'
    const state = {
        mode: query.has('blank') ? 'single' : 'multiple',
        display: aliases ? 'closed' : 'shown',
        [name]: inHeader
            ? ['published', 'draft']
            : aliases
              ? []
              : (query.get('selected') ?? ''),
    }
    const topics: SchemaComponent = {
        type: 'select',
        key: inHeader ? 'form.section.header.topics' : 'form.topics',
        hiddenWhen: { in: [{ state: 'display' }, { value: ['off', 'away'] }] },
        props: {
            name,
            label: 'Topics',
            options,
            placeholder: 'Choose topics',
            searchable: !query.has('native'),
        },
        expressions: {
            multiple: { eq: [{ state: 'mode' }, { value: 'multiple' }] },
            disabled: { eq: [{ state: 'display' }, { value: 'locked' }] },
            options: {
                if: [
                    {
                        in: [
                            { state: 'display' },
                            { value: ['locked', 'drafts'] },
                        ],
                    },
                    { value: [options[0]] },
                    { value: options },
                ],
            },
        },
    }
    const header: SchemaComponent = {
        type: 'section',
        key: 'form.section',
        props: { heading: '', description: null },
        schema: [
            {
                type: 'slot',
                key: 'form.section.afterHeader',
                props: { slot: 'afterHeader' },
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
            props: { ...topics.props, name, label: `Alternate ${name}` },
            hiddenWhen: {
                in: [{ state: 'display' }, { value: ['shown', 'away'] }],
            },
            expressions: {
                multiple: {
                    eq: [
                        { state: 'display' },
                        { value: name === 'topics' ? 'closed' : 'shown' },
                    ],
                },
            },
        })),
    }
    const fields: SchemaComponent[] = [
        ...['Mode', 'Display'].map((label) => ({
            type: 'text-input',
            key: `form.${label.toLowerCase()}`,
            props: {
                name: label.toLowerCase(),
                label,
                type: 'text',
                live: query.has('live')
                    ? { onBlur: true, debounce: null }
                    : query.has('debounced')
                      ? { onBlur: false, debounce: 60_000 }
                      : null,
            },
        })),
        inHeader ? header : topics,
        ...(aliases ? [layout] : []),
    ]

    return (
        <MethodsUrlContext.Provider value="/bound">
            <Schema
                schema={[
                    {
                        type: 'form',
                        key: 'form',
                        props: { state, submitActionLabel: 'Save' },
                        schema: fields,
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
                    native={false}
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
                    searchable
                />
                <Select
                    name="controlledStatus"
                    native={false}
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
                    searchable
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

async function search(
    query: string | null,
    signal: AbortSignal,
    page?: number,
) {
    const response = await fetch('/search', {
        method: 'POST',
        body: JSON.stringify({ query, page, startedAt: Date.now() }),
        signal,
    })

    if (!response.ok) {
        throw new Error('Search failed')
    }

    return response.json()
}

// The select's own messages, in Polish.
const translated = {
    noOptionsMessage: 'Brak opcji.',
    noSearchResultsMessage: 'Nic nie pasuje.',
    searchPrompt: 'Zacznij pisać.',
    searchingMessage: 'Szukam…',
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
                native={false}
                label="Status"
                options={options}
                value={status}
                onValueChange={setStatus}
                placeholder="Choose status"
                required
            />
            <Select
                name="kept"
                native={false}
                label="Kept"
                options={options}
                defaultValue="draft"
                selectablePlaceholder={false}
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
                searchable
                {...translated}
            />
            <Select
                name="plans"
                label="Plans"
                options={[{ value: 'premium', label: 'Premium ($$)' }]}
                defaultValue={['premium']}
                multiple
                searchable
                {...translated}
            />
            <output aria-label="Status value">{JSON.stringify(status)}</output>
        </main>
    )
}

function PresentationExample() {
    const [searchable, setSearchable] = useState(false)
    const [selected, setSelected] = useState<string | string[] | null>(null)
    const [controlled, setControlled] = useState<string | string[] | null>(
        'draft',
    )
    const author = {
        value: '007',
        label: {
            html: '<a href="/author"><strong>Ada &amp; Eve</strong></a><br>Owner',
            plain: 'Ada & Eve Owner',
        },
    }

    return (
        <main>
            <form onReset={() => setControlled('published')}>
                <Select
                    name="controlled"
                    label="Controlled"
                    options={options}
                    value={controlled}
                    onValueChange={setControlled}
                />
                <Select
                    name="archived"
                    label="Archived"
                    options={options}
                    defaultValue="missing"
                />
                <Select
                    name="state"
                    label="State"
                    required
                    placeholder="Choose state"
                    defaultValue="draft"
                    options={[{ label: 'Statuses', options }]}
                    searchable={searchable}
                    helperText="Publication state"
                />
                <button type="reset">Reset</button>
            </form>
            <button onClick={() => setSearchable(!searchable)}>
                Toggle search
            </button>
            <Select
                name="owner"
                label="Owner"
                options={[author, { value: '8', label: '<b>Literal</b>' }]}
                loadingPlaceholder="Loading authors…"
                searchable={searchable}
                onValueChange={setSelected}
            />
            <Select
                name="writers"
                label="Writers"
                multiple
                searchable
                searchDebounce={0}
                options={async (query) => (query ? [author] : [])}
                onValueChange={setSelected}
            />
            <output aria-label="Selection">{JSON.stringify(selected)}</output>
        </main>
    )
}

function RemoteExample() {
    const [owner, setOwner] = useState<string | string[] | null>(null)
    const [reviewers, setReviewers] = useState<string | string[] | null>(null)
    const [team, setTeam] = useState('')
    const options = useCallback(
        async (query: string | null, page: number, signal: AbortSignal) => {
            if (location.pathname === '/pages') {
                if (query === null && !location.search)
                    return {
                        options: [{ value: 'initial', label: 'Initial' }],
                        hasMore: false,
                    }
                return search(
                    query === null ? null : team + query,
                    signal,
                    page,
                )
            }
            return query === null ? [] : search(query, signal)
        },
        [team],
    )
    const source = {
        options,
        searchable: location.search !== '?browse',
        searchDebounce: location.pathname === '/pages' ? 0 : undefined,
    }

    return (
        <main>
            <h1>Remote select</h1>
            {location.pathname === '/pages' && (
                <button onClick={() => setTeam('Team ')}>Switch team</button>
            )}
            <Select
                name="owner"
                label="Owner"
                {...source}
                defaultValue={
                    location.pathname === '/labels'
                        ? 'existing'
                        : (new URLSearchParams(location.search).get('value') ??
                          undefined)
                }
                optionLabels={{ existing: 'Existing owner' }}
                onValueChange={setOwner}
                {...(location.pathname === '/translated' && translated)}
            />
            <Select
                name="reviewers"
                label="Reviewers"
                multiple
                {...source}
                maxItems={location.pathname === '/pages' ? 1 : undefined}
                onValueChange={setReviewers}
                {...(location.pathname === '/translated' && translated)}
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
                    { value: 'fr', label: 'Unavailable', disabled: true },
                    { value: 'fr', label: 'France' },
                    { value: 'de', label: 'Germany' },
                    { value: 'at', label: 'Österreich' },
                    { value: 'se', label: 'Sweden' },
                    { value: 'se', label: 'Sweden again' },
                    { value: 'fo', label: 'Føroyar' },
                ]}
            />
            <Select
                name="code"
                label="Code"
                searchable
                searchValues
                options={[
                    { value: 'lower', label: 'abc' },
                    {
                        label: 'Capitals',
                        options: [{ value: 'upper', label: 'ABC' }],
                    },
                ]}
            />
            <Select
                name="owner"
                label="Owner"
                searchable
                searchDebounce={600}
                multiple={multiple}
                optionsLimit={1}
                defaultValue={multiple ? ['grace'] : 'grace'}
                optionLabels={{ ada: ownerLabel, grace: 'Grace Hopper' }}
                options={
                    remote
                        ? async (query, page, signal) =>
                              query === null
                                  ? [{ value: 'ada', label: 'Ada' }]
                                  : search(query, signal)
                        : [
                              { value: 'ada', label: 'Ada' },
                              { value: 'grace', label: 'Grace' },
                          ]
                }
            />
            <button type="button" onClick={() => setOwnerLabel('ada')}>
                Mark Ada unavailable
            </button>
        </main>
    )
}

function MaxItemsExample({ message }: { message?: string }) {
    const [multiple, setMultiple] = useState(true)
    const labels = [
        { value: 'bug', label: 'Bug' },
        { value: 'design', label: 'Design' },
        { value: 'docs', label: 'Docs' },
    ]

    return (
        <main>
            <h1>Issue triage</h1>
            <Select
                name="labels"
                label="Labels"
                multiple
                searchable
                maxItems={2}
                maxItemsMessage={message}
                options={labels}
                defaultValue={['bug']}
            />
            <Select
                name="reviewers"
                label="Reviewers"
                multiple={multiple}
                searchable
                maxItems={1}
                maxItemsMessage="{1} Pick up to :COUNT reviewer.|[2,*] Pick up to :count reviewers."
                options={labels}
                defaultValue={['bug']}
            />
            <button onClick={() => setMultiple(!multiple)}>
                Change reviewer selection mode
            </button>
        </main>
    )
}

const maxItemsKey = 'filament-forms::components.select.max_items_message'
const maxItemsFallback = 'One choice.|At most :count choices.'

if (location.pathname === '/translated') {
    document.documentElement.lang = 'pl'
} else if (location.pathname === '/fallback') {
    document.documentElement.lang = 'ru'
}

function AffixesExample() {
    return (
        <main>
            <Select
                name="labelled"
                native={false}
                label="Labelled"
                options={options}
                defaultValue="draft"
                prefix="Status"
                suffixIcon="heroicon-m-flag"
                suffixIconColor="success"
            />
            <Select
                name="inlineStatus"
                native={false}
                label="Inline status"
                options={options}
                prefixIcon="heroicon-m-magnifying-glass"
                inlinePrefix
            />
            <Select
                name="tags"
                label="Tags"
                options={options}
                defaultValue={['draft', 'published']}
                multiple
                searchable
                prefix="Tags"
                suffix="max 3"
                inlineSuffix
            />
            <Select
                name="invalid"
                native={false}
                label="Invalid"
                options={options}
                prefix="Status"
                error="Choose a status."
            />
        </main>
    )
}

function PlainMultipleExample() {
    const [topics, setTopics] = useState<string | string[] | null>(null)
    const [searchable, setSearchable] = useState(false)
    const [limit, setLimit] = useState(2)

    return (
        <main>
            <button onClick={() => setSearchable(!searchable)}>
                Toggle search
            </button>
            <button onClick={() => setLimit(3)}>Allow three</button>
            <button onClick={() => setLimit(1)}>Allow one</button>
            <Select
                name="topics"
                label="Topics"
                options={[...options, { value: 'archived', label: 'Archived' }]}
                defaultValue={['draft']}
                multiple
                searchable={searchable}
                maxItems={limit}
                extraAttributes={{ 'data-test': 'topics' }}
                onValueChange={setTopics}
            />
            <output aria-label="Topics value">{JSON.stringify(topics)}</output>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(
    location.pathname === '/bound' ? (
        <BoundExample />
    ) : location.pathname === '/plain' ? (
        <PlainMultipleExample />
    ) : location.pathname === '/affixes' ? (
        <AffixesExample />
    ) : location.pathname === '/local' ? (
        <LocalExample />
    ) : location.pathname === '/presentation' ? (
        <PresentationExample />
    ) : location.pathname === '/messages' ? (
        <MessagesExample />
    ) : location.pathname === '/tuning' ? (
        <TuningExample />
    ) : location.pathname === '/max' ? (
        <MaxItemsExample />
    ) : location.pathname === '/max-fallback' ? (
        <TranslationProvider
            locale="ar"
            translations={{ [maxItemsKey]: maxItemsFallback }}
            pluralLocales={{ [maxItemsKey]: 'en' }}
        >
            <MaxItemsExample message={maxItemsFallback} />
        </TranslationProvider>
    ) : location.pathname === '/fallback' ? (
        <TranslationProvider locale="ru" translations={{}}>
            <RemoteExample />
        </TranslationProvider>
    ) : (
        <RemoteExample />
    ),
)
