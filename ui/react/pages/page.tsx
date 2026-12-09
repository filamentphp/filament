import type { Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { Colors } from '../colors'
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
                <Colors registrations={page.colors ?? []}>
                    <Schema schema={page.schema} columns={page.schemaColumns} />
                </Colors>
            </MethodsUrlContext.Provider>
        </PanelLayout>
    )
}
