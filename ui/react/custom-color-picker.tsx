import { type Color, convertColor, parseColor } from '@ui-sdk/core/color'
import {
    ColorPicker,
    ColorPickerArea,
    ColorPickerAreaThumb,
    ColorPickerEyeDropper,
    ColorPickerSlider,
    ColorPickerSliderThumb,
    ColorPickerSwatch,
    ColorPickerSwatches,
    ColorPickerSwatchItem,
} from '@ui-sdk/react/color-picker'
import { FieldControl } from '@ui-sdk/react/field'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import {
    Fragment,
    type FocusEvent as ReactFocusEvent,
    type RefObject,
    useRef,
    useState,
} from 'react'

import type { ColorPickerFieldProps, ColorPickerPreset } from '../core/contract'
import { lcfirstPreservingAcronyms } from '../core/string'
import type { useField } from './component-methods'
import { useFieldAutofocus } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

type Format = ColorPickerFieldProps['format']

const round = (value: number | null, digits = 0) =>
    Number((value ?? 0).toFixed(digits))

/** Writes a color as the field's format does, such as `rgb(255, 0, 0)`. */
export function formatPickerColor(color: Color, format: Format): string {
    if (format === 'hsl') {
        const [hue, saturation, lightness] = convertColor(color, 'hsl').coords

        return `hsl(${round(hue) % 360}, ${round(saturation)}%, ${round(lightness)}%)`
    }

    const [red, green, blue] = convertColor(color, 'srgb').coords.map(
        (channel) => Math.round(Math.min(1, Math.max(0, channel ?? 0)) * 255),
    ) as [number, number, number]

    if (format === 'rgb') return `rgb(${red}, ${green}, ${blue})`
    if (format === 'rgba')
        return `rgba(${red}, ${green}, ${blue}, ${round(color.alpha, 2)})`

    return `#${[red, green, blue].map((channel) => channel.toString(16).padStart(2, '0')).join('')}`
}

// A picked preset is saved exactly as the developer wrote it.
function presetText(presets: ColorPickerPreset[], color: Color) {
    const [red, green, blue] = convertColor(color, 'srgb').coords

    return presets.find(({ color: text }) => {
        const preset = parseColor(text)
        if (!preset) return false
        const coords = convertColor(preset, 'srgb').coords

        return (
            Math.abs(preset.alpha - color.alpha) < 0.005 &&
            [red, green, blue].every(
                (channel, index) =>
                    Math.abs((channel ?? 0) - (coords[index] ?? 0)) < 0.5 / 255,
            )
        )
    })?.color
}

export function CustomColorPicker({
    props,
    field,
    className,
    inputRef,
}: {
    props: ColorPickerFieldProps
    field: ReturnType<typeof useField>
    className: string
    inputRef: RefObject<HTMLInputElement | null>
}) {
    const t = useTranslations()
    const [open, setOpen] = useState(false)
    const [anchor, setAnchor] = useState<HTMLElement | null>(null)
    // The picker's own spelling of the color it last wrote, so dragging through grey keeps its hue.
    const [picked, setPicked] = useState<{
        picker: string
        text: string
    } | null>(null)
    const panel = useRef<HTMLDivElement>(null)
    useFieldAutofocus(props.autofocus, field.id)

    const text = typeof field.value === 'string' ? field.value : ''
    const color = text.trim() ? parseColor(text.trim()) : null
    const pickerValue =
        picked?.text === text
            ? picked.picker
            : color
              ? text.trim()
              : (picked?.picker ?? '#000000')
    const editable = !props.disabled && !props.readOnly
    const within = (target: EventTarget | null) =>
        target instanceof Node &&
        (!!anchor?.contains(target) || !!panel.current?.contains(target))

    const change = (
        value: string,
        details: { reason: string; color: Color },
    ) => {
        const next =
            (details.reason === 'item-press'
                ? presetText(props.presetColors, details.color)
                : undefined) ?? formatPickerColor(details.color, props.format)
        setPicked({ picker: value, text: next })

        return next
    }

    return (
        <ColorPicker
            aria-label={props.label}
            className="fi-fo-color-picker-ctn"
            space="hsv"
            // The text input submits the field, so the picker's own hidden input stays unnamed.
            name=""
            value={pickerValue}
            disabled={props.disabled}
            readOnly={props.readOnly}
            onValueChange={(value, details) =>
                field.setValue(change(value, details))
            }
            onValueCommit={(value, details) =>
                field.commit(change(value, details))
            }
            onBlur={(event: ReactFocusEvent) => {
                if (!within(event.relatedTarget)) setOpen(false)
            }}
        >
            <Popover
                modal={false}
                open={editable && open}
                onOpenChange={(next, details) => {
                    const target =
                        details.event?.type === 'focusout'
                            ? (details.event as FocusEvent).relatedTarget
                            : details.event?.target
                    // Typing in the input keeps the panel it opened.
                    if (
                        !next &&
                        (details.reason === 'outside-press' ||
                            details.reason === 'focus-out') &&
                        target instanceof Node &&
                        anchor?.contains(target)
                    )
                        return details.cancel()
                    setOpen(editable && next)
                }}
            >
                <FieldControl
                    render={
                        <input
                            ref={(element) => {
                                inputRef.current = element
                                setAnchor(
                                    element?.closest<HTMLElement>(
                                        '.fi-input-wrp',
                                    ) ?? element,
                                )
                            }}
                        />
                    }
                    {...withInputAttributes(props.extraInputAttributes, {
                        id: field.id,
                        type: 'text',
                        autoComplete: 'off',
                        spellCheck: false,
                        className,
                        disabled: props.disabled,
                        readOnly: props.readOnly,
                        required: props.required,
                        placeholder: props.placeholder ?? undefined,
                        value: text,
                        'aria-haspopup': editable ? 'dialog' : undefined,
                    })}
                    onChange={(event) => {
                        setPicked(null)
                        field.setValue(event.currentTarget.value)
                    }}
                    onPointerDown={() => editable && setOpen(true)}
                    onBlur={field.blurred}
                    onKeyDown={(event) => {
                        if (!editable) return
                        if (event.key === 'ArrowDown') {
                            event.preventDefault()
                            setOpen(true)
                        }
                        if (event.key === 'Escape' && open) {
                            event.preventDefault()
                            event.stopPropagation()
                            setOpen(false)
                        }
                    }}
                />
                <PopoverTrigger
                    className="fi-fo-color-picker-preview-btn"
                    aria-label={t(
                        'filament-forms::components.color_picker.actions.open.label',
                        { label: lcfirstPreservingAcronyms(props.label) },
                    )}
                    disabled={!editable}
                >
                    {color ? (
                        <ColorPickerSwatch
                            className="fi-fo-color-picker-preview"
                            aria-hidden="true"
                        />
                    ) : (
                        <span
                            className="fi-fo-color-picker-preview"
                            data-empty={!text.trim() || undefined}
                            data-invalid={!!text.trim() || undefined}
                        />
                    )}
                </PopoverTrigger>
                <PopoverContent
                    ref={panel}
                    className="fi-fo-color-picker-panel"
                    aria-label={t(
                        'filament-forms::components.color_picker.panel_label',
                    )}
                    anchor={anchor}
                    align="start"
                    sideOffset={8}
                    initialFocus="none"
                    finalFocus={() => inputRef.current}
                >
                    <ColorPickerArea className="fi-fo-color-picker-area">
                        <ColorPickerAreaThumb
                            className="fi-fo-color-picker-thumb"
                            aria-label={t(
                                'filament-forms::components.color_picker.area.label',
                            )}
                            render={(attributes, { color: { coords } }) => (
                                <div
                                    {...attributes}
                                    aria-valuetext={t(
                                        'filament-forms::components.color_picker.area.value',
                                        {
                                            saturation: round(coords[1]),
                                            brightness: round(coords[2]),
                                        },
                                    )}
                                />
                            )}
                        />
                    </ColorPickerArea>
                    <ColorPickerSlider
                        channel="hue"
                        className="fi-fo-color-picker-slider"
                    >
                        <ColorPickerSliderThumb
                            className="fi-fo-color-picker-thumb"
                            aria-label={t(
                                'filament-forms::components.color_picker.hue.label',
                            )}
                            render={(attributes, { channelValue }) => (
                                <div
                                    {...attributes}
                                    aria-valuetext={t(
                                        'filament-forms::components.color_picker.hue.value',
                                        { count: round(channelValue) },
                                    )}
                                />
                            )}
                        />
                    </ColorPickerSlider>
                    {props.format === 'rgba' && (
                        <ColorPickerSlider
                            channel="alpha"
                            className="fi-fo-color-picker-slider fi-fo-color-picker-alpha-slider"
                        >
                            <ColorPickerSliderThumb
                                className="fi-fo-color-picker-thumb"
                                aria-label={t(
                                    'filament-forms::components.color_picker.alpha.label',
                                )}
                            />
                        </ColorPickerSlider>
                    )}
                    {(props.presetColors.length > 0 || props.eyeDropper) && (
                        <div className="fi-fo-color-picker-controls">
                            {props.presetColors.length > 0 && (
                                <ColorPickerSwatches
                                    className="fi-fo-color-picker-preset-colors"
                                    aria-label={t(
                                        'filament-forms::components.color_picker.preset_colors.label',
                                    )}
                                >
                                    {props.presetColors.map((preset) => (
                                        <Fragment key={preset.color}>
                                            {withTooltip(
                                                <ColorPickerSwatchItem
                                                    className="fi-fo-color-picker-preset-color"
                                                    value={preset.color}
                                                    aria-label={preset.label}
                                                />,
                                                preset.label,
                                            )}
                                        </Fragment>
                                    ))}
                                </ColorPickerSwatches>
                            )}
                            {props.eyeDropper &&
                                withTooltip(
                                    <ColorPickerEyeDropper
                                        className="fi-fo-color-picker-eye-dropper-btn"
                                        aria-label={t(
                                            'filament-forms::components.color_picker.actions.eye_dropper.label',
                                        )}
                                    >
                                        <Icon
                                            alias="forms::components.color-picker.actions.eye-dropper"
                                            size="sm"
                                        />
                                    </ColorPickerEyeDropper>,
                                    t(
                                        'filament-forms::components.color_picker.actions.eye_dropper.label',
                                    ),
                                )}
                        </div>
                    )}
                </PopoverContent>
            </Popover>
        </ColorPicker>
    )
}
