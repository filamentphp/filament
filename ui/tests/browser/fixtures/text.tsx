import { createRoot, hydrateRoot } from 'react-dom/client'
import { renderToString } from 'react-dom/server.browser'

import type {
    Color,
    Expression,
    SchemaComponent,
    TextSize,
    FontWeight,
} from '../../../core/contract'
import {
    Badge,
    sanitizeRichContent,
    Schema,
    Select,
    Text,
} from '../../../react'

const defaults = {
    color: 'gray',
    size: null,
    weight: null,
    badge: false,
} as const
const sizes: TextSize[] = ['xs', 'sm', 'md', 'lg', 'xl']
const weights: FontWeight[] = [
    'thin',
    'extralight',
    'light',
    'normal',
    'medium',
    'semibold',
    'bold',
    'extrabold',
    'black',
]
const colors: Color[] = [
    'gray',
    'primary',
    'success',
    'info',
    'warning',
    'danger',
]
const published: Expression = {
    eq: [{ state: 'status' }, { value: 'published' }],
}
const schema: SchemaComponent[] = [
    {
        type: 'form',
        key: 'publication',
        props: { state: { status: 'draft' }, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'text',
                props: {
                    ...defaults,
                    content: 'Recovery code',
                    fontFamily: 'mono',
                    tooltip: 'Your secret recovery code',
                    copyable: true,
                    copyMessage: 'Code copied',
                    copyMessageDuration: 1500,
                },
                expressions: {
                    fontFamily: {
                        if: [
                            { eq: [{ state: 'status' }, { value: 'invalid' }] },
                            { value: 'mono fi-injected-family' },
                            { value: 'mono' },
                        ],
                    },
                },
            },
            {
                type: 'text',
                props: {
                    ...defaults,
                    content: 'Needs review',
                    color: 'warning',
                    badge: true,
                    icon: 'heroicon-exclamation-triangle',
                    iconPosition: 'after',
                    iconSize: 'md',
                },
            },
            {
                type: 'text',
                props: {
                    ...defaults,
                    content: 'Ordinary with icon',
                    icon: 'heroicon-exclamation-triangle',
                },
            },
            {
                type: 'text-input',
                key: 'publication.status',
                props: {
                    name: 'status',
                    label: 'Status',
                    helperText: null,
                    required: false,
                    disabled: false,
                    live: null,
                    type: 'text',
                    placeholder: null,
                    prefix: null,
                    suffix: null,
                    maxLength: null,
                },
            },
            {
                type: 'text',
                props: {
                    ...defaults,
                    content: 'Not published yet',
                    color: 'warning',
                    size: 'xs',
                    weight: 'medium',
                },
                expressions: {
                    content: {
                        if: [
                            published,
                            { value: 'Ready for readers' },
                            { value: 'Not published yet' },
                        ],
                    },
                    color: {
                        if: [
                            published,
                            { value: 'success' },
                            { value: 'warning' },
                        ],
                    },
                    size: { if: [published, { value: 'xl' }, { value: 'xs' }] },
                    weight: {
                        if: [
                            published,
                            { value: 'semibold' },
                            { value: 'medium' },
                        ],
                    },
                    badge: published,
                },
                hiddenWhen: { eq: [{ state: 'status' }, { value: 'hidden' }] },
            },
            {
                type: 'text',
                props: { ...defaults, content: 'Expression styling' },
                expressions: {
                    color: {
                        if: [
                            { eq: [{ state: 'status' }, { value: 'invalid' }] },
                            { value: 'gray fi-injected-color' },
                            { value: 'success' },
                        ],
                    },
                    size: {
                        if: [
                            { eq: [{ state: 'status' }, { value: 'invalid' }] },
                            { value: 'lg fi-injected-size' },
                            { value: 'lg' },
                        ],
                    },
                    weight: {
                        if: [
                            { eq: [{ state: 'status' }, { value: 'invalid' }] },
                            { value: 'normal fi-injected-weight' },
                            { value: 'semibold' },
                        ],
                    },
                },
            },
        ],
    },
]

const notes = sanitizeRichContent(
    '## Delivery\n\n**Ada** &amp; Sam<br>Monday\n\n- [View order](/orders)\n- Paid',
    { markdown: true, links: false },
)
const notice = sanitizeRichContent(
    '<p><strong class="notice" style="display:none" aria-hidden="true" data-test="notice">New</strong> <a href="/help" target="_blank">Help</a> <a href="mailto:team@example.com"><em>Email</em></a> <button>Close</button><script>ignored</script></p>',
    { inline: true },
)
const policy = {
    html: '<p>Read <a href="#terms"><strong>terms</strong></a></p><p>Fees &amp; taxes</p>',
    plain: 'Read terms Fees & taxes',
}

const server = document.createElement('div')
document.body.prepend(server)
const terms = <Text {...defaults} content={policy} />
server.innerHTML = renderToString(terms)
server.dataset.fallback = server.textContent
hydrateRoot(server, terms, {
    onRecoverableError(error) {
        server.dataset.fallback = String(error)
    },
})

createRoot(document.getElementById('root')!).render(
    <main>
        <h1>Text colors</h1>
        <article
            aria-label={notes.plain}
            dangerouslySetInnerHTML={{ __html: notes.html }}
        />
        <Text
            {...defaults}
            content={{
                html: '<a href="/help"><img alt="Help"></a>',
                plain: '',
            }}
        />
        <Text {...defaults} content="" copyable />
        <Text
            {...defaults}
            content={{ html: '<strong> </strong>', plain: '' }}
            copyable
        />
        <Text {...defaults} content={policy} badge />
        <Text {...defaults} content={policy} copyable />
        <aside
            aria-label={notice.plain}
            dangerouslySetInnerHTML={{ __html: notice.html }}
        />
        <section className="fi-section">
            <div className="fi-section-content">
                {colors.map((color) => (
                    <Text
                        {...defaults}
                        key={color}
                        content={color}
                        color={color}
                    />
                ))}
                {colors.map((color) => (
                    <Text
                        {...defaults}
                        key={color}
                        content={`${color} badge`}
                        color={color}
                        badge
                    />
                ))}
                <Badge color="success">Standalone success</Badge>
                {sizes.map((size) => (
                    <Text
                        {...defaults}
                        key={size}
                        content={`Size ${size}`}
                        size={size}
                        badge
                    />
                ))}
                {weights.map((weight) => (
                    <Text
                        {...defaults}
                        key={weight}
                        content={`Weight ${weight}`}
                        weight={weight}
                        badge
                    />
                ))}
                <Text
                    {...defaults}
                    content={
                        'Publication status: ' +
                        'AwaitingEditorialApproval'.repeat(10)
                    }
                    badge
                />
                <Text
                    {...defaults}
                    content={'<button>Escaped content</button>'}
                    color="info"
                    badge
                />
                <Text
                    {...defaults}
                    content="Invalid styling"
                    color={'gray fi-injected-color' as Color}
                    size={'lg fi-injected-size' as TextSize}
                    weight={'normal fi-injected-weight' as FontWeight}
                />
                <Schema schema={schema} />
                <Select
                    name="contributors"
                    label="Contributors"
                    multiple
                    defaultValue={['ada', 'grace']}
                    options={[
                        { value: 'ada', label: 'Ada', disabled: false },
                        { value: 'grace', label: 'Grace', disabled: false },
                    ]}
                />
            </div>
        </section>
    </main>,
)
