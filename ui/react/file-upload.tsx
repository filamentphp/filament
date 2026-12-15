import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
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
import { ImageExportError } from '../core/upload-image'
import { useField } from './component-methods'
import { withInputAttributes } from './input-attributes'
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
    upload: 'M12 16V3m-5 5 5-5 5 5M4 15v3a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-3',
    avatar: 'M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0M4 21a8 6 0 0 1 16 0',
    document:
        'M6 2h8l5 5v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2ZM13 2v6h6M8 13h7m-7 4h5',
    edit: 'm4 16 13-13a2 2 0 0 1 3 3L7 19l-4 1 1-4ZM14 6l3 3',
    open: 'M14 4h6v6m0-6L10 14M9 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4',
    download: 'M12 3v13m-5-5 5 5 5-5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2',
    remove: 'M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7',
}

function FileIcon({ name }: { name: keyof typeof icons }) {
    return (
        <svg
            width="18"
            height="18"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.75"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            <path d={icons[name]} />
        </svg>
    )
}

function TransferStatus({
    transfer,
    props,
}: {
    transfer: Transfer
    props: FileUploadFieldProps
}) {
    const { status, error, progress } = transfer
    if (status === 'failed') {
        if (error instanceof ImageExportError)
            return (
                <span role="alert">
                    {props.uploadFailedMessage || error.message}
                </span>
            )

        const { minBytes, maxBytes } = sizeLimits(props)
        const message =
            error?.status === 413
                ? `File exceeds ${formatFileSize(maxBytes)}.`
                : transfer.prepared && transfer.prepared.size < minBytes
                  ? `Choose a file of at least ${formatFileSize(minBytes)}.`
                  : 'Upload failed.'
        return (
            <span role="alert">
                {props.uploadFailedMessage || message}
                {error?.retryAfter ? ` Try again in ${error.retryAfter}s.` : ''}
            </span>
        )
    }
    if (status === 'uploading') {
        return (
            <>
                <span role="status">
                    {props.uploadingMessage || 'Uploading…'} {progress}%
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
        queued: 'Waiting…',
        preparing: 'Preparing…',
        ready: 'Waiting to edit…',
        editing: 'Editing…',
    }
    return <span role="status">{messages[status]}</span>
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
                        {transfer.invalidSize ? 'Edit again' : 'Retry'}
                    </button>
                )}
            <button
                type="button"
                aria-description={transfer.name}
                disabled={disabled}
                onClick={cancel}
            >
                {failed ? 'Dismiss' : 'Cancel'}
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

    if (url === null) return <span role="status">Preview unavailable.</span>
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
    const name = saved.name ?? (image ? 'Image' : 'Attachment')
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
                    <FileIcon name="document" />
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
                    <span role="status">Loading file…</span>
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
                            ? 'Too many requests.'
                            : 'File unavailable.'}
                        {error.retryAfter
                            ? ` Try again in ${error.retryAfter}s.`
                            : ''}{' '}
                        <button
                            type="button"
                            disabled={editing}
                            onClick={refresh}
                        >
                            {editTransfer ? 'Retry file details' : 'Retry'}
                        </button>
                    </span>
                ) : (
                    lookup && <span role="status">Loading file…</span>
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
                            Link ready.{' '}
                            <a
                                href={readyUrl}
                                download={ready === 'download'}
                                target="_blank"
                                rel="noopener noreferrer"
                                onClick={() => setReady(undefined)}
                            >
                                {ready === 'download'
                                    ? 'Download file'
                                    : 'Open file'}
                            </a>
                        </span>
                    )}
                {previewable && previewFailed && (
                    <span role="status">
                        Preview unavailable.{' '}
                        <button
                            type="button"
                            disabled={editing || following}
                            onClick={refresh}
                        >
                            Retry preview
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
                            aria-label={`Edit ${name}`}
                            title="Edit image"
                            disabled={following}
                            onClick={() => edit(saved.original ?? original)}
                        >
                            <FileIcon name="edit" />
                        </button>
                    )}
                {!editing && props.openable && open && (
                    <a
                        href={open}
                        onClick={follow}
                        onAuxClick={follow}
                        aria-label={`Open ${name}`}
                        title="Open in a new tab"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <FileIcon name="open" />
                    </a>
                )}
                {!editing && props.downloadable && file?.downloadUrl && (
                    <a
                        href={file.downloadUrl}
                        onClick={follow}
                        onAuxClick={follow}
                        aria-label={`Download ${name}`}
                        title="Download"
                        download
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <FileIcon name="download" />
                    </a>
                )}
                {remove && (
                    <button
                        type="button"
                        aria-label={`Remove ${entryName}`}
                        className="fi-fo-file-upload-item-remove"
                        title="Remove"
                        onClick={remove}
                    >
                        <FileIcon name="remove" />
                    </button>
                )}
                {children}
            </div>
        </>
    )
}

/** Binds a file field to the upload capability at its absolute component key. */
export function FileUpload({
    componentKey,
    ...props
}: FileUploadFieldProps & { componentKey: string }) {
    const field = useField(props)
    const target = useUploadTarget(componentKey)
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
    return (
        <FileUploadControl
            key={identity}
            {...props}
            disabled={disabled || target.methodsUrl === null}
            target={target}
            field={field}
        />
    )
}

function FileUploadControl(
    props: FileUploadFieldProps & {
        target: UploadTarget
        field: ReturnType<typeof useField>
    },
) {
    const { field } = props
    const queue = useUploadQueue(props, props.target, field)
    const { entries, disabled, editor } = queue
    const {
        label,
        multiple,
        required,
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
    const types = acceptedFileTypes.map((type) =>
        type.split('/')[1].toUpperCase(),
    )
    if (props.image?.editableSvgs) types.push('SVG to PNG')

    return (
        <Field
            name={props.name}
            invalid={field.error ? true : undefined}
            disabled={disabled}
            className={[
                'fi-fo-field fi-fo-file-upload',
                avatar && 'fi-fo-file-upload-avatar',
            ]
                .filter(Boolean)
                .join(' ')}
            data-panel-layout={grid ? 'grid' : undefined}
        >
            <FieldLabel
                className="fi-fo-field-label"
                data-required={required || undefined}
            >
                {label}
                {required && (
                    <span className="fi-fo-file-upload-required">
                        {' '}
                        (required)
                    </span>
                )}
            </FieldLabel>
            <div className="fi-fo-file-upload-input-ctn" ref={picker}>
                <FileInput
                    controller={controller}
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
                                ? `Choose up to ${maxFiles} files.`
                                : rejected.reasons.includes('file-too-small')
                                  ? `Choose a file of at least ${formatFileSize(minBytes)}.`
                                  : rejected.reasons.includes('name')
                                    ? 'Choose a shorter file name without slashes or control characters.'
                                    : `Choose a ${types.join(' or ')} file up to ${limit}.`,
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
                            <FileIcon name={avatar ? 'avatar' : 'upload'} />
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
                                    ? 'File limit reached'
                                    : props.placeholder ||
                                      (multiple
                                          ? 'Choose files'
                                          : entries.length
                                            ? 'Replace file'
                                            : 'Choose file')}
                            </FileInputTrigger>
                            {!full && !disabled && (
                                <span className="fi-fo-file-upload-drop-hint">
                                    {' '}
                                    or drag and drop
                                </span>
                            )}
                        </div>
                        <span className="fi-fo-file-upload-limits">
                            {types.join(', ')} · {limit}
                            {multiple && ' per file'}
                        </span>
                        {multiple && (
                            <span
                                className="fi-fo-file-upload-count"
                                dir="auto"
                            >
                                {entries.length} of {maxFiles}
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
            {helperText && (
                <FieldDescription
                    id={field.descriptionId}
                    className="fi-fo-field-wrp-helper-text"
                >
                    {helperText}
                </FieldDescription>
            )}
            {field.error && (
                <FieldError
                    id={field.errorId}
                    match
                    className="fi-fo-field-wrp-error-message"
                >
                    {field.error}
                </FieldError>
            )}
            {props.image && editor && (
                <UploadImageEditor
                    key={editor.key}
                    image={props.image}
                    file={editor.file}
                    onApply={editor.onApply}
                    onCancel={editor.onCancel}
                />
            )}
        </Field>
    )
}
