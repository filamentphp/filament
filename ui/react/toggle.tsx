import { Switch, SwitchThumb } from '@ui-sdk/react/switch'
import type { ReactNode } from 'react'

import type { ColorMap } from '../core/colors'
import type { ToggleFieldProps } from '../core/contract'
import { validationMessages } from '../core/object'
import { useComponentColor } from './colors'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'

// Both the track's edge and the thumb's position must remain distinguishable.
export const trackColors: ColorMap = {
    authored: '--fi-toggle-bg',
    light: [
        {
            '--fi-toggle-bg': {
                shades: [600, 500, 700, 800, 900, 950],
                against: 'surface',
                minContrast: 3,
                fallback: 'neutral',
            },
            '--fi-toggle-thumb-bg': {
                shades: ['white', 'black'],
                against: '--fi-toggle-bg',
                minContrast: 3,
            },
        },
    ],
    dark: [
        {
            '--fi-toggle-bg': {
                shades: [500, 400, 600, 300, 200, 100],
                against: 'surface',
                minContrast: 3,
                fallback: 'neutral',
            },
            '--fi-toggle-thumb-bg': {
                shades: ['white', 'black'],
                against: '--fi-toggle-bg',
                minContrast: 3,
            },
        },
    ],
}

/** An on/off switch in a schema form, bound to the form value `name`, which is `true` or `false`. */
export function ToggleField(
    props: ToggleFieldProps & { slots?: Record<string, ReactNode> },
) {
    const { name, disabled, live, inline, onIcon, offIcon, onColor, offColor } =
        props
    const attributes = withInputAttributes(
        props.extraAttributes,
        withInputAttributes(props.extraInputAttributes, {
            className: 'fi-toggle',
        }),
    )
    const field = useField({ name, live, extraInputAttributes: attributes })
    const choose = live?.onBlur ? field.setValue : field.commit
    const invalid = validationMessages(field.error).length > 0
    const isInline = inline && !props.inlineLabel && !props.hiddenLabel
    const isOn = field.value === true
    // Off without a color, the track takes the light `--fi-toggle-off-bg` instead. An expression may give `''` for none.
    const color = isOn ? onColor : offColor || null
    const colorReference = useComponentColor(color, trackColors)
    const icon = isOn ? onIcon : offIcon

    return (
        <FieldWrapper
            {...props}
            announceRequired
            className={['fi-fo-toggle', isInline && 'fi-fo-toggle-inline']
                .filter(Boolean)
                .join(' ')}
            field={field}
        >
            <Switch
                {...attributes}
                ref={colorReference}
                id={field.id}
                name={name}
                className={[
                    attributes.className,
                    isOn ? 'fi-toggle-on' : 'fi-toggle-off',
                    color != null && 'fi-color',
                    invalid ? 'fi-invalid' : 'fi-valid',
                ]
                    .filter(Boolean)
                    .join(' ')}
                checked={isOn}
                disabled={disabled}
                onCheckedChange={(checked) => choose(checked)}
                onBlur={field.blurred}
            >
                <SwitchThumb className="fi-toggle-thumb">
                    {icon && <Icon name={icon} size="sm" />}
                </SwitchThumb>
            </Switch>
        </FieldWrapper>
    )
}
