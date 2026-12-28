import type { IconEntryProps } from '../../core/contract'
import { hasIcon } from '../icon'
import { SchemaIcon } from '../schema-icon'
import { useTranslations } from '../translations'
import {
    EntryLayout,
    EntryPlaceholder,
    EntryValue,
    isSafeUrl,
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

    const icons = (items ?? [props]).map((item, index) => {
        const { state, tooltip, boolean, size } = item
        // PHP treats the string `0` as false, too.
        const yes = !!state && state !== '0'
        let { icon, color } = item
        if (boolean) {
            const fallback = yes ? item.trueIcon : item.falseIcon
            if (!icon?.trim()) {
                if (fallback === false) return null
                icon =
                    fallback ??
                    (yes
                        ? 'infolists::components.icon-entry.true'
                        : 'infolists::components.icon-entry.false')
            }
            color ??= yes
                ? (item.trueColor ?? 'success')
                : (item.falseColor ?? 'danger')
        }
        if (state === null || !hasIcon(icon)) return null

        const name =
            tooltip?.trim() ||
            (boolean
                ? yes
                    ? t('filament-infolists::components.entries.icon.true')
                    : t('filament-infolists::components.entries.icon.false')
                : String(state))
        const linked = isSafeUrl(item.url) || !!slots?.action
        const graphic = (
            <SchemaIcon
                key={index}
                icon={icon}
                color={color ?? 'gray'}
                size={size ?? 'lg'}
                tooltip={linked ? null : tooltip}
                extraAttributes={
                    linked || !tooltip?.trim()
                        ? { 'aria-label': name }
                        : undefined
                }
            />
        )

        return linked ? (
            <EntryValue
                key={index}
                content={graphic}
                url={item.url}
                openUrlInNewTab={openUrlInNewTab}
                tooltip={tooltip}
                action={slots?.action}
            />
        ) : (
            graphic
        )
    })

    return (
        <EntryLayout
            {...props}
            value={
                <div
                    className={[
                        'fi-in-icon',
                        props.wrap !== false && 'fi-wrapped',
                        props.listWithLineBreaks &&
                            'fi-in-icon-has-line-breaks',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    {icons}
                </div>
            }
        />
    )
}
