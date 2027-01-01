import type { IconEntryProps } from '../../core/contract'
import { hasIcon } from '../icon'
import { type IconValue, IconValues } from '../icon-values'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    type EntryComponentProps,
} from './entry'

export function IconEntry(props: EntryComponentProps & IconEntryProps) {
    const t = useTranslations()
    const {
        items,
        state,
        placeholder,
        emptyTooltip,
        url,
        openUrlInNewTab,
        slots,
    } = props

    if (!items && state === null) {
        return (
            <EntryLayout
                {...props}
                value={
                    <EntryPlaceholder
                        placeholder={placeholder}
                        tooltip={emptyTooltip}
                        url={url}
                        openUrlInNewTab={openUrlInNewTab}
                    />
                }
            />
        )
    }

    const icons = (items ?? [props]).flatMap((item): IconValue[] => {
        const { state, tooltip, boolean, size } = item
        // PHP treats the string `0` as false, too.
        const yes = !!state && state !== '0'
        let { icon, color } = item
        if (boolean) {
            const fallback = yes ? item.trueIcon : item.falseIcon
            if (!icon?.trim()) {
                if (fallback === false) return []
                icon = fallback?.trim()
                    ? fallback
                    : yes
                      ? 'infolists::components.icon-entry.true'
                      : 'infolists::components.icon-entry.false'
            }
            color ??= yes
                ? (item.trueColor ?? 'success')
                : (item.falseColor ?? 'danger')
        }
        if (state === null || !hasIcon(icon)) return []

        return [
            {
                icon,
                color: color ?? 'gray',
                size: size ?? 'lg',
                tooltip,
                url: item.url,
                label: boolean
                    ? yes
                        ? t('filament-infolists::components.entries.icon.true')
                        : t('filament-infolists::components.entries.icon.false')
                    : String(state),
            },
        ]
    })

    return (
        <EntryLayout
            {...props}
            value={
                <IconValues
                    hook="in"
                    items={icons}
                    wrap={props.wrap !== false}
                    listWithLineBreaks={!!props.listWithLineBreaks}
                    openUrlInNewTab={openUrlInNewTab}
                    action={slots?.action}
                />
            }
        />
    )
}
