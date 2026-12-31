import { useSyncExternalStore } from 'react'

import type { ColorEntryItem, ColorEntryProps } from '../../core/contract'
import { navigationUrl } from '../action-effects'
import { useClipboard, useFeedbackTooltip } from '../clipboard'
import { withTooltip } from '../tooltip'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
    type EntryComponentProps,
} from './entry'

// Allow only literal colors. `CSS.supports()` alone also accepts `var()` and nested functions.
const colorPattern =
    /^(?:#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|[a-z]+|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([^();:"']*\))$/i

const subscribe = () => () => {}

function ColorSwatch({
    state,
    tooltip,
    copyable: canCopy,
    copyableState,
    copyMessage,
    label,
    linked,
}: ColorEntryItem & { label: string; linked: boolean }) {
    const t = useTranslations()
    const text = String(state ?? '')
    const value = text.trim()
    const copyable = canCopy && value !== ''
    const { copy, feedback } = useClipboard({
        disabled: !copyable,
        copyMessage,
    })
    const [open, setOpen] = useFeedbackTooltip(feedback)
    // Keep the server and first browser render identical until CSS can validate the color.
    const color = useSyncExternalStore(
        subscribe,
        () =>
            colorPattern.test(value) && CSS.supports('color', value)
                ? value
                : undefined,
        () => undefined,
    )
    const name = tooltip?.trim() || color || (linked ? label : undefined)
    const message = feedback || tooltip
    const attributes = {
        className: `fi-in-color-item${copyable ? ' fi-copyable' : ''}`,
        style: { backgroundColor: color },
        onClick: copyable ? () => void copy(copyableState ?? text) : undefined,
    }

    // Inside a link or action the swatch still copies on click, but isn't a second control.
    const swatch =
        copyable && !linked ? (
            <button
                {...attributes}
                type="button"
                aria-label={t('filament::components/copyable.label', {
                    label: color ?? label,
                })}
            />
        ) : (
            <span
                {...attributes}
                role={name ? 'img' : undefined}
                aria-label={name}
                tabIndex={!linked && tooltip?.trim() ? 0 : undefined}
            />
        )

    return (
        <>
            {withTooltip(swatch, message, {
                type: copyable ? 'description' : 'label',
                closeOnPress: !copyable,
                open: copyable ? !!message && open : undefined,
                onOpenChange: setOpen,
            })}
            {copyable && (
                <span
                    role="status"
                    aria-atomic="true"
                    dir="auto"
                    className="fi-clipboard-feedback"
                >
                    {feedback}
                </span>
            )}
        </>
    )
}

export function ColorEntry(props: EntryComponentProps & ColorEntryProps) {
    const { items, state, label, url, openUrlInNewTab, slots } = props
    const linked = navigationUrl(url) !== null || !!slots?.action
    const colors = (
        <span
            className={
                props.wrap === false ? 'fi-in-color' : 'fi-in-color fi-wrapped'
            }
        >
            {(items ?? [props]).map((item, index) => (
                <ColorSwatch
                    key={JSON.stringify([
                        index,
                        item.state,
                        item.copyableState,
                    ])}
                    {...item}
                    label={label}
                    linked={linked}
                />
            ))}
        </span>
    )

    return (
        <EntryLayout
            {...props}
            value={
                !items && state === null ? (
                    <EntryPlaceholder
                        placeholder={props.placeholder}
                        tooltip={props.emptyTooltip}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                    />
                ) : linked ? (
                    <EntryValue
                        content={colors}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                        tooltip={null}
                        action={slots?.action}
                    />
                ) : (
                    colors
                )
            }
        />
    )
}
