import { useLayoutEffect, useRef, useState } from 'react'

import type {
    FileUploadFieldProps,
    FormValue,
    UploadFile,
} from '../core/contract'
import { sameValue } from '../core/expression'
import {
    type MediaKind,
    mediaKind,
    UploadError,
    type UploadTarget,
    UploadTransfer,
} from '../core/upload'
import {
    ImageExportError,
    prepareImage,
    withoutExif,
} from '../core/upload-image'
import type { useField } from './component-methods'
import { useFormContext } from './form'
import { useTranslations } from './translations'

export interface SavedFile {
    reference: string
    name?: string
    metadata?: UploadFile
    local?: { id: number; file: File; kind: MediaKind }
    original?: File
}

export interface Transfer {
    id: number
    name: string
    source: File | ((signal: AbortSignal) => Promise<UploadFile>)
    status:
        'queued' | 'preparing' | 'ready' | 'editing' | 'uploading' | 'failed'
    controller: UploadTransfer
    editor?: 'existing' | 'selection'
    prepared?: File
    invalidSize?: boolean
    progress?: number
    error?: UploadError | ImageExportError
}

// A replacement occupies the original file's position without removing its
// reference until the server has accepted the new file.
export interface Entry {
    id: number
    saved?: SavedFile
    transfer?: Transfer
}

function initialEntries(value: FormValue, start = 0): Entry[] {
    return (Array.isArray(value) ? value : [value]).flatMap((item) => {
        if (typeof item === 'string' && item)
            return [{ id: start++, saved: { reference: item } }]
        if (
            item &&
            typeof item === 'object' &&
            !Array.isArray(item) &&
            typeof item.reference === 'string' &&
            typeof item.name === 'string'
        ) {
            return [
                {
                    id: start++,
                    saved: { reference: item.reference, name: item.name },
                },
            ]
        }
        return []
    })
}

/** Converts the field's size limits from kilobytes to bytes. Without a minimum, any nonempty file passes. */
export function sizeLimits({ minSize, maxSize }: FileUploadFieldProps) {
    return {
        minBytes: minSize === null ? 1 : minSize * 1024,
        maxBytes: maxSize * 1024,
    }
}

export function canCloneFiles(value: FormValue) {
    return initialEntries(value).every(
        (entry) => !entry.saved?.reference.startsWith('tmp:'),
    )
}

export function useUploadQueue(
    props: FileUploadFieldProps,
    target: UploadTarget,
    field: ReturnType<typeof useField>,
) {
    const t = useTranslations()
    const form = useFormContext()
    const [entries, setEntries] = useState(() => initialEntries(field.value))
    // A second completion can arrive before React renders the first one.
    const current = useRef(entries)
    const nextId = useRef(entries.length)
    const expected = useRef(field.value)
    const release = useRef<() => void>(undefined)
    const commit = useRef(field.commit)
    const disabled = props.disabled || form.submitting

    function stop() {
        for (const entry of current.current) entry.transfer?.controller.abort()
        release.current?.()
        release.current = undefined
    }

    useLayoutEffect(() => stop, [])
    useLayoutEffect(() => {
        commit.current = field.commit
        if (sameValue(field.value, expected.current)) return
        stop()
        expected.current = field.value
        current.current = initialEntries(field.value, nextId.current)
        nextId.current += current.current.length
        setEntries(current.current)
    })

    function show(next: Entry[]) {
        current.current = next
        setEntries(next)
    }

    function save() {
        const files: FormValue[] = []
        for (const { saved } of current.current) {
            if (!saved) continue
            files.push(
                props.withFileNames
                    ? { reference: saved.reference, name: saved.name! }
                    : saved.reference,
            )
        }
        expected.current = props.multiple ? files : (files[0] ?? null)
        commit.current(expected.current)
    }

    function update(controller: UploadTransfer, change: Partial<Transfer>) {
        if (controller.signal.aborted) return
        show(
            current.current.map((entry) =>
                entry.transfer?.controller === controller
                    ? { ...entry, transfer: { ...entry.transfer, ...change } }
                    : entry,
            ),
        )
    }

    async function run(transfer: Transfer) {
        const { controller, source, name } = transfer
        const { signal } = controller
        let file: File, metadata: UploadFile
        try {
            if (transfer.prepared) {
                file = transfer.prepared
            } else {
                if (!(source instanceof File)) {
                    const preview = await source(signal)
                    if (!preview.previewUrl) throw new UploadError(404)
                    const response = await fetch(preview.previewUrl, { signal })
                    if (!response.ok) throw new UploadError(response.status)
                    const blob = await response.blob()
                    file = new File([blob], name, { type: preview.mimeType })
                } else file = source

                if (props.image) {
                    if (!props.image.orientImagesFromExif) {
                        file = await withoutExif(file)
                        signal.throwIfAborted()
                    }
                    const prepared = transfer.editor
                        ? null
                        : await prepareImage(file, props.image, signal, t)
                    if (!prepared) {
                        update(controller, { status: 'ready', source: file })
                        schedule()
                        return
                    }
                    file = prepared
                }
            }
            signal.throwIfAborted()

            const { minBytes, maxBytes } = sizeLimits(props)
            const tooLarge = file.size > maxBytes
            if (tooLarge || file.size < minBytes) {
                update(controller, {
                    status: 'failed',
                    prepared: file,
                    invalidSize: true,
                    error: new UploadError(tooLarge ? 413 : 422),
                })
                schedule()
                return
            }

            update(controller, {
                status: 'uploading',
                progress: 0,
                prepared: file,
            })
            metadata = await controller.upload(file, (progress) =>
                update(controller, { progress }),
            )
        } catch (error) {
            if (signal.aborted) return
            update(controller, {
                status: 'failed',
                error:
                    error instanceof UploadError ||
                    error instanceof ImageExportError
                        ? error
                        : undefined,
            })
            schedule()
            return
        }
        if (signal.aborted) return
        const kind = mediaKind(metadata.mimeType)
        show(
            current.current.map((entry) => {
                if (entry.transfer?.controller !== controller) return entry

                const saved: SavedFile = {
                    name: file.name,
                    reference: metadata.reference,
                    metadata,
                }
                if (kind && kind === mediaKind(file.type)) {
                    const id =
                        transfer.editor === 'existing'
                            ? (entry.saved?.local?.id ?? transfer.id)
                            : transfer.id
                    saved.local = { id, file, kind }
                }
                if (props.image?.imageEditor && source instanceof File)
                    saved.original = source

                return { id: entry.id, saved }
            }),
        )
        save()
        schedule()
    }

    function schedule() {
        const pending = current.current.flatMap(({ transfer }) =>
            transfer && transfer.status !== 'failed' ? [transfer] : [],
        )
        if (!pending.length) {
            release.current?.()
            release.current = undefined
            return
        }
        // A slower decode must not replace the crop already in progress.
        if (!pending.some((transfer) => transfer.status === 'editing')) {
            const ready = pending.find(
                (transfer) => transfer.status === 'ready',
            )
            if (ready) update(ready.controller, { status: 'editing' })
        }
        const queued = pending.filter(
            (transfer) => transfer.status === 'queued',
        )
        const available =
            props.maxParallelUploads - (pending.length - queued.length)
        const starting = queued.slice(0, Math.max(0, available))
        for (const transfer of starting) {
            update(transfer.controller, { status: 'preparing' })
        }
        for (const transfer of starting) void run(transfer)
    }

    function enqueue(
        files: File[],
        replace?: Entry,
        source?: Transfer['source'],
    ) {
        if (disabled) return
        release.current ??= form.beginUpload()
        if (!release.current) return

        function queued(source: Transfer['source'], name: string): Transfer {
            return {
                id: nextId.current++,
                source,
                name,
                status: 'queued',
                controller: new UploadTransfer(
                    target,
                    props.direct,
                    props.chunkSize,
                ),
            }
        }

        if (replace) {
            const previous = replace.transfer
            let transfer: Transfer
            if (!previous) {
                transfer = {
                    ...queued(
                        source!,
                        replace.saved!.name ??
                            t('filament-forms::components.file_upload.image'),
                    ),
                    editor: 'existing',
                }
            } else if (previous.invalidSize && props.image?.imageEditor) {
                transfer = {
                    ...queued(previous.source, previous.name),
                    editor: previous.editor ?? 'selection',
                }
            } else {
                transfer = {
                    ...previous,
                    status: 'queued',
                    error: undefined,
                }
            }
            show(
                current.current.map((entry) =>
                    entry === replace ? { ...entry, transfer } : entry,
                ),
            )
        } else if (!props.multiple) {
            const entry = current.current[0]
            entry?.transfer?.controller.abort()
            show([
                {
                    id: entry?.id ?? nextId.current++,
                    saved: entry?.saved,
                    transfer: queued(files[0], files[0].name),
                },
            ])
        } else {
            const added = files.map((file) => ({
                id: nextId.current++,
                transfer: queued(file, file.name),
            }))
            show([...current.current, ...added])
        }
        schedule()
    }

    function remove(entry: Entry) {
        // A transfer can finish before React replaces its Cancel button.
        const currentEntry = current.current.find(
            (item) => item.id === entry.id,
        )
        if (
            currentEntry?.transfer?.controller !== entry.transfer?.controller ||
            currentEntry?.saved !== entry.saved
        )
            return
        entry.transfer?.controller.abort()
        show(
            current.current.flatMap((item) => {
                if (item.id !== entry.id) return [item]
                return item.transfer && item.saved
                    ? [{ ...item, transfer: undefined }]
                    : []
            }),
        )
        if (!entry.transfer) save()
        schedule()
    }

    function reorder(order: string[]) {
        const files = new Map(
            current.current.map((entry) => [String(entry.id), entry]),
        )
        if (
            disabled ||
            !props.reorderable ||
            order.length !== files.size ||
            order.some((id) => !files.has(id))
        )
            return
        show(order.map((id) => files.get(id)!))
        save()
    }

    const editing = entries.find(
        (entry) => entry.transfer?.status === 'editing',
    )
    return {
        entries,
        disabled,
        remove,
        reorder,
        add: (files: File[]) => enqueue(files),
        retry: (entry: Entry) => enqueue([], entry),
        edit: (entry: Entry, source: Transfer['source']) =>
            enqueue([], entry, source),
        editor: editing && {
            key: editing.id,
            file: editing.transfer!.source as File,
            onApply: (prepared: File) => {
                update(editing.transfer!.controller, {
                    prepared,
                    status: 'queued',
                })
                schedule()
            },
            onCancel: () => remove(editing),
        },
    }
}
