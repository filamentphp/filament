import { type MouseEvent, useContext } from 'react'

import type { ColorColumnItem, ColorColumnProps } from '../core/contract'
import { useClipboard, useFeedbackTooltip } from './clipboard'
import { useCssColor } from './css-color'
import { CellContext } from './editable-column'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

/** A color cell's values, without the names of its copy buttons, for naming its row. */
export function colorColumnLabel({ items, ...props }: ColorColumnProps) {
    return (items ?? [props])
        .flatMap(({ state }) => (state?.trim() ? [state.trim()] : []))
        .join(', ')
}

/** Displays a cell's color, or list of colors, as swatches. */
export function ColorColumn({
    items,
    placeholder,
    emptyTooltip,
    wrap = false,
    ...props
}: ColorColumnProps) {
    const cell = useContext(CellContext)
    // Inside the cell's own link or action, swatches only show their color.
    const phrasing = !!cell?.target
    const activateRow = phrasing ? undefined : cell?.activateRow

    if (!items && !props.state?.trim()) {
        if (!placeholder?.trim()) return null
        const tooltip = phrasing ? null : emptyTooltip

        return (
            <span className="fi-ta-color">
                {withTooltip(
                    <span
                        className="fi-ta-placeholder"
                        tabIndex={tooltip?.trim() ? 0 : undefined}
                        onClick={
                            tooltip?.trim() && activateRow
                                ? (event: MouseEvent<HTMLElement>) =>
                                      activateRow(event.currentTarget)
                                : undefined
                        }
                    >
                        {placeholder}
                    </span>,
                    tooltip,
                )}
            </span>
        )
    }

    return (
        <span
            className={['fi-ta-color', wrap && 'fi-wrapped']
                .filter(Boolean)
                .join(' ')}
        >
            {(items ?? [props]).map((item, index) => (
                <ColorSwatch
                    key={index}
                    {...item}
                    phrasing={phrasing}
                    activateRow={activateRow}
                />
            ))}
        </span>
    )
}

function ColorSwatch({
    state,
    tooltip: itemTooltip,
    copyable: canCopy = false,
    copyableState,
    copyMessage,
    phrasing,
    activateRow,
}: ColorColumnItem & {
    phrasing: boolean
    activateRow?: (trigger: HTMLElement) => void
}) {
    const t = useTranslations()
    const value = state?.trim() ?? ''
    const color = useCssColor(value)
    const copyable = canCopy && !phrasing && value !== ''
    const tooltip = phrasing ? null : itemTooltip?.trim() || null
    const { copy, feedback } = useClipboard({
        disabled: !copyable,
        copyMessage,
    })
    const [open, setOpen] = useFeedbackTooltip(feedback)
    const className = ['fi-ta-color-item', copyable && 'fi-copyable']
        .filter(Boolean)
        .join(' ')
    const style = color ? { backgroundColor: color } : undefined

    if (copyable) {
        return (
            <>
                {withTooltip(
                    <button
                        type="button"
                        className={className}
                        style={style}
                        aria-label={t('filament::components/copyable.label', {
                            label: value,
                        })}
                        onClick={() => void copy(copyableState ?? value)}
                    />,
                    feedback || tooltip,
                    {
                        type: 'description',
                        closeOnPress: false,
                        open: !!(feedback || tooltip) && open,
                        onOpenChange: setOpen,
                    },
                )}
                <span
                    role="status"
                    aria-atomic="true"
                    dir="auto"
                    className="fi-clipboard-feedback"
                >
                    {feedback}
                </span>
            </>
        )
    }

    // Without a valid color, the tooltip names the swatch, and inside the
    // cell's own link or action, the value names it so the link has a name.
    const name = color ?? (phrasing && value ? value : undefined)

    return withTooltip(
        <span
            className={className}
            style={style}
            role={name || tooltip ? 'img' : undefined}
            aria-label={name}
            aria-hidden={name || tooltip ? undefined : true}
            tabIndex={tooltip ? 0 : undefined}
            onClick={
                tooltip && activateRow
                    ? (event: MouseEvent<HTMLElement>) =>
                          activateRow(event.currentTarget)
                    : undefined
            }
        />,
        tooltip,
        { type: name ? 'description' : 'label' },
    )
}
