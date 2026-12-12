import {
    Badge,
    Button,
    Schema,
    Text,
    useColor,
    type ColorMap,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

const defaults = {
    color: 'gray',
    size: null,
    weight: null,
    badge: false,
} as const

const priorityColors: ColorMap = {
    authored: 'background-color',
    light: [
        {
            'background-color': { shades: [500] },
            color: {
                shades: [100],
                against: 'background-color',
                minContrast: 7,
                fallback: 'neutral',
            },
        },
        {
            'background-color': { shades: [100] },
            color: {
                shades: [900],
                against: 'background-color',
                fallback: 'neutral',
            },
            'outline-color': {
                shades: [500],
                against: 'surface',
                minContrast: 3,
            },
            '--priority-hover': { shades: [100] },
        },
    ],
    dark: [
        {
            'background-color': { shades: [900] },
            color: {
                shades: [100],
                against: 'background-color',
                fallback: 'neutral',
            },
            'outline-color': {
                shades: [500],
                against: 'surface',
                minContrast: 3,
            },
            '--priority-hover': { shades: [900] },
        },
    ],
}

function PriorityLabel({ content }: { content: string }) {
    const reference = useColor('brand', priorityColors)
    return (
        <span ref={reference} className="fi-badge priority-label">
            {content}
        </span>
    )
}

const backgroundColors: ColorMap = {
    authored: 'background-color',
    light: [{ 'background-color': { shades: [500] } }],
    dark: [{ 'background-color': { shades: [500] } }],
}

function BackgroundLabel({
    content,
    alternate,
}: {
    content: string
    alternate: boolean
}) {
    const reference = useColor('brand', backgroundColors)
    return alternate ? (
        <div
            ref={reference}
            className="color-swatch"
            role="img"
            aria-label={content}
        />
    ) : (
        <span
            ref={reference}
            className="color-swatch"
            role="img"
            aria-label={content}
        />
    )
}

const surfaceColors: ColorMap = {
    authored: 'background-color',
    light: [
        {
            'background-color': { shades: [900] },
            '--fi-color-surface': { shades: [900] },
        },
    ],
    dark: [
        {
            'background-color': { shades: [100] },
            '--fi-color-surface': { shades: [100] },
        },
    ],
}

function PublishedSurface() {
    const reference = useColor('brand', surfaceColors)
    return (
        <div ref={reference}>
            <Text {...defaults} color="brand" content="Nested surface label" />
        </div>
    )
}

const invalidMap: ColorMap = {
    authored: 'color',
    light: [{ color: { shades: [500], against: 'color' } }],
    dark: [],
}

const contrastMap: ColorMap = {
    authored: 'color',
    light: [
        {
            'background-color': { shades: ['black'] },
            color: { shades: [100], against: 'background-color' },
        },
        { color: { variable: '--unavailable' } },
    ],
    dark: [],
}

function MapExamples() {
    const [updated, setUpdated] = useState(false)
    const [enabled, setEnabled] = useState(true)
    const invalid = useColor('brand', invalidMap)
    const reference = useColor(enabled ? 'paper' : null, contrastMap)
    return (
        <article>
            <h2>Independent color maps</h2>
            <Button color="fi-button-bg">Conflicting background</Button>
            <Button color="fi-button-color">Conflicting label</Button>
            <Button color="paper" className="aliased-fill">
                Aliased fill
            </Button>
            <Button color="gray" className="exact-gray">
                Exact gray
            </Button>
            <div className="contrast-boundary">
                <Text {...defaults} color="brand" content="Rounded alpha" />
            </div>
            <div className="inherited-ink">
                <Text {...defaults} color="dependent" content="Inherited ink" />
            </div>
            <div className="inherited-palette">
                <Badge color="brand">Stable palette</Badge>
            </div>
            <span ref={invalid}>Circular map</span>
            <span ref={reference} style={{ color: updated ? 'red' : 'blue' }}>
                Authored label on black
            </span>
            <Text
                {...defaults}
                color="dependent"
                content="Dependent surface"
                badge
            />
            <button onClick={() => setUpdated(true)}>
                Update inline color
            </button>
            <button onClick={() => setEnabled(false)}>Release map</button>
        </article>
    )
}

function Example() {
    const [color, setColor] = useState('navy')
    const [badge, setBadge] = useState(true)
    const [visible, setVisible] = useState(true)
    const [repeated, setRepeated] = useState(false)
    const [large, setLarge] = useState(false)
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
                <button onClick={() => setRepeated(!repeated)}>
                    Toggle repeated labels
                </button>
                <button onClick={() => setLarge(!large)}>
                    Toggle label size
                </button>
                <button onClick={() => setVisible(!visible)}>
                    Toggle examples
                </button>
            </nav>
            {visible && (
                <section aria-label="Color examples">
                    <MapExamples />
                    <article>
                        <h2>Component-owned combinations</h2>
                        <PriorityLabel content="Preferred treatment" />
                    </article>
                    <article className="scoped-colors">
                        <h2>Same name, scoped palette</h2>
                        <PriorityLabel content="Scoped treatment" />
                    </article>
                    <article>
                        <h2>Component-published surface</h2>
                        <PublishedSurface />
                    </article>
                    <article className="contextual-colors">
                        <h2>Context-dependent colors</h2>
                        <div className="contextual-first">
                            <BackgroundLabel
                                content="First contextual label"
                                alternate={badge}
                            />
                        </div>
                        <div className="contextual-second">
                            <BackgroundLabel
                                content="Second contextual label"
                                alternate={badge}
                            />
                        </div>
                    </article>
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
                        <h2>Dynamic color choice</h2>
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
                                                color: {
                                                    if: [
                                                        {
                                                            filled: {
                                                                state: 'choice',
                                                            },
                                                        },
                                                        { state: 'choice' },
                                                        { value: null },
                                                    ],
                                                },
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
                        <h2>Adding a scoped color</h2>
                        <Text
                            {...defaults}
                            content="Unknown color"
                            color="unknown"
                        />
                    </article>
                    {repeated && (
                        <article aria-label="Repeated labels">
                            {Array.from({ length: 200 }, (_, index) => (
                                <Text
                                    {...defaults}
                                    key={index}
                                    content={`Customer ${index}`}
                                    color="brand"
                                    size={large ? 'lg' : null}
                                    badge
                                />
                            ))}
                        </article>
                    )}
                </section>
            )}
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Example />)
