import { PanelLayout } from '../panel-layout'
import type { Panel } from '../../core/contract'

export interface DashboardProps {
    panel: Panel
}

export default function Dashboard({ panel }: DashboardProps) {
    return (
        <PanelLayout panel={panel} heading="Dashboard">
            <p className="fi-page-description">
                Welcome to the {panel.brandName} panel.
            </p>
        </PanelLayout>
    )
}
