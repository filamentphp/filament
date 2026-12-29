import { Button as ToolButton } from '@ui-sdk/react/button'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import { DialogClose } from '@ui-sdk/react/dialog'
import { Field } from '@ui-sdk/react/field'
import {
    createImageCropperController,
    ImageCropper,
    ImageCropperGrid,
    ImageCropperHandle,
    ImageCropperImage,
    ImageCropperSelection,
    ImageCropperViewport,
    ImageCropperZoom,
    type ImageCrop,
    type ImageCropperController,
    type ImageCropperMode,
} from '@ui-sdk/react/image-cropper'
import {
    NumberInput,
    NumberInputControl,
    NumberInputGroup,
} from '@ui-sdk/react/number-input'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@ui-sdk/react/segmented-control'
import { Toolbar, ToolbarButton, ToolbarGroup } from '@ui-sdk/react/toolbar'
import { useLayoutEffect, useRef, useState } from 'react'

import type { FileUploadImage } from '../core/contract'
import {
    applyImageCrop,
    checkImageType,
    cropRatios,
    ImageExportError,
    initialRatio,
    outputSize,
    rasterizeImage,
} from '../core/upload-image'
import { Button } from './button'
import { FieldWrapper } from './field-wrapper'
import { type IconAlias } from '../core/icon-aliases'
import { Icon } from './icon'
import { InputWrapper, inputClassName } from './input-wrapper'
import { Modal } from './modal'
import { useTranslations, type Translate } from './translations'

const handles = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'] as const
const maxZoom = 10
const dragModes = [
    {
        value: 'frame',
        label: 'filament-forms::components.file_upload.editor.drag_modes.frame',
        icon: 'forms::components.file-upload.editor.actions.drag-move' as const,
    },
    {
        value: 'box',
        label: 'filament-forms::components.file_upload.editor.drag_modes.box',
        icon: 'forms::components.file-upload.editor.actions.drag-crop' as const,
    },
] as const

function ratioLabel(ratio: number | null, t: Translate) {
    if (ratio === null)
        return t('filament-forms::components.file_upload.editor.free')

    for (let height = 1; height <= 32; height++) {
        const width = Math.round(ratio * height)
        if (width && Math.abs(width / height - ratio) < 0.000001)
            return `${width}:${height}`
    }

    return `${Number(ratio.toPrecision(4))}:1`
}

function CropOptions<Value extends string | number | null>({
    label,
    options,
    value,
    disabled,
    onSelect,
}: {
    label: string
    options: readonly { value: Value; label: string; icon?: IconAlias }[]
    value: Value
    disabled: boolean
    onSelect: (value: Value) => void
}) {
    return (
        <Field>
            <SegmentedControl
                className="fi-fo-file-upload-editor-aspect-ratio-options"
                aria-label={label}
                value={String(value)}
                disabled={disabled}
                onValueChange={(next) => {
                    const option = options.find(
                        (option) => String(option.value) === next,
                    )
                    if (option) onSelect(option.value)
                }}
            >
                {options.map((option) => (
                    <SegmentedControlItem
                        key={String(option.value)}
                        className="fi-fo-file-upload-editor-tool"
                        value={String(option.value)}
                        title={option.icon ? option.label : undefined}
                        aria-label={option.label}
                    >
                        {option.icon ? (
                            <Icon alias={option.icon} />
                        ) : (
                            <bdi dir="ltr">{option.label}</bdi>
                        )}
                    </SegmentedControlItem>
                ))}
            </SegmentedControl>
        </Field>
    )
}

function PrecisionInput({
    label,
    value,
    minimum,
    onCommit,
    angle = false,
}: {
    label: string
    value: number
    minimum: number
    onCommit: (value: number) => void
    angle?: boolean
}) {
    const t = useTranslations()
    const [draft, setDraft] = useState<number | null>()
    const step = angle ? 0.1 : 1
    return (
        <FieldWrapper
            label={label}
            field={{}}
            labelSuffix={
                <>
                    {' '}
                    <span className="fi-fo-file-upload-editor-unit">
                        {angle
                            ? '°'
                            : t(
                                  'filament-forms::components.file_upload.editor.pixels',
                              )}
                    </span>
                </>
            }
        >
            <NumberInput
                value={draft === undefined ? value : draft}
                min={minimum}
                max={angle ? 360 : undefined}
                step={step}
                smallStep={step}
                format={{ useGrouping: false }}
                onValueChange={setDraft}
                onValueCommit={(next) => {
                    setDraft(undefined)
                    if (next !== null && next !== value) onCommit(next)
                }}
            >
                <InputWrapper
                    render={(props) => <NumberInputGroup {...props} />}
                >
                    <NumberInputControl className={inputClassName({})} />
                </InputWrapper>
            </NumberInput>
        </FieldWrapper>
    )
}

function ImageActions({
    controller,
    mode,
    disabled,
}: {
    controller: ImageCropperController
    mode: ImageCropperMode
    disabled: boolean
}) {
    const t = useTranslations()
    function move(horizontal: number, vertical: number) {
        const crop = controller.getCrop()
        if (!crop) return

        // Moving the image under a fixed frame moves the crop in the opposite direction.
        const step = mode === 'frame' ? -10 : 10
        controller.setCrop({
            ...crop,
            x: crop.x + horizontal * step,
            y: crop.y + vertical * step,
        })
    }

    const groups = [
        {
            label:
                mode === 'frame'
                    ? t(
                          'filament-forms::components.file_upload.editor.move_image',
                      )
                    : t(
                          'filament-forms::components.file_upload.editor.move_selection',
                      ),
            actions: [
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.move_left.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.move-left' as const,
                    run: () => move(-1, 0),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.move_right.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.move-right' as const,
                    run: () => move(1, 0),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.move_up.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.move-up' as const,
                    run: () => move(0, -1),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.move_down.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.move-down' as const,
                    run: () => move(0, 1),
                },
            ],
        },
        {
            label: t(
                'filament-forms::components.file_upload.editor.transform_image',
            ),
            actions: [
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.rotate_left.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.rotate-left' as const,
                    run: () => controller.rotate(-1),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.rotate_right.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.rotate-right' as const,
                    run: () => controller.rotate(1),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.flip_horizontal.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.flip-horizontal' as const,
                    run: () => controller.flip('horizontal'),
                },
                {
                    label: t(
                        'filament-forms::components.file_upload.editor.actions.flip_vertical.label',
                    ),
                    icon: 'forms::components.file-upload.editor.actions.flip-vertical' as const,
                    run: () => controller.flip('vertical'),
                },
            ],
        },
    ]

    return (
        <Toolbar
            aria-label={t(
                'filament-forms::components.file_upload.editor.adjustments',
            )}
            className="fi-fo-file-upload-editor-control-panel"
            disabled={disabled}
        >
            {groups.map(({ label, actions }) => (
                <ToolbarGroup key={label} aria-label={label}>
                    {actions.map((action) => (
                        <ToolbarButton
                            key={action.label}
                            type="button"
                            className="fi-fo-file-upload-editor-tool"
                            aria-label={action.label}
                            title={action.label}
                            onClick={action.run}
                        >
                            <Icon alias={action.icon} />
                        </ToolbarButton>
                    ))}
                </ToolbarGroup>
            ))}
        </Toolbar>
    )
}

interface RotatedImage {
    source: HTMLImageElement
    degrees: number
}

export function UploadImageEditor({
    file,
    image,
    onApply,
    onCancel,
}: {
    file: File
    image: FileUploadImage
    onApply: (result: File) => void
    onCancel: () => void
}) {
    const t = useTranslations()
    const [source, setSource] = useState<HTMLImageElement>()
    const [rotated, setRotated] = useState<RotatedImage>()
    const [rotating, setRotating] = useState(false)
    const [controller] = useState(createImageCropperController)
    const [revision, setRevision] = useState(0)
    const [selectedRatio, setSelectedRatio] = useState<number | null>()
    const [selectedMode, setSelectedMode] = useState<ImageCropperMode>()
    const [crop, setCrop] = useState<ImageCrop>()
    const [applying, setApplying] = useState(false)
    const [error, setError] = useState<string>()
    const current = useRef<AbortController | null>(null)
    const pendingCrop = useRef<ImageCrop | null>(null)
    const complete = useRef(onApply)
    const ratios = cropRatios(image)
    const originalRatio = source
        ? initialRatio(image, source.naturalWidth, source.naturalHeight)
        : image.imageAspectRatio
    const ratio = selectedRatio === undefined ? originalRatio : selectedRatio
    const mode = selectedMode ?? (originalRatio ? 'frame' : 'box')
    const output = crop && outputSize(crop, image, ratio)
    const preview = rotated?.source ?? source
    const degrees = ((rotated?.degrees ?? 0) + (crop?.rotation ?? 0)) % 360
    const disabled = !crop || applying || rotating
    const cropOnly = !image.imageEditor
    const cropDescription = crop
        ? t('filament-forms::components.file_upload.editor.crop_description', {
              width: Math.round(crop.width),
              height: Math.round(crop.height),
              x: Math.round(crop.x),
              y: Math.round(crop.y),
          })
        : undefined

    useLayoutEffect(() => {
        complete.current = onApply
    })

    useLayoutEffect(() => {
        const controller = new AbortController()
        current.current = controller
        let url: string | undefined
        setSource(undefined)
        pendingCrop.current = null
        setRotated(undefined)
        setRotating(false)
        setSelectedRatio(undefined)
        setSelectedMode(undefined)
        setCrop(undefined)
        setError(undefined)
        setApplying(false)

        void checkImageType(file, image.editableSvgs, t)
            .then(async () => {
                if (controller.signal.aborted) return
                const image = new Image()
                url = URL.createObjectURL(file)
                image.src = url
                await image.decode()
                if (file.type === 'image/svg+xml') {
                    // The cropper should only expose a raster URL, even before Apply.
                    controller.signal.throwIfAborted()
                    const png = await rasterizeImage(
                        image,
                        0,
                        null,
                        controller.signal,
                        t,
                    )
                    controller.signal.throwIfAborted()
                    URL.revokeObjectURL(url)
                    url = URL.createObjectURL(png)
                    image.src = url
                    await image.decode()
                }
                if (!controller.signal.aborted) setSource(image)
            })
            .catch(() => {
                if (!controller.signal.aborted)
                    setError(
                        t(
                            'filament-forms::components.file_upload.editor.errors.load',
                        ),
                    )
            })

        return () => {
            controller.abort()
            if (url) URL.revokeObjectURL(url)
        }
    }, [file, image.editableSvgs, t])

    useLayoutEffect(
        () => () => {
            if (rotated) URL.revokeObjectURL(rotated.source.src)
        },
        [rotated],
    )

    useLayoutEffect(() => {
        if (!crop || !pendingCrop.current) return
        const next = pendingCrop.current
        pendingCrop.current = null
        controller.setCrop(next)
    }, [controller, crop])

    async function rotateTo(angle: number) {
        const signal = current.current?.signal
        if (
            !signal ||
            signal.aborted ||
            disabled ||
            !source ||
            !preview ||
            !crop
        )
            return

        const turns = (angle - degrees) / 90
        if (Number.isInteger(turns)) {
            for (let turn = 0; turn < Math.abs(turns % 4); turn++)
                controller.rotate(turns < 0 ? -1 : 1)
            return
        }

        // The cropper handles quarter turns. Always render finer angles from the original.
        setRotating(true)
        setError(undefined)
        const next = new Image()
        try {
            const fill =
                file.type === 'image/jpeg'
                    ? (image.imageEditorEmptyFillColor ?? 'white')
                    : null
            next.src = URL.createObjectURL(
                await rasterizeImage(source, angle, fill, signal, t),
            )
            await next.decode()
            signal.throwIfAborted()
        } catch {
            if (next.src) URL.revokeObjectURL(next.src)
            if (signal.aborted) return
            setRotating(false)
            setError(
                t(
                    'filament-forms::components.file_upload.editor.errors.rotate',
                ),
            )
            return
        }

        const sideways = crop.rotation === 90 || crop.rotation === 270
        const width = sideways ? preview.naturalHeight : preview.naturalWidth
        const height = sideways ? preview.naturalWidth : preview.naturalHeight
        pendingCrop.current = {
            ...crop,
            rotation: 0,
            x: crop.x + (next.naturalWidth - width) / 2,
            y: crop.y + (next.naturalHeight - height) / 2,
        }
        setRotated({ source: next, degrees: angle })
        setCrop(undefined)
        setRotating(false)
    }

    function reset() {
        setRevision(revision + 1)
        setRotated(undefined)
        setCrop(undefined)
        setSelectedRatio(undefined)
        setSelectedMode(undefined)
        setError(undefined)
    }

    const apply = async () => {
        const signal = current.current?.signal
        if (!signal || signal.aborted || !preview || !crop || disabled) return

        setError(undefined)
        setApplying(true)
        let result: File
        try {
            result = await applyImageCrop(
                file,
                image,
                preview,
                crop,
                ratio,
                image.circleCropper,
                signal,
                t,
            )
        } catch (error) {
            if (signal.aborted) return
            setError(
                error instanceof ImageExportError
                    ? t(
                          'filament-forms::components.file_upload.editor.errors.export',
                      )
                    : t(
                          'filament-forms::components.file_upload.editor.errors.apply',
                      ),
            )
            setApplying(false)
            return
        }

        if (!signal.aborted) complete.current(result)
    }

    return (
        <Modal
            open
            onOpenChange={(open) => {
                if (open) return
                current.current?.abort()
                onCancel()
            }}
            heading={
                cropOnly
                    ? t(
                          'filament-forms::components.file_upload.editor.heading.crop',
                      )
                    : t(
                          'filament-forms::components.file_upload.editor.heading.edit',
                      )
            }
            afterHeader={
                output && (
                    <span
                        className="fi-fo-file-upload-editor-output-size"
                        dir="ltr"
                    >
                        {t(
                            'filament-forms::components.file_upload.editor.output_size',
                            output,
                        )}
                    </span>
                )
            }
            description={
                (file.type === 'image/svg+xml'
                    ? `${t('filament-forms::components.file_upload.editor.svg_conversion')} `
                    : '') +
                (mode === 'frame'
                    ? t(
                          'filament-forms::components.file_upload.editor.instructions.frame',
                      )
                    : t(
                          'filament-forms::components.file_upload.editor.instructions.box',
                      ))
            }
            width="2xl"
        >
            <div
                className={[
                    'fi-fo-file-upload-editor',
                    cropOnly && 'fi-fo-file-upload-editor-crop-only',
                    image.circleCropper &&
                        'fi-fo-file-upload-editor-circle-cropper',
                ]
                    .filter(Boolean)
                    .join(' ')}
            >
                {preview && (
                    <ImageCropper
                        key={rotated?.source.src ?? revision}
                        className="fi-fo-file-upload-editor-image-ctn"
                        aria-label={t(
                            'filament-forms::components.file_upload.editor.heading.crop',
                        )}
                        controller={controller}
                        src={preview.src}
                        mode={mode}
                        maxZoom={maxZoom}
                        aspectRatio={ratio ?? undefined}
                        shape={image.circleCropper ? 'circle' : 'rectangle'}
                        disabled={applying || rotating}
                        onCropChange={(next, details) => {
                            if (cropOnly && details.reason === 'rotate-key')
                                return details.cancel()
                            setCrop(next)
                        }}
                    >
                        {({ zoom }) => (
                            <>
                                <ImageCropperViewport className="fi-fo-file-upload-editor-image">
                                    <ImageCropperImage
                                        alt={file.name}
                                        style={{
                                            backgroundColor:
                                                image.imageEditorEmptyFillColor ??
                                                undefined,
                                        }}
                                        onError={() =>
                                            setError(
                                                t(
                                                    'filament-forms::components.file_upload.editor.errors.load',
                                                ),
                                            )
                                        }
                                    />
                                    <ImageCropperSelection
                                        className="fi-fo-file-upload-editor-selection"
                                        aria-label={t(
                                            'filament-forms::components.file_upload.editor.selection',
                                        )}
                                        aria-roledescription={t(
                                            'filament-forms::components.file_upload.editor.selection_role',
                                        )}
                                        aria-valuetext={cropDescription}
                                    >
                                        <ImageCropperGrid className="fi-fo-file-upload-editor-grid" />
                                    </ImageCropperSelection>
                                    {mode === 'box' &&
                                        handles.map((position) => (
                                            <ImageCropperHandle
                                                key={position}
                                                className="fi-fo-file-upload-editor-handle"
                                                position={position}
                                                aria-label={t(
                                                    `filament-forms::components.file_upload.editor.handles.${position}`,
                                                )}
                                                aria-roledescription={t(
                                                    'filament-forms::components.file_upload.editor.handle_role',
                                                )}
                                                aria-valuetext={cropDescription}
                                            />
                                        ))}
                                </ImageCropperViewport>
                                <div className="fi-fo-file-upload-editor-control-panel-group">
                                    {!cropOnly && (
                                        <CropOptions
                                            label={t(
                                                'filament-forms::components.file_upload.editor.drag_mode',
                                            )}
                                            options={dragModes.map(
                                                (option) => ({
                                                    ...option,
                                                    label: t(option.label),
                                                }),
                                            )}
                                            value={mode}
                                            disabled={disabled}
                                            onSelect={setSelectedMode}
                                        />
                                    )}
                                    {ratios.length > 1 && (
                                        <CropOptions
                                            label={t(
                                                'filament-forms::components.file_upload.editor.aspect_ratio',
                                            )}
                                            options={ratios.map((value) => ({
                                                value,
                                                label: ratioLabel(value, t),
                                            }))}
                                            value={ratio}
                                            disabled={disabled}
                                            onSelect={(value) => {
                                                setSelectedRatio(value)
                                                if (value === null)
                                                    setSelectedMode('box')
                                            }}
                                        />
                                    )}
                                    <div className="fi-fo-file-upload-editor-zoom">
                                        <ToolButton
                                            className="fi-fo-file-upload-editor-tool"
                                            aria-label={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_out.label',
                                            )}
                                            title={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_out.label',
                                            )}
                                            disabled={disabled || zoom <= 1}
                                            onClick={() =>
                                                controller.setZoom(zoom - 0.1)
                                            }
                                        >
                                            <Icon alias="forms::components.file-upload.editor.actions.zoom-out" />
                                        </ToolButton>
                                        <ImageCropperZoom
                                            aria-label={t(
                                                'filament-forms::components.file_upload.editor.zoom',
                                            )}
                                        />
                                        <ToolButton
                                            className="fi-fo-file-upload-editor-tool"
                                            aria-label={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_in.label',
                                            )}
                                            title={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_in.label',
                                            )}
                                            disabled={
                                                disabled || zoom >= maxZoom
                                            }
                                            onClick={() =>
                                                controller.setZoom(zoom + 0.1)
                                            }
                                        >
                                            <Icon alias="forms::components.file-upload.editor.actions.zoom-in" />
                                        </ToolButton>
                                        <ToolButton
                                            className="fi-fo-file-upload-editor-tool"
                                            aria-label={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_reset.aria_label',
                                                {
                                                    zoom: Math.round(
                                                        zoom * 100,
                                                    ),
                                                },
                                            )}
                                            title={t(
                                                'filament-forms::components.file_upload.editor.actions.zoom_reset.label',
                                            )}
                                            disabled={disabled}
                                            onClick={() =>
                                                controller.setZoom(1)
                                            }
                                        >
                                            {Math.round(zoom * 100)}%
                                        </ToolButton>
                                    </div>
                                </div>
                            </>
                        )}
                    </ImageCropper>
                )}
                {preview && !cropOnly && (
                    <Collapsible className="fi-fo-file-upload-editor-precision">
                        <div className="fi-fo-file-upload-editor-control-panel-group">
                            <ImageActions
                                controller={controller}
                                mode={mode}
                                disabled={disabled}
                            />
                            <CollapsibleTrigger className="fi-fo-file-upload-editor-tool">
                                {t(
                                    'filament-forms::components.file_upload.editor.precision',
                                )}
                                <Icon alias="forms::components.file-upload.editor.actions.precision" />
                            </CollapsibleTrigger>
                        </div>
                        <CollapsiblePanel>
                            <fieldset
                                className="fi-fo-file-upload-editor-values"
                                disabled={disabled}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter')
                                        event.preventDefault()
                                }}
                            >
                                {(['x', 'y', 'width', 'height'] as const).map(
                                    (key) => (
                                        <PrecisionInput
                                            key={key}
                                            label={t(
                                                `filament-forms::components.file_upload.editor.fields.${key}`,
                                            )}
                                            minimum={
                                                key === 'x' || key === 'y'
                                                    ? 0
                                                    : 1
                                            }
                                            value={crop?.[key] ?? 0}
                                            onCommit={(value) => {
                                                if (!crop) return
                                                const next = {
                                                    ...crop,
                                                    [key]: value,
                                                }
                                                if (ratio && key === 'width')
                                                    next.height = value / ratio
                                                if (ratio && key === 'height')
                                                    next.width = value * ratio
                                                controller.setCrop(next)
                                            }}
                                        />
                                    ),
                                )}
                                <PrecisionInput
                                    label={t(
                                        'filament-forms::components.file_upload.editor.fields.rotation',
                                    )}
                                    minimum={-360}
                                    value={degrees}
                                    angle
                                    onCommit={rotateTo}
                                />
                            </fieldset>
                        </CollapsiblePanel>
                    </Collapsible>
                )}
                {rotating && (
                    <span role="status">
                        {t(
                            'filament-forms::components.file_upload.editor.status.rotating',
                        )}
                    </span>
                )}
                {!crop && !error && (
                    <span role="status">
                        {t(
                            'filament-forms::components.file_upload.editor.status.loading',
                        )}
                    </span>
                )}
                {error && (
                    <p
                        className="fi-fo-file-upload-editor-error-message"
                        role="alert"
                    >
                        {error}
                    </p>
                )}
                <div className="fi-modal-footer fi-fo-file-upload-editor-control-panel-footer">
                    <ToolButton
                        className="fi-fo-file-upload-editor-tool"
                        disabled={disabled}
                        onClick={reset}
                    >
                        <Icon alias="forms::components.file-upload.editor.actions.reset" />
                        {t(
                            'filament-forms::components.file_upload.editor.actions.reset.label',
                        )}
                    </ToolButton>
                    <DialogClose render={<Button color="gray" />}>
                        {t(
                            'filament-forms::components.file_upload.editor.actions.cancel.label',
                        )}
                    </DialogClose>
                    <Button
                        disabled={!crop || rotating}
                        onClick={apply}
                        pendingAnnouncement={t(
                            'filament-forms::components.file_upload.editor.status.applying',
                        )}
                    >
                        {t(
                            'filament-forms::components.file_upload.editor.actions.apply.label',
                        )}
                    </Button>
                </div>
            </div>
        </Modal>
    )
}
