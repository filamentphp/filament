import {
    Colors,
    Schema,
    Text,
    type ColorRegistration,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

const registrations: ColorRegistration[] = [
    { name: 'navy', format: 'single' },
    { name: 'authored', format: 'pair' },
    { name: 'brand', format: 'palette', shades: [900, 100, 500] },
    { name: 'insufficient', format: 'palette', shades: [500] },
    { name: 'missing', format: 'single' },
    { name: 'alpha', format: 'single' },
]

const defaults = {
    color: 'gray',
    size: null,
    weight: null,
    badge: false,
} as const

function Example() {
    const [color, setColor] = useState('navy')
    const [badge, setBadge] = useState(true)
    return (
        <main>
            <h1>Shared colors</h1>
            <p>
                Stylesheet values, measured labels, preserved authored colors.
            </p>
            <nav aria-label="Preview settings">
                <button
                    onClick={() =>
                        document.documentElement.classList.toggle('dark')
                    }
                >
                    Toggle mode
                </button>
                <button
                    onClick={() =>
                        setColor(color === 'navy' ? 'insufficient' : 'navy')
                    }
                >
                    Change color
                </button>
                <button onClick={() => setColor('gray')}>Clear color</button>
                <button onClick={() => setBadge(!badge)}>Toggle badge</button>
            </nav>
            <Colors registrations={registrations}>
                <section aria-label="Color examples">
                    <article>
                        <h2>Exact navy surface</h2>
                        <Text
                            {...defaults}
                            content="Navy stays navy"
                            color="navy"
                            badge
                        />
                    </article>
                    <article>
                        <h2>Measured palette</h2>
                        <Text
                            {...defaults}
                            content="Measured brand text"
                            color="brand"
                        />
                    </article>
                    <article>
                        <h2>No passing palette shade</h2>
                        <Text
                            {...defaults}
                            content="Checked neutral label"
                            color="insufficient"
                            badge
                        />
                    </article>
                    <article>
                        <h2>Authored pair, preserved with diagnostic</h2>
                        <Text
                            {...defaults}
                            content="Authored low contrast"
                            color="authored"
                        />
                    </article>
                    <article>
                        <h2>Known alpha over declared surface</h2>
                        <Text
                            {...defaults}
                            content="Composited label"
                            color="alpha"
                            badge
                        />
                    </article>
                    <article>
                        <h2>Missing CSS falls back to ordinary text</h2>
                        <Text
                            {...defaults}
                            content="Missing token"
                            color="missing"
                        />
                    </article>
                    <article>
                        <h2>Dynamic registered choice</h2>
                        <Text
                            {...defaults}
                            content="Dynamic label"
                            color={color}
                            badge={badge}
                            size="lg"
                            weight="bold"
                        />
                    </article>
                    <article>
                        <h2>Schema expressions use the same renderer</h2>
                        <Schema
                            schema={[
                                {
                                    type: 'form',
                                    key: 'colors',
                                    props: {
                                        state: { choice: 'navy' },
                                        submitActionLabel: 'Submit',
                                    },
                                    schema: [
                                        {
                                            type: 'text-input',
                                            key: 'colors.choice',
                                            props: {
                                                name: 'choice',
                                                label: 'Expression color',
                                                helperText: null,
                                                required: false,
                                                disabled: false,
                                                live: null,
                                                type: 'text',
                                                placeholder: null,
                                                prefix: null,
                                                suffix: null,
                                                maxLength: null,
                                                revealable: false,
                                            },
                                        },
                                        {
                                            type: 'text',
                                            props: {
                                                ...defaults,
                                                content: 'Expression label',
                                            },
                                            expressions: {
                                                color: { state: 'choice' },
                                                badge: { value: true },
                                            },
                                        },
                                    ],
                                },
                            ]}
                        />
                    </article>
                    <article>
                        <h2>Escaped content, no control semantics</h2>
                        <Text
                            {...defaults}
                            content="<script>not executable</script>"
                            color="navy"
                            badge
                        />
                    </article>
                    <article>
                        <h2>Unregistered names are not applied</h2>
                        <Text
                            {...defaults}
                            content="Unknown color"
                            color="unknown"
                        />
                    </article>
                </section>
            </Colors>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Example />)
