import { mergeProps } from '@ui-sdk/react/primitive'
import { Tooltip, TooltipContent, TooltipTrigger } from '@ui-sdk/react/tooltip'
import { cloneElement } from 'react'

import type { ImageProps } from '../core/contract'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'

// Image identity and semantics belong to its settings, not arbitrary attributes.
const controlledAttributes = new Set([
    'src',
    'alt',
    'role',
    'aria-label',
    'aria-labelledby',
    'aria-hidden',
    'aria-describedby',
    'title',
    'tabindex',
    'width',
    'height',
])

/** Relative, HTTP(S), `blob:` and `data:image/` sources, which an image can't run scripts from. */
function isImageSource(url: string): boolean {
    return /^\s*(?:blob:|data:image\/)/i.test(url) || isSafeUrl(url)
}

export function Image({
    url,
    alt,
    imageWidth,
    imageHeight,
    alignment,
    tooltip,
    circular,
    extraAttributes,
}: ImageProps) {
    const decorative = !alt.trim()
    const hasTooltip =
        !decorative && !!tooltip?.trim() && tooltip.trim() !== alt.trim()
    const { 'aria-describedby': description, ...attributes } =
        extraAttributes ?? {}
    const image = (
        <img
            {...withAttributes(
                attributes,
                {
                    className: [
                        'fi-sc-image',
                        `fi-align-${alignment}`,
                        circular && 'fi-circular',
                    ]
                        .filter(Boolean)
                        .join(' '),
                    src: isImageSource(url) ? url : undefined,
                    alt: decorative ? '' : alt,
                    'aria-hidden': decorative ? true : undefined,
                    'aria-describedby':
                        !decorative && typeof description === 'string'
                            ? description
                            : undefined,
                    tabIndex: hasTooltip ? 0 : undefined,
                    style: {
                        width: imageWidth ?? undefined,
                        height: imageHeight ?? '8rem',
                    },
                },
                controlledAttributes,
            )}
        />
    )

    if (!hasTooltip) return image

    return (
        <Tooltip type="description">
            <TooltipTrigger
                render={(props) =>
                    cloneElement(
                        image,
                        withAttributes(
                            {
                                'aria-describedby':
                                    image.props['aria-describedby'],
                            },
                            mergeProps(image.props, props),
                        ),
                    )
                }
            />
            <TooltipContent className="fi-tooltip">{tooltip}</TooltipContent>
        </Tooltip>
    )
}
