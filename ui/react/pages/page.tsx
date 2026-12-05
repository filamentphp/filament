import type { Page as PageData, Panel } from '../../core/contract'
import { PanelLayout } from '../panel-layout'
import { Schema } from '../schema'

export interface PageProps {
    panel: Panel
    page: PageData
}

// Every panel page: the panel's layout around the page's schema.
export default function Page({ panel, page }: PageProps) {
    return (
        <PanelLayout panel={panel} heading={page.title}>
            <Schema schema={page.schema} />
        </PanelLayout>
    )
}
