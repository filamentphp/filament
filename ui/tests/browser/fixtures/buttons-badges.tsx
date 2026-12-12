import { Badge, Button, TextInput } from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

const colors = [
    ['gray', 'Neutral'],
    ['primary', 'Primary'],
    ['success', 'Success'],
    ['info', 'Info'],
    ['warning', 'Warning'],
    ['danger', 'Danger'],
    ['navy', 'Navy · exact'],
    ['orchid', 'Orchid · pair'],
    ['brand', 'Brand · Tailwind Indigo'],
    ['violet', 'Tailwind Violet'],
    ['ocean', 'Ocean · full palette'],
    ['copper', 'Copper · sparse palette'],
    ['mint', 'Mint · nonstandard shades'],
    ['stonework', 'Stone · limited palette'],
    ['citron', 'Citron · neutral fallback'],
    ['glass', 'Glass · alpha'],
]

function Arrow() {
    return (
        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path
                d="M4 10h12m-5-5 5 5-5 5"
                stroke="currentColor"
                strokeWidth="1.5"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    )
}

function Preview() {
    const [dark, setDark] = useState(false)
    const [rightToLeft, setRightToLeft] = useState(false)
    const [clicks, setClicks] = useState(0)
    const [complete, setComplete] = useState(false)
    const [selectedColor, setSelectedColor] = useState('ocean')
    return (
        <main dir={rightToLeft ? 'rtl' : 'ltr'}>
            <header>
                <div>
                    <p className="preview-eyebrow">
                        FILAMENT / COMPONENT STUDY
                    </p>
                    <h1>Color, with intent.</h1>
                    <p>
                        Buttons and passive badges. Real components,
                        stylesheet-owned palettes.
                    </p>
                </div>
                <div className="preview-controls">
                    <Button
                        color="gray"
                        variant="outlined"
                        aria-pressed={rightToLeft}
                        onClick={() => setRightToLeft(!rightToLeft)}
                    >
                        RTL
                    </Button>
                    <Button
                        color="gray"
                        variant="outlined"
                        aria-pressed={dark}
                        onClick={() => {
                            document.documentElement.classList.toggle(
                                'dark',
                                !dark,
                            )
                            setDark(!dark)
                        }}
                    >
                        {dark ? 'Light mode' : 'Dark mode'}
                    </Button>
                </div>
            </header>
            <section className="preview-card" aria-labelledby="matrix-title">
                <div className="preview-section-heading">
                    <h2 id="matrix-title">The palette library</h2>
                    <span>{colors.length} colors · 3 treatments</span>
                </div>
                <p>
                    Blue is the default primary; warning stays amber. Gray and
                    outlined buttons use quiet hover fills. Dark-mode colors
                    keep their deeper surfaces. Exact colors stay authored;
                    outlines preserve the authored foreground.
                </p>
                <div className="preview-matrix">
                    <div className="preview-column-heading">Color source</div>
                    <div className="preview-column-heading">Solid button</div>
                    <div className="preview-column-heading">
                        Outlined button
                    </div>
                    <div className="preview-column-heading">Passive badge</div>
                    {colors.map(([color, label]) => (
                        <div
                            className="preview-color-row"
                            key={color}
                            data-color-row={color}
                        >
                            <div className="preview-color-name">
                                {label}
                                <code>{color}</code>
                            </div>
                            <div>
                                <Button
                                    color={color}
                                    onClick={() =>
                                        setClicks((count) => count + 1)
                                    }
                                >
                                    View details <Arrow />
                                </Button>
                            </div>
                            <div>
                                <Button
                                    color={color}
                                    variant="outlined"
                                    onClick={() =>
                                        setClicks((count) => count + 1)
                                    }
                                >
                                    View details <Arrow />
                                </Button>
                            </div>
                            <div>
                                <Badge color={color}>In progress</Badge>
                            </div>
                        </div>
                    ))}
                </div>
                <p className="preview-note">
                    Authored outlines stay exact, even when too pale in light
                    mode or too dark in dark mode. These conflicts are
                    diagnosed, never silently recolored.
                </p>
                <p role="status" className="preview-note">
                    Actions taken: {clicks}
                </p>
            </section>
            <div className="preview-grid">
                <section
                    className="preview-card"
                    aria-labelledby="states-title"
                >
                    <h2 id="states-title">Size & action states</h2>
                    <div className="preview-row">
                        <Button size="sm">Small</Button>
                        <Button>Default</Button>
                        <Button size="lg">Large</Button>
                    </div>
                    <div className="preview-row">
                        <Button disabled>Disabled</Button>
                        <Button variant="outlined" disabled>
                            Disabled outline
                        </Button>
                        <Button disabled focusableWhenDisabled>
                            Focusable disabled
                        </Button>
                    </div>
                    <div className="preview-row">
                        <Button
                            color="success"
                            onClick={async () => {
                                setComplete(false)
                                await new Promise((resolve) =>
                                    setTimeout(resolve, 1800),
                                )
                                setComplete(true)
                            }}
                            pendingAnnouncement="Saving changes"
                        >
                            {(state) =>
                                state.pending ? 'Saving…' : 'Save changes'
                            }
                        </Button>
                        <Button
                            variant="outlined"
                            render={<a href="#context-title" />}
                        >
                            Go to example <Arrow />
                        </Button>
                        <Button color="paper">
                            Invitations <Badge color="frost">12</Badge>
                        </Button>
                    </div>
                    <p role="status">
                        {complete
                            ? 'Changes saved.'
                            : 'Try the save action to inspect its pending state.'}
                    </p>
                    <Button
                        color="danger"
                        variant="outlined"
                        onClick={() =>
                            Promise.reject(new Error('Preview failure'))
                        }
                    >
                        {(state) =>
                            state.error ? 'Retry action' : 'Simulate failure'
                        }
                    </Button>
                </section>
                <section
                    className="preview-card"
                    aria-labelledby="content-title"
                >
                    <h2 id="content-title">Content & composition</h2>
                    <div className="preview-row">
                        <Badge color="success">Published</Badge>
                        <Badge color="warning">Awaiting review</Badge>
                        <Badge>128</Badge>
                    </div>
                    <div className="preview-row">
                        <Button color="ocean">
                            <Arrow /> Continue
                        </Button>
                        <Button color="ocean" aria-label="Next page">
                            <Arrow />
                        </Button>
                    </div>
                    <div className="preview-narrow">
                        <Button color="copper">
                            A longer action label that can wrap comfortably
                        </Button>
                        <Badge color="copper">
                            A deliberately long status label for a narrow
                            container
                        </Badge>
                    </div>
                </section>
            </div>
            <section className="preview-card" aria-labelledby="context-title">
                <div className="preview-section-heading">
                    <h2 id="context-title">In context</h2>
                    <Badge color="success">Ready to publish</Badge>
                </div>
                <p>
                    A quiet surface next to the existing field and typography
                    system.
                </p>
                <div className="preview-context">
                    <TextInput
                        name="title"
                        label="Project name"
                        defaultValue="Autumn collection"
                    />
                    <div className="preview-context-actions">
                        <label htmlFor="preview-color">Action color</label>
                        <select
                            id="preview-color"
                            value={selectedColor}
                            onChange={(event) =>
                                setSelectedColor(event.target.value)
                            }
                        >
                            {colors.map(([color, label]) => (
                                <option key={color} value={color}>
                                    {label}
                                </option>
                            ))}
                        </select>
                        <div className="preview-row">
                            <Button color={selectedColor}>
                                Publish project
                            </Button>
                            <Button color={selectedColor} variant="outlined">
                                Save draft
                            </Button>
                            <Badge color={selectedColor}>Draft</Badge>
                        </div>
                    </div>
                </div>
            </section>
            <footer>
                Keyboard focus, hover and press states are live. Authored
                contrast limitations are reported in the browser console.
            </footer>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Preview />)
