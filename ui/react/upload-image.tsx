import { Button as ToolButton } from '@ui-sdk/react/button'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import {
    Dialog,
    DialogBackdrop,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@ui-sdk/react/dialog'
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
import { Icon, type IconProps } from './icon'

const handles = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'] as const
const maxZoom = 10
const dragModes = [
    {
        value: 'frame',
        label: 'Pan image',
        icon: {
            alias: 'forms::components.file-upload.editor.actions.drag-move',
            name: 'heroicon-o-arrows-pointing-out',
        },
    },
    {
        value: 'box',
        label: 'Crop box',
        icon: {
            alias: 'forms::components.file-upload.editor.actions.drag-crop',
            name: 'heroicon-o-scissors',
        },
    },
] as const

function ratioLabel(ratio: number | null) {
    if (ratio === null) return 'Free'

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
    options: readonly { value: Value; label: string; icon?: IconProps }[]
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
                            <Icon {...option.icon} />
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
                        {angle ? '°' : 'px'}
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
                <NumberInputGroup className="fi-input-wrp">
                    <NumberInputControl className="fi-input" />
                </NumberInputGroup>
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
            label: mode === 'frame' ? 'Move image' : 'Move selection',
            actions: [
                {
                    label: 'Move left',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.move-left',
                        name: 'heroicon-o-arrow-left-circle',
                    },
                    run: () => move(-1, 0),
                },
                {
                    label: 'Move right',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.move-right',
                        name: 'heroicon-o-arrow-right-circle',
                    },
                    run: () => move(1, 0),
                },
                {
                    label: 'Move up',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.move-up',
                        name: 'heroicon-o-arrow-up-circle',
                    },
                    run: () => move(0, -1),
                },
                {
                    label: 'Move down',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.move-down',
                        name: 'heroicon-o-arrow-down-circle',
                    },
                    run: () => move(0, 1),
                },
            ],
        },
        {
            label: 'Transform image',
            actions: [
                {
                    label: 'Rotate left',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.rotate-left',
                        name: 'heroicon-o-arrow-uturn-left',
                    },
                    run: () => controller.rotate(-1),
                },
                {
                    label: 'Rotate right',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.rotate-right',
                        name: 'heroicon-o-arrow-uturn-right',
                    },
                    run: () => controller.rotate(1),
                },
                {
                    label: 'Flip horizontally',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.flip-horizontal',
                        name: 'heroicon-o-arrows-right-left',
                    },
                    run: () => controller.flip('horizontal'),
                },
                {
                    label: 'Flip vertically',
                    icon: {
                        alias: 'forms::components.file-upload.editor.actions.flip-vertical',
                        name: 'heroicon-o-arrows-up-down',
                    },
                    run: () => controller.flip('vertical'),
                },
            ],
        },
    ]

    return (
        <Toolbar
            aria-label="Image adjustments"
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
                            <Icon {...action.icon} />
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

        void checkImageType(file, image.editableSvgs)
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
                    setError('Unable to load this image.')
            })

        return () => {
            controller.abort()
            if (url) URL.revokeObjectURL(url)
        }
    }, [file, image.editableSvgs])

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
                await rasterizeImage(source, angle, fill, signal),
            )
            await next.decode()
            signal.throwIfAborted()
        } catch {
            if (next.src) URL.revokeObjectURL(next.src)
            if (signal.aborted) return
            setRotating(false)
            setError('Unable to rotate this image.')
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
            )
        } catch (error) {
            if (signal.aborted) return
            setError(
                error instanceof ImageExportError
                    ? error.message
                    : 'Unable to apply this crop. Try a smaller selection.',
            )
            setApplying(false)
            return
        }

        if (!signal.aborted) complete.current(result)
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (open) return
                current.current?.abort()
                onCancel()
            }}
        >
            <DialogBackdrop className="fi-fo-file-upload-editor-overlay" />
            <DialogContent
                className={[
                    'fi-fo-file-upload-editor',
                    cropOnly && 'fi-fo-file-upload-editor-crop-only',
                    image.circleCropper &&
                        'fi-fo-file-upload-editor-circle-cropper',
                ]
                    .filter(Boolean)
                    .join(' ')}
                initialFocus="content"
            >
                <div>
                    <div className="fi-fo-file-upload-editor-header">
                        <DialogTitle className="fi-fo-file-upload-editor-heading">
                            {cropOnly ? 'Crop image' : 'Edit image'}
                        </DialogTitle>
                        {output && (
                            <span dir="ltr">
                                {output.width} × {output.height} px
                            </span>
                        )}
                    </div>
                    <DialogDescription className="fi-fo-file-upload-editor-description">
                        {file.type === 'image/svg+xml' &&
                            'Applying this edit converts the SVG to a PNG. '}
                        {mode === 'frame'
                            ? 'Drag the image or use the arrow keys to position it in the frame.'
                            : 'Drag the box or its handles, or use the arrow keys to adjust them.'}
                    </DialogDescription>
                </div>
                {preview && (
                    <ImageCropper
                        key={rotated?.source.src ?? revision}
                        className="fi-fo-file-upload-editor-image-ctn"
                        aria-label="Crop image"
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
                                <ImageCropperViewport
                                    className="fi-fo-file-upload-editor-image"
                                    style={{
                                        width: image.imageEditorViewportWidth,
                                        height: image.imageEditorViewportHeight,
                                    }}
                                >
                                    <ImageCropperImage
                                        alt={file.name}
                                        style={{
                                            backgroundColor:
                                                image.imageEditorEmptyFillColor ??
                                                undefined,
                                        }}
                                        onError={() =>
                                            setError(
                                                'Unable to load this image.',
                                            )
                                        }
                                    />
                                    <ImageCropperSelection
                                        className="fi-fo-file-upload-editor-selection"
                                        aria-label="Crop selection"
                                    >
                                        <ImageCropperGrid className="fi-fo-file-upload-editor-grid" />
                                    </ImageCropperSelection>
                                    {mode === 'box' &&
                                        handles.map((position) => (
                                            <ImageCropperHandle
                                                key={position}
                                                className="fi-fo-file-upload-editor-handle"
                                                position={position}
                                            />
                                        ))}
                                </ImageCropperViewport>
                                <div className="fi-fo-file-upload-editor-control-panel-group">
                                    {!cropOnly && (
                                        <CropOptions
                                            label="Drag mode"
                                            options={dragModes}
                                            value={mode}
                                            disabled={disabled}
                                            onSelect={setSelectedMode}
                                        />
                                    )}
                                    {ratios.length > 1 && (
                                        <CropOptions
                                            label="Aspect ratio"
                                            options={ratios.map((value) => ({
                                                value,
                                                label: ratioLabel(value),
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
                                            aria-label="Zoom out"
                                            title="Zoom out"
                                            disabled={disabled || zoom <= 1}
                                            onClick={() =>
                                                controller.setZoom(zoom - 0.1)
                                            }
                                        >
                                            <Icon
                                                alias="forms::components.file-upload.editor.actions.zoom-out"
                                                name="heroicon-o-magnifying-glass-minus"
                                            />
                                        </ToolButton>
                                        <ImageCropperZoom aria-label="Zoom" />
                                        <ToolButton
                                            className="fi-fo-file-upload-editor-tool"
                                            aria-label="Zoom in"
                                            title="Zoom in"
                                            disabled={
                                                disabled || zoom >= maxZoom
                                            }
                                            onClick={() =>
                                                controller.setZoom(zoom + 0.1)
                                            }
                                        >
                                            <Icon
                                                alias="forms::components.file-upload.editor.actions.zoom-in"
                                                name="heroicon-o-magnifying-glass-plus"
                                            />
                                        </ToolButton>
                                        <ToolButton
                                            className="fi-fo-file-upload-editor-tool"
                                            aria-label={`${Math.round(zoom * 100)}%, zoom to 100%`}
                                            title="Zoom to 100%"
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
                                Precision
                                <Icon
                                    alias="forms::components.file-upload.editor.actions.precision"
                                    name="heroicon-o-chevron-down"
                                />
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
                                            label={
                                                key[0].toUpperCase() +
                                                key.slice(1)
                                            }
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
                                    label="Rotation"
                                    minimum={-360}
                                    value={degrees}
                                    angle
                                    onCommit={rotateTo}
                                />
                            </fieldset>
                        </CollapsiblePanel>
                    </Collapsible>
                )}
                {rotating && <span role="status">Rotating image…</span>}
                {!crop && !error && <span role="status">Loading image…</span>}
                {error && (
                    <p
                        className="fi-fo-file-upload-editor-error-message"
                        role="alert"
                    >
                        {error}
                    </p>
                )}
                <div className="fi-fo-file-upload-editor-control-panel-footer">
                    <ToolButton
                        className="fi-fo-file-upload-editor-tool"
                        disabled={disabled}
                        onClick={reset}
                    >
                        <Icon
                            alias="forms::components.file-upload.editor.actions.reset"
                            name="heroicon-o-arrow-path"
                        />
                        Reset
                    </ToolButton>
                    <DialogClose render={<Button color="gray" />}>
                        Cancel
                    </DialogClose>
                    <Button
                        disabled={!crop || rotating}
                        onClick={apply}
                        pendingAnnouncement="Applying changes"
                    >
                        Apply
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    )
}
