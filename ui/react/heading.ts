import { createContext, useContext } from 'react'

import type { HeadingLevel } from '../core/contract'

/** The first heading level available to the components in this schema. */
export const RootHeadingLevel = createContext(2)

const headings = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as const

/** Resolve the heading tag without using arbitrary expression results as element names. */
export function useHeading(override?: HeadingLevel) {
    const inherited = useContext(RootHeadingLevel)
    const level =
        override === undefined ? inherited : headings.indexOf(override) + 1 || 2
    return { Heading: headings[level - 1] ?? 'p', level }
}
