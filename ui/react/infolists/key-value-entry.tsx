import type { KeyValueEntryProps } from '../../core/contract'
import {
    type EntryComponentProps,
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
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
    const value = rows.length ? (
        <EntryValue
            content={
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
                                <td>
                                    {row.value === null
                                        ? null
                                        : String(row.value)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            }
            cover={layout.label}
            url={url}
            openUrlInNewTab={openUrlInNewTab}
            tooltip={tooltip}
            action={layout.slots?.action}
        />
    ) : (
        <EntryPlaceholder
            placeholder={placeholder}
            url={url}
            openUrlInNewTab={openUrlInNewTab}
            tooltip={emptyTooltip}
        />
    )

    return <EntryLayout {...layout} value={value} />
}
