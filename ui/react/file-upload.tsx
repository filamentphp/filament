import {
    createFileInputController,
    FileInput,
    FileInputDropzone,
    FileInputTrigger,
    formatFileSize,
} from '@ui-sdk/react/file-input'
import {
    type MouseEvent,
    type ReactNode,
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { FileUploadFieldProps, UploadFile } from '../core/contract'
import {
    type MediaKind,
    mediaKind,
    resolveUpload,
    UploadError,
    type UploadTarget,
} from '../core/upload'
import type { IconAlias } from '../core/icon-aliases'
import { ImageExportError } from '../core/upload-image'
import { Link } from './action-trigger'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { useTranslations, type Translate } from './translations'
import { useUploadTarget } from './upload'
import { UploadImageEditor } from './upload-image'
import { UploadList } from './upload-list'
import {
    type SavedFile,
    sizeLimits,
    type Transfer,
    useUploadQueue,
} from './upload-queue'

const pasteTargets = new Map<
    HTMLElement,
    ReturnType<typeof createFileInputController> | null
>()

function pasteFiles(event: ClipboardEvent) {
    const files = event.clipboardData?.files
    const focused = document.activeElement
    // The SDK already handles paste inside the dropzone. Leave text editors alone.
    if (
        event.defaultPrevented ||
        !files?.length ||
        focused?.closest('input, textarea, select, [data-upload-zone]') ||
        (focused instanceof HTMLElement && focused.isContentEditable)
    )
        return

    const dialog = focused?.closest('dialog, [role="dialog"]')
    const visible = Array.from(pasteTargets.keys()).filter(
        (element) =>
            element.checkVisibility({ visibilityProperty: true }) &&
            !element.closest('[inert]') &&
            element.closest('dialog, [role="dialog"]') === dialog,
    )
    const intended =
        visible.find((element) => element.contains(focused)) ??
        visible.find((element) => element.matches(':hover'))
    const eligible = intended
        ? [intended]
        : visible.filter((element) => pasteTargets.get(element))
    if (eligible.length === 1) pasteTargets.get(eligible[0])?.addFiles(files)
}

const icons = {
    upload: 'forms::components.file-upload.placeholder',
    avatar: 'forms::components.file-upload.placeholder.avatar',
    document: 'forms::components.file-upload.file',
    edit: 'forms::components.file-upload.actions.edit',
    open: 'forms::components.file-upload.actions.open',
    download: 'forms::components.file-upload.actions.download',
    remove: 'forms::components.file-upload.actions.remove',
} as const satisfies Record<string, IconAlias>

function TransferStatus({
    transfer,
    props,
}: {
    transfer: Transfer
    props: FileUploadFieldProps
}) {
    const t = useTranslations()
    const { status, error, progress } = transfer
    if (status === 'failed') {
        if (error instanceof ImageExportError)
            return (
                <span role="alert">
                    {t(
                        'filament-forms::components.file_upload.editor.errors.export',
                    )}
                </span>
            )

        const { minBytes, maxBytes } = sizeLimits(props)
        const message =
            error?.status === 413
                ? t('filament-forms::components.file_upload.errors.too_large', {
                      size: formatFileSize(maxBytes),
                  })
                : transfer.prepared && transfer.prepared.size < minBytes
                  ? t(
                        'filament-forms::components.file_upload.errors.too_small',
                        { size: formatFileSize(minBytes) },
                    )
                  : [props.uploadFailedMessage, failureReason(t, error)]
                        .filter(Boolean)
                        .join(' ')
        return (
            <span role="alert">
                {message}
                {error?.retryAfter
                    ? ` ${t('filament-forms::components.file_upload.errors.retry_after', { seconds: error.retryAfter, delay: `${error.retryAfter}s` })}`
                    : ''}
            </span>
        )
    }
    if (status === 'uploading') {
        return (
            <>
                <span role="status">
                    {props.uploadingMessage} {progress}%
                </span>
                <progress
                    aria-label={transfer.name}
                    max={100}
                    value={progress}
                />
            </>
        )
    }
    const messages = {
        queued: 'filament-forms::components.file_upload.status.queued',
        preparing: 'filament-forms::components.file_upload.status.preparing',
        ready: 'filament-forms::components.file_upload.status.ready',
        editing: 'filament-forms::components.file_upload.status.editing',
    }
    return <span role="status">{t(messages[status])}</span>
}

/** What the user can do about a failed request. Server errors only need the retry button. */
function failureReason(t: Translate, error: UploadError | undefined) {
    if (error?.csrfTokenMismatch || error?.status === 401) {
        return t('filament-forms::components.file_upload.errors.expired')
    }

    switch (error?.status) {
        case 0:
            return t('filament-forms::components.file_upload.errors.connection')
        case 422:
            return t('filament-forms::components.file_upload.errors.rejected')
        case 429:
            return t(
                'filament-forms::components.file_upload.errors.too_many_uploads',
            )
    }
}

function TransferActions({
    transfer,
    disabled,
    retry,
    cancel,
}: {
    transfer: Transfer
    disabled: boolean
    retry?: () => void
    cancel: () => void
}) {
    const t = useTranslations()
    const failed = transfer.status === 'failed'
    return (
        <>
            {failed &&
                retry &&
                !(transfer.error instanceof ImageExportError) && (
                    <button
                        type="button"
                        aria-description={transfer.name}
                        disabled={disabled}
                        onClick={retry}
                    >
                        {transfer.invalidSize
                            ? t(
                                  'filament-forms::components.file_upload.actions.edit_again.label',
                              )
                            : t(
                                  'filament-forms::components.file_upload.actions.retry.label',
                              )}
                    </button>
                )}
            <button
                type="button"
                aria-description={transfer.name}
                disabled={disabled}
                onClick={cancel}
            >
                {failed
                    ? t(
                          'filament-forms::components.file_upload.actions.dismiss.label',
                      )
                    : t(
                          'filament-forms::components.file_upload.actions.cancel.label',
                      )}
            </button>
        </>
    )
}

function openUrl(file: UploadFile) {
    if (
        mediaKind(file.mimeType) ||
        file.mimeType === 'application/pdf' ||
        file.mimeType === 'text/plain'
    )
        return file.openUrl ?? file.previewUrl
}

function MediaPreview({
    url,
    kind: Player,
    name,
    onError,
}: {
    url: string
    kind: MediaKind
    name: string
    onError: () => void
}) {
    if (Player === 'image')
        return (
            <img
                className="fi-fo-file-upload-item-preview"
                src={url}
                alt=""
                onError={onError}
                draggable={false}
            />
        )
    return (
        <Player
            className="fi-fo-file-upload-item-media"
            aria-label={name}
            src={url}
            preload="metadata"
            onError={onError}
            controls
            playsInline={Player === 'video'}
        />
    )
}

function LocalPreview({ file, kind }: { file: File; kind: MediaKind }) {
    const t = useTranslations()
    const [url, setUrl] = useState<string | null>()
    useLayoutEffect(() => {
        const preview = URL.createObjectURL(file)
        let active = true
        if (kind === 'image') {
            // Keep the original visible until the resized or cropped image can paint.
            const image = new Image()
            image.src = preview
            void image.decode().then(
                () => {
                    if (active) setUrl(preview)
                },
                () => {
                    if (active) setUrl(null)
                },
            )
        } else setUrl(preview)

        return () => {
            active = false
            URL.revokeObjectURL(preview)
        }
    }, [file, kind])

    if (url === null)
        return (
            <span role="status">
                {t('filament-forms::components.file_upload.errors.preview')}
            </span>
        )
    if (!url)
        return (
            <span
                className="fi-fo-file-upload-item-preview"
                aria-hidden="true"
            />
        )
    return (
        <MediaPreview
            url={url}
            kind={kind}
            name={file.name}
            onError={() => setUrl(null)}
        />
    )
}

function FileDetails({
    saved,
    target,
    props,
    edit,
    remove,
    entryName,
    editTransfer,
    children,
}: {
    saved: SavedFile
    target: UploadTarget
    props: FileUploadFieldProps
    edit?: (source: Transfer['source']) => void
    remove?: () => void
    entryName: string
    editTransfer?: Transfer
    children?: ReactNode
}) {
    const t = useTranslations()
    const editing = !!editTransfer && editTransfer.status !== 'failed'
    const [metadata, setMetadata] = useState<
        UploadFile | UploadError | undefined
    >(saved.metadata)
    const [attempt, setAttempt] = useState(0)
    const [previewFailed, setPreviewFailed] = useState(false)
    const { previewable, fetchFileInformation } = props
    const { reference, local } = saved
    const lookup = fetchFileInformation || reference.startsWith('tmp:')
    const [following, setFollowing] = useState(false)
    const [ready, setReady] = useState<'download' | 'open'>()
    const navigation = useRef<AbortController | null>(null)

    const load = useCallback(
        async (signal: AbortSignal, forEdit = false) => {
            setReady(undefined)
            const file = await resolveUpload(target, reference, signal).catch(
                (error) =>
                    error instanceof UploadError ? error : new UploadError(0),
            )
            // The edit transfer owns transient errors. Keep the last good preview until access changes.
            if (
                forEdit &&
                file instanceof UploadError &&
                (file.status === 0 || file.status === 429 || file.status >= 500)
            )
                return file
            if (!signal.aborted) {
                setMetadata(file)
                setPreviewFailed(false)
            }
            return file
        },
        [target, reference],
    )

    async function original(signal: AbortSignal) {
        const file = await load(signal, true)
        signal.throwIfAborted()
        if (file instanceof UploadError) throw file
        return file
    }

    function refresh() {
        setMetadata(undefined)
        setPreviewFailed(false)
        setAttempt(attempt + 1)
    }

    useEffect(() => {
        if (!lookup || editing || metadata !== undefined) return
        const controller = new AbortController()
        void load(controller.signal)
        return () => controller.abort()
    }, [load, lookup, editing, metadata])

    useLayoutEffect(() => {
        if (editing) setFollowing(false)
        return () => {
            navigation.current?.abort()
            navigation.current = null
        }
    }, [editing])

    async function follow(event: MouseEvent<HTMLAnchorElement>) {
        if (event.button > 1) return
        event.preventDefault()
        if (navigation.current) return
        const link = event.currentTarget
        const controller = new AbortController()
        navigation.current = controller
        setFollowing(true)
        const fresh = await load(controller.signal)
        if (controller.signal.aborted) return
        navigation.current = null
        setFollowing(false)
        if (fresh instanceof UploadError || !link.isConnected) return

        const action = link.hasAttribute('download') ? 'download' : 'open'
        const url = action === 'open' ? openUrl(fresh) : fresh.downloadUrl
        if (!url) return
        // A slow lookup can outlive the gesture that allows opening a new tab.
        if (!navigator.userActivation.isActive) {
            setReady(action)
            return
        }
        const destination = link.cloneNode(false) as HTMLAnchorElement
        destination.href = url
        destination.click()
    }

    const error = metadata instanceof UploadError ? metadata : undefined
    const file = metadata instanceof UploadError ? undefined : metadata
    const kind = local?.kind ?? (file && mediaKind(file.mimeType))
    const image = kind === 'image'
    const thumbnail =
        kind === 'audio' || kind === 'video' ? undefined : file?.thumbnailUrl
    const preview = thumbnail ?? (kind && file?.previewUrl)
    const previewKind = thumbnail ? 'image' : kind
    const open = file && openUrl(file)
    const readyUrl = ready === 'download' ? file?.downloadUrl : open
    const name =
        saved.name ??
        (image
            ? t('filament-forms::components.file_upload.image')
            : t('filament-forms::components.file_upload.attachment'))
    const showPreview = previewable && !previewFailed && preview && previewKind

    return (
        <>
            {showPreview && !local && (
                <MediaPreview
                    url={preview}
                    name={name}
                    kind={previewKind}
                    onError={() => {
                        if (!attempt && !editing && !navigation.current)
                            refresh()
                        else setPreviewFailed(true)
                    }}
                />
            )}
            {previewable && !local && !showPreview && !props.avatar && (
                <span className="fi-fo-file-upload-icon">
                    <Icon alias={icons.document} />
                </span>
            )}
            <div
                className="fi-fo-file-upload-item-info"
                data-text-only={
                    (!previewable &&
                        props.panelLayout === null &&
                        !props.avatar) ||
                    undefined
                }
            >
                <bdi>{name}</bdi>
                {following ? (
                    <span role="status">
                        {t(
                            'filament-forms::components.file_upload.status.loading',
                        )}
                    </span>
                ) : editTransfer && !error ? (
                    <TransferStatus transfer={editTransfer} props={props} />
                ) : file ? (
                    <span>
                        {file.mimeType.split('/').pop()?.toUpperCase()} ·{' '}
                        {formatFileSize(file.size)}
                    </span>
                ) : error ? (
                    <span role="alert">
                        {error.status === 429
                            ? t(
                                  'filament-forms::components.file_upload.errors.too_many_requests',
                              )
                            : t(
                                  'filament-forms::components.file_upload.errors.unavailable',
                              )}
                        {error.retryAfter
                            ? ` ${t('filament-forms::components.file_upload.errors.retry_after', { seconds: error.retryAfter, delay: `${error.retryAfter}s` })}`
                            : ''}{' '}
                        <button
                            type="button"
                            disabled={editing}
                            onClick={refresh}
                        >
                            {editTransfer
                                ? t(
                                      'filament-forms::components.file_upload.actions.retry_details.label',
                                  )
                                : t(
                                      'filament-forms::components.file_upload.actions.retry.label',
                                  )}
                        </button>
                    </span>
                ) : (
                    lookup && (
                        <span role="status">
                            {t(
                                'filament-forms::components.file_upload.status.loading',
                            )}
                        </span>
                    )
                )}
                {editTransfer && error && (
                    <TransferStatus transfer={editTransfer} props={props} />
                )}
                {ready &&
                    !editing &&
                    readyUrl &&
                    (ready === 'download'
                        ? props.downloadable
                        : props.openable) && (
                        <span role="status">
                            {t(
                                'filament-forms::components.file_upload.status.link_ready',
                            )}{' '}
                            <a
                                href={readyUrl}
                                download={ready === 'download'}
                                target="_blank"
                                rel="noopener noreferrer"
                                onClick={() => setReady(undefined)}
                            >
                                {ready === 'download'
                                    ? t(
                                          'filament-forms::components.file_upload.actions.download_file.label',
                                      )
                                    : t(
                                          'filament-forms::components.file_upload.actions.open_file.label',
                                      )}
                            </a>
                        </span>
                    )}
                {previewable && previewFailed && (
                    <span role="status">
                        {t(
                            'filament-forms::components.file_upload.errors.preview',
                        )}{' '}
                        <button
                            type="button"
                            disabled={editing || following}
                            onClick={refresh}
                        >
                            {t(
                                'filament-forms::components.file_upload.actions.retry_preview.label',
                            )}
                        </button>
                    </span>
                )}
            </div>
            <div className="fi-fo-file-upload-item-actions">
                {props.image?.imageEditor &&
                    edit &&
                    image &&
                    (saved.original || file?.previewUrl) && (
                        <button
                            type="button"
                            aria-label={t(
                                'filament-forms::components.file_upload.actions.edit.aria_label',
                                { name },
                            )}
                            title={t(
                                'filament-forms::components.file_upload.actions.edit.label',
                            )}
                            disabled={following}
                            onClick={() => edit(saved.original ?? original)}
                        >
                            <Icon alias={icons.edit} />
                        </button>
                    )}
                {!editing && props.openable && open && (
                    <a
                        href={open}
                        onClick={follow}
                        onAuxClick={follow}
                        aria-label={t(
                            'filament-forms::components.file_upload.actions.open.aria_label',
                            { name },
                        )}
                        title={t(
                            'filament-forms::components.file_upload.actions.open.label',
                        )}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <Icon alias={icons.open} />
                    </a>
                )}
                {!editing && props.downloadable && file?.downloadUrl && (
                    <a
                        href={file.downloadUrl}
                        onClick={follow}
                        onAuxClick={follow}
                        aria-label={t(
                            'filament-forms::components.file_upload.actions.download.aria_label',
                            { name },
                        )}
                        title={t(
                            'filament-forms::components.file_upload.actions.download.label',
                        )}
                        download
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <Icon alias={icons.download} />
                    </a>
                )}
                {remove && (
                    <button
                        type="button"
                        aria-label={t(
                            'filament-forms::components.file_upload.actions.remove.aria_label',
                            { name: entryName },
                        )}
                        className="fi-fo-file-upload-item-remove"
                        title={t(
                            'filament-forms::components.file_upload.actions.remove.label',
                        )}
                        onClick={remove}
                    >
                        <Icon alias={icons.remove} />
                    </button>
                )}
                {children}
            </div>
        </>
    )
}

function ExampleCsvLink({ csv }: { csv: string }) {
    const t = useTranslations()
    const [url, setUrl] = useState<string>()

    useLayoutEffect(() => {
        const url = URL.createObjectURL(
            new Blob([csv], { type: 'text/csv;charset=utf-8' }),
        )
        setUrl(url)
        return () => URL.revokeObjectURL(url)
    }, [csv])

    if (!url) return null

    return (
        <Link
            size="sm"
            render={
                <a
                    href={url}
                    download={t(
                        'filament-actions::import.example_csv.file_name',
                    )}
                />
            }
        >
            <Icon alias={icons.download} size="sm" />
            {t('filament-actions::import.modal.actions.download_example.label')}
        </Link>
    )
}

/** Binds a file field to its own upload capability or the page action's. */
export function FileUpload({
    componentKey,
    slots,
    ...props
}: FileUploadFieldProps & {
    componentKey: string
    slots?: Record<string, ReactNode>
}) {
    const field = useField(props)
    const target = useUploadTarget(componentKey, props.uploadTarget)
    const {
        name,
        direct,
        disabled,
        multiple,
        withFileNames,
        image,
        maxFiles,
        maxParallelUploads,
    } = props
    const identity = JSON.stringify([
        name,
        componentKey,
        props.uploadTarget,
        target.form,
        target.methodsUrl,
        target.revision,
        direct,
        props.chunkSize,
        props.minSize,
        props.maxSize,
        props.acceptedFileTypes,
        props.fetchFileInformation,
        disabled,
        multiple,
        withFileNames,
        // A live response may serialize unchanged settings in a different order.
        image &&
            Object.entries(image).sort(([left], [right]) =>
                left.localeCompare(right),
            ),
        maxFiles,
        maxParallelUploads,
    ])

    if (props.exampleCsv) {
        slots = {
            ...slots,
            hintActions: (
                <>
                    {slots?.hintActions}
                    <ExampleCsvLink csv={props.exampleCsv} />
                </>
            ),
        }
    }

    return (
        <FileUploadControl
            key={identity}
            {...props}
            disabled={disabled || target.methodsUrl === null}
            target={target}
            field={field}
            slots={slots}
        />
    )
}

function FileUploadControl(
    props: FileUploadFieldProps & {
        target: UploadTarget
        field: ReturnType<typeof useField>
        slots?: Record<string, ReactNode>
    },
) {
    const t = useTranslations()
    const { field } = props
    const queue = useUploadQueue(props, props.target, field)
    const { entries, disabled, editor } = queue
    const {
        label,
        multiple,
        helperText,
        maxFiles,
        acceptedFileTypes,
        mimeTypeMap,
        avatar,
    } = props
    const { minBytes, maxBytes } = sizeLimits(props)
    const [rejection, setRejection] = useState('')
    const reorderable = !disabled && props.reorderable && entries.length > 1
    const grid = props.panelLayout === 'grid' && !avatar
    const transforms = props.image !== null
    const full = multiple && entries.length >= maxFiles
    const picker = useRef<HTMLDivElement>(null)
    const [controller] = useState(createFileInputController)
    useEffect(() => {
        const element = picker.current
        if (!element) return
        // A paste meant for a full or disabled picker must not replace another file.
        pasteTargets.set(
            element,
            props.pasteable && !disabled && !full ? controller : null,
        )
        document.addEventListener('paste', pasteFiles)
        return () => {
            pasteTargets.delete(element)
            if (!pasteTargets.size)
                document.removeEventListener('paste', pasteFiles)
        }
    }, [controller, props.pasteable, disabled, full])
    const limit = formatFileSize(maxBytes)
    const types = props.exampleCsv
        ? ['CSV']
        : acceptedFileTypes.map((type) => type.split('/')[1].toUpperCase())
    if (props.image?.editableSvgs)
        types.push(t('filament-forms::components.file_upload.svg_to_png'))

    return (
        <FieldWrapper
            {...props}
            disabled={disabled}
            className={[
                'fi-fo-file-upload',
                avatar && 'fi-fo-file-upload-avatar',
            ]
                .filter(Boolean)
                .join(' ')}
            rootProps={{ 'data-panel-layout': grid ? 'grid' : undefined }}
            // The file picker is a button, which can't expose a required state.
            announceRequired
        >
            <div
                {...withInputAttributes(props.extraAttributes, {
                    className: 'fi-fo-file-upload-input-ctn',
                    ref: picker,
                })}
            >
                <FileInput
                    controller={controller}
                    announcement={({ added, removed, rejected }) =>
                        [
                            added.length &&
                                t(
                                    'filament-forms::components.file_upload.announcements.accepted',
                                    { count: added.length },
                                ),
                            removed.length &&
                                t(
                                    'filament-forms::components.file_upload.announcements.removed',
                                    {
                                        names: removed
                                            .map((file) => file.name)
                                            .join(', '),
                                    },
                                ),
                            rejected.length &&
                                t(
                                    'filament-forms::components.file_upload.announcements.rejected',
                                    { count: rejected.length },
                                ),
                        ]
                            .filter(Boolean)
                            .join(' ')
                    }
                    value={[]}
                    multiple={multiple}
                    disabled={disabled || full}
                    accept={[
                        ...acceptedFileTypes,
                        ...(props.image?.editableSvgs ? ['image/svg+xml'] : []),
                        ...Object.keys(mimeTypeMap).map(
                            (extension) => `.${extension}`,
                        ),
                    ]}
                    minSize={transforms ? undefined : minBytes}
                    maxSize={transforms ? undefined : maxBytes}
                    maxFiles={
                        multiple ? Math.max(1, maxFiles - entries.length) : 1
                    }
                    validate={(file) =>
                        props.withFileNames &&
                        (!file.name.trim() ||
                            /[\\/\p{Cc}]/u.test(file.name) ||
                            new TextEncoder().encode(file.name).length > 255)
                            ? 'name'
                            : null
                    }
                    onReject={([rejected], details) => {
                        if (details.reason === 'paste' && !props.pasteable)
                            return
                        setRejection(
                            rejected.reasons.includes('too-many-files')
                                ? t(
                                      'filament-forms::components.file_upload.errors.too_many_files',
                                      { count: maxFiles },
                                  )
                                : rejected.reasons.includes('file-too-small')
                                  ? t(
                                        'filament-forms::components.file_upload.errors.too_small',
                                        { size: formatFileSize(minBytes) },
                                    )
                                  : rejected.reasons.includes('name')
                                    ? t(
                                          'filament-forms::components.file_upload.errors.name',
                                      )
                                    : t(
                                          'filament-forms::components.file_upload.errors.invalid',
                                          {
                                              types: types.join(
                                                  ` ${t('filament-forms::components.file_upload.or')} `,
                                              ),
                                              limit,
                                          },
                                      ),
                        )
                    }}
                    onValueChange={(files, details) => {
                        if (
                            !files.length ||
                            (details.reason === 'paste' && !props.pasteable)
                        )
                            return
                        setRejection('')
                        queue.add(
                            files.map((file) => {
                                if (
                                    acceptedFileTypes.includes(file.type) ||
                                    (props.image?.editableSvgs &&
                                        file.type === 'image/svg+xml')
                                )
                                    return file
                                const extension = file.name
                                    .slice(file.name.lastIndexOf('.') + 1)
                                    .toLowerCase()
                                if (!Object.hasOwn(mimeTypeMap, extension))
                                    return file
                                return new File([file], file.name, {
                                    type: mimeTypeMap[extension],
                                    lastModified: file.lastModified,
                                })
                            }),
                        )
                    }}
                >
                    <FileInputDropzone
                        className="fi-fo-file-upload-dropzone"
                        data-upload-zone=""
                    >
                        <span className="fi-fo-file-upload-icon">
                            <Icon alias={icons[avatar ? 'avatar' : 'upload']} />
                        </span>
                        <div className="fi-fo-file-upload-placeholder">
                            <FileInputTrigger
                                {...withInputAttributes(
                                    props.extraInputAttributes,
                                    {
                                        id: field.id,
                                        'aria-invalid':
                                            !!field.error || undefined,
                                        'aria-describedby':
                                            [
                                                helperText &&
                                                    field.descriptionId,
                                                field.error && field.errorId,
                                            ]
                                                .filter(Boolean)
                                                .join(' ') || undefined,
                                    },
                                )}
                            >
                                {full
                                    ? t(
                                          'filament-forms::components.file_upload.limit_reached',
                                      )
                                    : props.placeholder}
                            </FileInputTrigger>
                            {!full && !disabled && (
                                <span className="fi-fo-file-upload-drop-hint">
                                    {' '}
                                    {t(
                                        'filament-forms::components.file_upload.drop_hint',
                                    )}
                                </span>
                            )}
                        </div>
                        <span className="fi-fo-file-upload-limits">
                            {types.join(', ')} ·{' '}
                            {multiple
                                ? t(
                                      'filament-forms::components.file_upload.per_file',
                                      { limit },
                                  )
                                : limit}
                        </span>
                        {multiple && (
                            <span
                                className="fi-fo-file-upload-count"
                                dir="auto"
                            >
                                {t(
                                    'filament-forms::components.file_upload.count',
                                    { count: entries.length, max: maxFiles },
                                )}
                            </span>
                        )}
                    </FileInputDropzone>
                </FileInput>
                {rejection && (
                    <div
                        role="alert"
                        className="fi-fo-field-wrp-error-message fi-fo-file-upload-error-message"
                    >
                        {rejection}
                    </div>
                )}
                {entries.length > 0 && (
                    <UploadList
                        label={label}
                        entries={entries}
                        grid={grid}
                        reorderable={reorderable}
                        onReorder={queue.reorder}
                    >
                        {(entry, name, handle) => {
                            const { saved } = entry
                            const editingSaved =
                                entry.transfer?.editor === 'existing'
                            // The dialog owns the draft. Only show work outside it in the saved row.
                            const transfer =
                                editingSaved &&
                                entry.transfer?.status === 'editing'
                                    ? undefined
                                    : entry.transfer
                            const failed = transfer?.status === 'failed'
                            const pending =
                                transfer?.prepared ?? transfer?.source
                            const pendingKind =
                                pending instanceof File &&
                                mediaKind(pending.type)
                            const actions = transfer && (
                                <TransferActions
                                    transfer={transfer}
                                    disabled={disabled}
                                    retry={
                                        transfer.invalidSize &&
                                        !props.image?.imageEditor
                                            ? undefined
                                            : () => queue.retry(entry)
                                    }
                                    cancel={() => queue.remove(entry)}
                                />
                            )
                            return (
                                <>
                                    {handle}
                                    {props.previewable && saved?.local && (
                                        <div
                                            key={saved.local.id}
                                            className="fi-fo-file-upload-item-local"
                                        >
                                            <LocalPreview
                                                file={saved.local.file}
                                                kind={saved.local.kind}
                                            />
                                        </div>
                                    )}
                                    {saved && (
                                        <FileDetails
                                            key={`saved:${saved.reference}`}
                                            saved={saved}
                                            target={props.target}
                                            props={props}
                                            entryName={name}
                                            remove={
                                                disabled ||
                                                transfer ||
                                                !props.deletable
                                                    ? undefined
                                                    : () => {
                                                          setRejection('')
                                                          queue.remove(entry)
                                                      }
                                            }
                                            editTransfer={
                                                editingSaved
                                                    ? transfer
                                                    : undefined
                                            }
                                            edit={
                                                disabled || transfer
                                                    ? undefined
                                                    : (file) =>
                                                          queue.edit(
                                                              entry,
                                                              file,
                                                          )
                                            }
                                        >
                                            {editingSaved && actions}
                                        </FileDetails>
                                    )}
                                    {transfer && !editingSaved && (
                                        <div
                                            key={transfer.id}
                                            className="fi-fo-file-upload-item-transfer"
                                            data-text-only={
                                                (!props.previewable &&
                                                    !grid &&
                                                    !avatar) ||
                                                undefined
                                            }
                                        >
                                            {props.previewable &&
                                                !(avatar && failed) &&
                                                pendingKind && (
                                                    <LocalPreview
                                                        file={pending}
                                                        kind={pendingKind}
                                                    />
                                                )}
                                            <div className="fi-fo-file-upload-item-info">
                                                <bdi>{name}</bdi>
                                                <TransferStatus
                                                    transfer={transfer}
                                                    props={props}
                                                />
                                            </div>
                                            {actions}
                                        </div>
                                    )}
                                </>
                            )
                        }}
                    </UploadList>
                )}
            </div>
            {props.image && editor && (
                <UploadImageEditor
                    key={editor.key}
                    image={props.image}
                    file={editor.file}
                    onApply={editor.onApply}
                    onCancel={editor.onCancel}
                />
            )}
        </FieldWrapper>
    )
}
