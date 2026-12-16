import { useMemo, useSyncExternalStore } from 'react'

import type { TextProps, TextSize } from '../core/contract'
import { semanticColors, type ColorMap } from '../core/colors'
import { Badge } from './badge'
import { useClipboard } from './clipboard'
import { useComponentColor } from './colors'
import { Icon } from './icon'
import { EntryValue } from './infolists/entry'
import { withInputAttributes } from './input-attributes'
import { sanitizeRichContent } from './rich-content'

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

const subscribe = () => () => {}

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
    copyMessageDuration,
    extraAttributes,
}: TextProps) {
    // A browser expression can restore the default after the initial render.
    color ??= 'gray'
    content ??= ''
    const semantic = semanticColors.includes(color)
    const reference = useComponentColor(badge ? null : color, textColors, {
        themeDefault: semantic,
    })
    const plain = typeof content === 'string' ? content : content.plain
    const hasText = !!plain.trim()
    const { copy, feedback } = useClipboard({
        disabled: !copyable || !hasText,
        copyMessage: copyMessage ?? undefined,
        copyMessageDuration,
    })
    const semanticColor = semantic ? color : 'gray'
    weight = weight !== null && knownWeights.includes(weight) ? weight : null
    // Keep the server's plain text until React has hydrated it.
    const source = useSyncExternalStore(
        subscribe,
        () => (typeof content === 'string' ? null : content.html),
        () => null,
    )
    const html = useMemo(
        () =>
            source &&
            sanitizeRichContent(source, {
                inline: true,
                links: !copyable && !badge,
            }).html,
        [source, copyable, badge],
    )
    const label = html ? (
        <span dangerouslySetInnerHTML={{ __html: html }} />
    ) : (
        plain
    )
    const iconNode = icon && <Icon name={icon} size={iconSize ?? 'sm'} />
    const displayed = badge ? (
        <Badge color={color}>
            {iconPosition !== 'after' && iconNode}
            {label}
            {iconPosition === 'after' && iconNode}
        </Badge>
    ) : (
        label
    )

    return (
        <p
            {...withInputAttributes(extraAttributes, {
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
                        copyLabel={`Copy ${plain}`}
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
