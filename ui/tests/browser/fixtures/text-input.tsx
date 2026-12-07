import { TextInput } from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { useState } from 'react'
import { createRoot } from 'react-dom/client'

function Example() {
    const [type, setType] = useState<'password' | 'text'>('password')
    const [revealable, setRevealable] = useState(true)
    const [value, setValue] = useState('controlled default')
    const [lastChange, setLastChange] = useState('')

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
            <form>
                <TextInput
                    name="uncontrolled"
                    label="Uncontrolled"
                    defaultValue="original default"
                    type={type}
                    revealable={revealable}
                    onValueChange={setLastChange}
                />
                <TextInput
                    name="empty"
                    label="Initially empty"
                    type={type}
                    revealable={revealable}
                />
                <TextInput
                    name="controlled"
                    label="Controlled"
                    type={type}
                    revealable={revealable}
                    value={value}
                    onValueChange={setValue}
                />
                <button type="reset">Reset</button>
            </form>
            <output aria-label="Last change">{lastChange}</output>
        </main>
    )
}

createRoot(document.getElementById('root')!).render(<Example />)
