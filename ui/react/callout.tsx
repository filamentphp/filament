import { type ReactNode, useEffect, useState } from 'react'

import type { ColorMap } from '../core/colors'
import type { CalloutProps } from '../core/contract'
import { ownValue } from '../core/object'
import { useColor } from './colors'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { useInlineContent } from './rich-content'
import { textColors } from './text'
import { useTranslations } from './translations'

const statuses = {
    danger: {
        label: 'filament-schemas::components.callout.danger',
        icon: 'schema::components.callout.danger',
    },
    info: {
        label: 'filament-schemas::components.callout.info',
        icon: 'schema::components.callout.info',
    },
    success: {
        label: 'filament-schemas::components.callout.success',
        icon: 'schema::components.callout.success',
    },
    warning: {
        label: 'filament-schemas::components.callout.warning',
        icon: 'schema::components.callout.warning',
    },
} as const

const calloutColors: ColorMap = {
    authored: '--fi-callout-color',
    light: [
        { '--fi-callout-color': { shades: [500, 400, 600] } },
        { '--fi-callout-color': { shades: 'ascending' } },
    ],
    dark: [
        { '--fi-callout-color': { shades: [400, 500, 300] } },
        { '--fi-callout-color': { shades: 'descending' } },
    ],
}

export function Callout({
    heading,
    description,
    headingLevel = 'h2',
    status,
    color = status,
    icon,
    iconColor,
    iconSize,
    extraAttributes,
    slots,
}: CalloutProps & { slots?: { footer?: ReactNode; controls?: ReactNode } }) {
    const t = useTranslations()
    const title = useInlineContent(heading)
    const message = useInlineContent(description)
    const hasHeading = !!title.plain.trim()
    const hasDescription = !!message.plain.trim()
    const Heading = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'].includes(headingLevel)
        ? headingLevel
        : 'h2'
    const variant = status ? ownValue(statuses, status) : undefined
    const label = variant && (
        <span className="fi-sr-only">{t(variant.label)} </span>
    )
    const tint = color && color !== 'gray' ? color : null
    const background = useColor(tint, calloutColors)
    const foreground = useColor(
        iconColor || status || color || 'gray',
        textColors,
    )
    const customIcon = hasIcon(icon)

    // A polite live region must already exist when its message appears.
    const [ready, setReady] = useState(extraAttributes?.role !== 'status')
    useEffect(() => {
        if (ready) return
        const frame = requestAnimationFrame(() => setReady(true))
        return () => cancelAnimationFrame(frame)
    }, [ready])

    return (
        <div
            {...withAttributes(extraAttributes, {
                className: ['fi-sc-callout', 'fi-callout', tint && 'fi-color']
                    .filter(Boolean)
                    .join(' '),
            })}
            ref={background}
        >
            {(variant || customIcon) && (
                <span className="fi-callout-icon" ref={foreground}>
                    {customIcon ? (
                        <Icon name={icon} size={iconSize ?? 'lg'} />
                    ) : (
                        variant && (
                            <Icon
                                alias={variant.icon}
                                size={iconSize ?? 'lg'}
                            />
                        )
                    )}
                </span>
            )}
            {(hasHeading || hasDescription || slots?.footer) && (
                <div className="fi-callout-main">
                    {ready && (hasHeading || hasDescription) && (
                        <div className="fi-callout-text">
                            {hasHeading && (
                                <Heading className="fi-callout-heading">
                                    {label}
                                    {title.label}
                                </Heading>
                            )}
                            {hasDescription && (
                                <p className="fi-callout-description">
                                    {!hasHeading && label}
                                    {message.label}
                                </p>
                            )}
                        </div>
                    )}
                    {slots?.footer && (
                        <div className="fi-callout-footer">{slots.footer}</div>
                    )}
                </div>
            )}
            {slots?.controls && (
                <div className="fi-callout-controls">{slots.controls}</div>
            )}
        </div>
    )
}
