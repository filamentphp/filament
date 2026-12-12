import type { ReactNode } from 'react'

import type { EntryProps } from '../core/contract'
import { Entry } from './entry'

/** Displays a labelled value as plain text. */
export function TextEntry(
    props: EntryProps & {
        children?: ReactNode
        slots?: Record<string, ReactNode>
    },
) {
    return <Entry {...props} renderValue={String} />
}
