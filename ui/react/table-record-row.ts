import { mergeProps } from '@ui-sdk/react/primitive'
import { type Ref, useMemo } from 'react'

import type { ColorMap } from '../core/colors'
import type { TableProps } from '../core/contract'
import { useColor } from './colors'
import { withAttributes } from './input-attributes'

const recordColors: ColorMap = {
    authored: '--fi-ta-record-color',
    light: [
        { '--fi-ta-record-color': { shades: [500, 400, 600] } },
        { '--fi-ta-record-color': { shades: 'ascending' } },
    ],
    dark: [
        { '--fi-ta-record-color': { shades: [400, 500, 300] } },
        { '--fi-ta-record-color': { shades: 'descending' } },
    ],
}

/** Adds a record's color, stripe and extra attributes to the props of its row element. */
export function useRecordRowProps(
    record: TableProps['records'][number],
    striped: boolean,
    ref?: Ref<HTMLElement>,
) {
    const color = useColor(record.color, recordColors)
    const references = useMemo(
        () => mergeProps({ ref: color }, { ref }),
        [color, ref],
    )
    return <Props extends { className: string }>(props: Props): Props =>
        withAttributes(record.extraAttributes, {
            ...props,
            ...references,
            className: [
                props.className,
                record.color && 'fi-color',
                striped && 'fi-striped',
            ]
                .filter(Boolean)
                .join(' '),
        })
}
