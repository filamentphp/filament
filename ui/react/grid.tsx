import {
    createContext,
    type CSSProperties,
    type ReactNode,
    useMemo,
    useState,
} from 'react'

import type {
    FormValue,
    GridPlacement,
    GridProps,
    GridSetting,
    Responsive,
    SchemaLayout,
} from '../core/contract'
import { evaluate, isGridExpression } from '../core/expression'
import type { ComponentRendererContext } from './components'
import { withAttributes } from './input-attributes'

export const Grid = Object.assign(
    (
        { extraAttributes }: GridProps,
        { children }: ComponentRendererContext,
    ) => (
        <div {...withAttributes(extraAttributes, { className: 'fi-sc-grid' })}>
            {children}
        </div>
    ),
    { layoutOnly: true, hideWhenEmpty: true },
)

type Position = { placement: GridPlacement; values?: Record<string, FormValue> }

export const GridItemContext = createContext<{
    initial: GridPlacement
    update: (position: Position) => void
} | null>(null)

// A form and its portalled actions place their outer cells using the form's own draft.
export function LiveGridItem({
    initial,
    children,
}: {
    initial: GridPlacement
    children: (
        placement: GridPlacement,
        values?: Record<string, FormValue>,
    ) => ReactNode
}) {
    const [position, update] = useState<Position>()
    const context = useMemo(
        () => ({
            initial,
            update({ placement, values }: Position) {
                const { columnSpan, columnStart, columnOrder } = placement
                const draft = [columnSpan, columnStart, columnOrder].some(
                    Array.isArray,
                )
                    ? values
                    : undefined
                update((previous) =>
                    (previous?.placement ?? initial) === placement &&
                    previous?.values === draft
                        ? previous
                        : { placement, values: draft },
                )
            },
        }),
        [initial],
    )
    return (
        <GridItemContext.Provider value={context}>
            {children(position?.placement ?? initial, position?.values)}
        </GridItemContext.Provider>
    )
}

export const breakpoints = ['default', 'sm', 'md', 'lg', 'xl', '2xl'] as const

const gridBreakpoints = [
    ...breakpoints.slice(1),
    '@3xs',
    '@2xs',
    '@xs',
    '@sm',
    '@md',
    '@lg',
    '@xl',
    '@2xl',
    '@3xl',
    '@4xl',
    '@5xl',
    '@6xl',
    '@7xl',
    '!@sm',
    '!@md',
    '!@lg',
    '!@xl',
    '!@2xl',
] as const

/** CSS selects the last matching breakpoint independently for each grid setting. */
export function gridStyle(
    {
        columns,
        columnSpan,
        columnStart,
        columnOrder,
    }: Pick<SchemaLayout, 'columns'> & GridPlacement,
    values: Record<string, FormValue> = {},
): CSSProperties | undefined {
    if (!columns && !columnSpan && !columnStart && !columnOrder) return

    const style: Record<string, string> = {}

    function apply(
        name: string,
        setting: GridSetting<number | 'full'>,
        fallback?: string,
    ) {
        const map: Responsive<number | 'full'> = Array.isArray(setting)
            ? Object.assign(
                  {},
                  ...setting.map((part) =>
                      isGridExpression(part) ? evaluate(part, values) : part,
                  ),
              )
            : setting
        const value = (count: number | 'full') =>
            count === 'full' ? 'var(--filament-grid-columns)' : String(count)
        let current = map.default == null ? fallback : value(map.default)
        for (const breakpoint of gridBreakpoints) {
            const count = map[breakpoint]
            if (count == null) continue

            // Unmatched queries leave the multiplier undefined, so var() falls back to the previous value.
            const suffix = breakpoint
                .replace('!@', 'fallback-')
                .replace('@', 'container-')
            const property = `--filament-grid-${name}-${suffix}`
            style[property] =
                `calc(var(--filament-grid-at-${suffix}) * ${value(count)})`
            current = current
                ? `var(${property}, ${current})`
                : `var(${property})`
        }
        if (current) style[`--filament-grid-${name}`] = current
    }

    if (columns) apply('columns', columns, '1')
    if (columnSpan) apply('span', columnSpan, '1')
    if (columnStart) apply('start', columnStart)
    if (columnOrder) apply('order', columnOrder, '0')

    return style as CSSProperties
}
