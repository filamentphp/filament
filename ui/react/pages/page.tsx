import type { Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { DisclosureScope } from '../disclosure'
import { PanelLayout } from '../panel-layout'
import { Schema } from '../schema'

export interface PageProps {
    panel: Panel
    page: PageData
}

/** Every panel page: the panel's layout around the page's schema. */
export default function Page({ panel, page }: PageProps) {
    return (
        <PanelLayout panel={panel} page={page}>
            <MethodsUrlContext.Provider
                key={page.methodsUrl}
                value={page.methodsUrl}
            >
                <DisclosureScope panelId={panel.id} pageUrl={page.methodsUrl}>
                    <Schema schema={page.schema} layout={page.schemaLayout} />
                </DisclosureScope>
            </MethodsUrlContext.Provider>
        </PanelLayout>
    )
}
