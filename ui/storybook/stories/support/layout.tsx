import type { ReactNode } from 'react'

/** One labelled row of variations, for side-by-side comparisons. */
export function Row({
    label,
    children,
}: {
    label: string
    children: ReactNode
}) {
    return (
        <div className="story-row">
            <span className="story-label">{label}</span>
            {children}
        </div>
    )
}

export function Rows({ children }: { children: ReactNode }) {
    return <div className="story-rows">{children}</div>
}

/** Filament's semantic colors. */
export const colors = [
    'primary',
    'gray',
    'success',
    'info',
    'warning',
    'danger',
]

export const capitalize = (value: string) =>
    value[0].toUpperCase() + value.slice(1)

/** Text controls for props that default to `null`, which Storybook would otherwise edit as objects. */
export const textControls = (...names: string[]) =>
    Object.fromEntries(
        names.map((name) => [name, { control: 'text' as const }]),
    )
