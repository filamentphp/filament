import {
    Disclosure,
    DisclosurePanel,
    DisclosureScope,
    DisclosureTrigger,
    Schema,
    type SchemaComponent,
} from '@filament-hq/ui/react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
    }
}

const query = new URLSearchParams(location.search)

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/methods">
        <DisclosureScope
            panelId={query.get('panel') ?? 'admin'}
            pageUrl={query.get('page') ?? '/settings'}
        >
            <main style={{ maxWidth: 1100, margin: '0 auto', padding: 24 }}>
                <h1>Workspace settings</h1>
                <Schema schema={window.exampleSchema} />
                <Disclosure
                    componentKey="custom"
                    className="fi-section"
                    collapsed
                >
                    <DisclosureTrigger className="fi-btn">
                        Custom disclosure
                    </DisclosureTrigger>
                    <DisclosurePanel>
                        <input
                            aria-label="Custom value"
                            defaultValue="Retained"
                        />
                    </DisclosurePanel>
                </Disclosure>
            </main>
        </DisclosureScope>
    </MethodsUrlContext.Provider>,
)
