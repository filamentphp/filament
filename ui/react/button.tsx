import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { mergeProps } from '@ui-sdk/react/primitive'
import { type ComponentProps, useMemo } from 'react'

import type { ColorCombination, ColorMap, ColorSlot } from '../core/colors'
import { badgeColors } from './badge'
import { useComponentColor } from './colors'
import { useTranslations } from './translations'

export type ButtonProps = Omit<ComponentProps<typeof ButtonRoot>, 'color'> & {
    color?: string
    variant?: 'solid' | 'outlined' | 'badge'
    size?: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
}

function combination(
    background: NonNullable<ColorSlot['shades']>,
    foreground: NonNullable<ColorSlot['shades']>,
    hasNeutralHover = false,
): ColorCombination {
    return {
        '--fi-button-bg': { shades: background },
        ...(hasNeutralHover
            ? {
                  '--fi-button-hover-bg': {
                      variable: '--fi-hover-fill',
                      against: '--fi-button-bg',
                      minContrast: 1,
                  },
              }
            : {}),
        '--fi-button-color': {
            shades: foreground,
            against: hasNeutralHover
                ? ['--fi-button-bg', '--fi-button-hover-bg']
                : '--fi-button-bg',
            fallback: 'neutral',
        },
    }
}

const focusRing: ColorCombination = {
    '--fi-focus-ring-color': {
        shades: 'ascending',
        against: 'surface',
        minContrast: 3,
        fallback: 'neutral',
    },
}

const buttonFocus: ColorMap = {
    authored: '--fi-button-bg',
    light: [focusRing],
    dark: [focusRing],
}

const lightSolidCombinations: ColorCombination[] = [
    ...[600, 500].map((shade) => combination([shade], [50, 100, 200, 'white'])),
    ...[500, 600, 400, 300, 700, 800, 900, 950, 200, 100, 50].map((shade) =>
        combination([shade], 'descending'),
    ),
]

const solidColors: ColorMap = {
    authored: '--fi-button-bg',
    light: [...lightSolidCombinations, combination('ascending', 'descending')],
    dark: [
        ...[900, 950, 800, 400, 300, 200, 100, 50, 500, 600, 700].map((shade) =>
            combination([shade], 'ascending'),
        ),
        combination('descending', 'ascending'),
    ],
}

const neutralColors: ColorMap = {
    authored: '--fi-button-bg',
    light: [
        combination(['white'], 'descending', true),
        combination(['white'], 'descending'),
    ],
    dark: [
        ...[900, 950, 800].map((shade) =>
            combination([shade], 'ascending', true),
        ),
        combination('descending', 'ascending', true),
        combination('descending', 'ascending'),
    ],
}

function outlinedCombinations(
    shades: 'ascending' | 'descending',
): ColorCombination[] {
    const hover = { variable: '--fi-hover-fill' }
    const against = ['surface', '--fi-button-hover-bg']
    return [
        { '--fi-button-hover-bg': hover, color: { shades, against } },
        {
            '--fi-button-hover-bg': hover,
            color: { shades: ['black', 'white'], against },
        },
        // On some midtones no label passes against both surfaces. Drop the overlay.
        { color: { shades, against: 'surface', fallback: 'neutral' } },
    ]
}

const outlinedColors: ColorMap = {
    authored: 'color',
    light: outlinedCombinations('ascending'),
    dark: outlinedCombinations('descending'),
}

/** A styled action with UI SDK's native, pending and link behavior. */
export function Button({
    color = 'primary',
    variant = 'solid',
    size = 'md',
    className,
    ref,
    ...props
}: ButtonProps) {
    const t = useTranslations()
    const isNeutral = color === 'gray' && variant === 'solid'
    const colorReference = useComponentColor(
        color,
        variant === 'badge'
            ? badgeColors
            : variant === 'outlined'
              ? outlinedColors
              : isNeutral
                ? neutralColors
                : solidColors,
        { focus: buttonFocus },
    )
    const references = useMemo(
        () => mergeProps({ ref: colorReference }, { ref }),
        [colorReference, ref],
    )

    return (
        <ButtonRoot
            pendingAnnouncement={t('filament::loading.label')}
            {...props}
            {...references}
            className={(state) =>
                [
                    'fi-btn',
                    `fi-btn-${variant}`,
                    isNeutral && 'fi-btn-secondary',
                    `fi-size-${size}`,
                    typeof className === 'function'
                        ? className(state)
                        : className,
                ]
                    .filter(Boolean)
                    .join(' ')
            }
        />
    )
}
