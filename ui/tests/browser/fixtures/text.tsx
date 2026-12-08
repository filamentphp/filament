import { createRoot } from 'react-dom/client'

import type {
    Color,
    Expression,
    SchemaComponent,
    TextSize,
    TextWeight,
} from '../../../core/contract'
import { Schema, Select, Text } from '../../../react'

const defaults = {
    color: 'gray',
    size: 'sm',
    weight: 'normal',
    badge: false,
} as const
const sizes: TextSize[] = ['xs', 'sm', 'md', 'lg', 'xl']
const weights: TextWeight[] = ['normal', 'medium', 'semibold', 'bold']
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
        props: { state: { status: 'draft' }, submitLabel: 'Save' },
        schema: [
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
        ],
    },
]

createRoot(document.getElementById('root')!).render(
    <main>
        <h1>Text colors</h1>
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
