import type { Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { Colors } from '../colors'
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
        <PanelLayout panel={panel} heading={page.title}>
            <MethodsUrlContext.Provider value={page.methodsUrl}>
                <DisclosureScope panelId={panel.id} pageUrl={page.methodsUrl}>
                    <Colors registrations={page.colors ?? []}>
                        <Schema
                            schema={page.schema}
                            columns={page.schemaColumns}
                        />
                    </Colors>
                </DisclosureScope>
            </MethodsUrlContext.Provider>
        </PanelLayout>
    )
}
