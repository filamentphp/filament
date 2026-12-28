import type { TextProps, TextSize } from '../core/contract'
import { semanticColors, type ColorMap } from '../core/colors'
import { Badge } from './badge'
import { useClipboard } from './clipboard'
import { useComponentColor } from './colors'
import { Icon } from './icon'
import { EntryValue } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'
import { useTranslations } from './translations'

const knownSizes: string[] = ['xs', 'sm', 'md', 'lg', 'xl']
const knownWeights: string[] = [
    'thin',
    'extralight',
    'light',
    'normal',
    'medium',
    'semibold',
    'bold',
    'extrabold',
    'black',
]
const knownFontFamilies: string[] = ['sans', 'serif', 'mono']

export function textSizeClass(size: TextSize | null) {
    return size !== null && knownSizes.includes(size) ? ` fi-size-${size}` : ''
}

export const textColors: ColorMap = {
    authored: 'color',
    light: [
        {
            color: {
                shades: 'ascending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
    dark: [
        {
            color: {
                shades: 'descending',
                against: 'surface',
                fallback: 'neutral',
            },
        },
    ],
}

export function Text({
    content,
    color,
    size,
    weight,
    badge,
    fontFamily,
    icon,
    iconPosition,
    iconSize,
    tooltip,
    copyable,
    copyMessage,
    extraAttributes,
}: TextProps) {
    const t = useTranslations()
    // A browser expression can restore the default after the initial render.
    color ??= 'gray'
    const semantic = semanticColors.includes(color)
    const reference = useComponentColor(badge ? null : color, textColors, {
        themeDefault: semantic,
    })
    const { plain, label } = useInlineContent(content, !copyable && !badge)
    const hasText = !!plain.trim()
    const { copy, feedback } = useClipboard({
        disabled: !copyable || !hasText,
        copyMessage: copyMessage ?? undefined,
    })
    const semanticColor = semantic ? color : 'gray'
    weight = weight !== null && knownWeights.includes(weight) ? weight : null
    const iconNode = icon && (
        <Icon
            name={icon}
            size={iconSize ?? 'sm'}
            className={`fi-icon-${iconPosition === 'after' ? 'after' : 'before'}`}
        />
    )
    const displayed = badge ? (
        <Badge color={color}>
            {iconPosition !== 'after' && iconNode}
            <bdi>{label}</bdi>
            {iconPosition === 'after' && iconNode}
        </Badge>
    ) : (
        <bdi>{label}</bdi>
    )

    return (
        <p
            {...withAttributes(extraAttributes, {
                ref: badge ? undefined : reference,
                className: [
                    `fi-sc-text fi-color-${semanticColor}${textSizeClass(size)}`,
                    weight && `fi-font-${weight}`,
                    fontFamily &&
                        knownFontFamilies.includes(fontFamily) &&
                        `fi-font-${fontFamily}`,
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
        >
            {copyable && hasText ? (
                <span className="fi-sc-text-copyable">
                    <EntryValue
                        content={displayed}
                        url={null}
                        openUrlInNewTab={false}
                        tooltip={tooltip ?? null}
                        onCopy={() => void copy(plain)}
                        copyLabel={t('filament::components/copyable.label', {
                            label: plain,
                        })}
                        copyFeedback={feedback}
                    />
                    <span
                        role="status"
                        aria-atomic="true"
                        dir="auto"
                        className="fi-clipboard-feedback"
                    >
                        {feedback}
                    </span>
                </span>
            ) : tooltip && hasText ? (
                <EntryValue
                    content={displayed}
                    url={null}
                    openUrlInNewTab={false}
                    tooltip={tooltip}
                />
            ) : (
                displayed
            )}
        </p>
    )
}
