import type { ComponentType } from 'react'

import type { TimelineEntry, TimelineSourcePage } from '../core/contract'
import { DiscussionControls, DiscussionEntry } from './discussion'
import { ProposalEntry } from './proposals'

export interface TimelineSourceProps {
    component: string
    disabled: boolean
    sourceKey: string
    props: TimelineSourcePage['props']
    refresh: () => Promise<void>
    entryUrl: (id: string) => string
}

export interface TimelineEntryProps extends TimelineSourceProps {
    entry: TimelineEntry
}

export interface TimelineRenderer {
    Controls?: ComponentType<TimelineSourceProps>
    Entry: ComponentType<TimelineEntryProps>
}

export const timelineRenderers = new Map<string, TimelineRenderer>()

timelineRenderers.set('discussion', {
    Controls: DiscussionControls,
    Entry: DiscussionEntry,
})

timelineRenderers.set('proposals', { Entry: ProposalEntry })

export function timelineEntryUrl(
    component: string,
    source: string,
    id: string,
) {
    const url = new URL(window.location.href)
    url.hash = new URLSearchParams({
        timeline: component,
        source,
        entry: id,
    }).toString()
    return url.href
}
