import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'

import type { KeyValueEntryProps } from '../../core/contract'
import {
    type EntryComponentProps,
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
    isSafeUrl,
} from './entry'

type KeyValueEntryComponentProps = EntryComponentProps &
    Omit<KeyValueEntryProps, keyof EntryComponentProps>

/** Displays named values as a table, with each key as its value's row header. */
export function KeyValueEntry({
    state: _state,
    placeholder,
    tooltip,
    emptyTooltip,
    url,
    openUrlInNewTab,
    keyLabel,
    valueLabel,
    rows,
    ...layout
}: KeyValueEntryComponentProps) {
    const action = layout.slots?.action
    const table = (
        <table className="fi-in-key-value" aria-label={layout.label}>
            <thead>
                <tr>
                    <th scope="col">{keyLabel}</th>
                    <th scope="col">{valueLabel}</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((row, index) => (
                    <tr key={index}>
                        <th scope="row">{row.key}</th>
                        <td>{row.value === null ? null : String(row.value)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    )

    // An action's own wrapper has no size, so the whole table triggers the entry's tooltip.
    const tableTooltip = !isSafeUrl(url) && !!action && !!tooltip?.trim()
    // A link or action covers the table instead of wrapping it, since a button hides a table's rows and headers from screen readers.
    const covered = (
        <div className="fi-in-key-value-ctn">
            {table}
            <EntryValue
                content={<span className="fi-sr-only">{layout.label}</span>}
                url={url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tableTooltip ? null : tooltip}
                action={action}
            />
        </div>
    )
    const value = !rows.length ? (
        <EntryPlaceholder
            placeholder={placeholder}
            url={url}
            openUrlInNewTab={openUrlInNewTab}
            tooltip={emptyTooltip}
        />
    ) : tableTooltip ? (
        <Tooltip type="description">
            <TooltipTrigger render={covered} />
            <TooltipContent className="fi-tooltip" render={<span />}>
                {tooltip}
            </TooltipContent>
        </Tooltip>
    ) : isSafeUrl(url) || action ? (
        covered
    ) : (
        <EntryValue
            content={table}
            url={null}
            openUrlInNewTab={false}
            tooltip={tooltip}
        />
    )

    return <EntryLayout {...layout} value={value} />
}
