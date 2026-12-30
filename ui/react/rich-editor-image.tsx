import { Node, type Editor } from '@tiptap/core'
import { closeHistory } from '@tiptap/pm/history'
import { NodeSelection, type Selection } from '@tiptap/pm/state'
import {
    NodeViewWrapper,
    ReactNodeViewRenderer,
    type NodeViewProps,
} from '@tiptap/react'
import { bindDrag } from '@ui-sdk/core'
import {
    createContext,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import { mediaKind, UploadError } from '../core/upload'
import { isSafeImageUrl } from './rich-content'
import { useTranslations } from './translations'
import type { useUpload } from './upload'

const maximumWidth = 10_000

export function isImageId(value: unknown): value is string {
    return (
        typeof value === 'string' &&
        value.length > 0 &&
        !/^\p{Z}|\p{Z}$|[\p{Cc}\p{Cs}\uFEFF\uFFFD]/u.test(value)
    )
}

export function imageAlt(value: unknown) {
    if (typeof value !== 'string') return ''
    const text = value
        .toWellFormed()
        .replace(/\r\n?/g, '\n')
        .replaceAll('\0', '\uFFFD')
    return Array.from(text).slice(0, 1000).join('')
}

export function imageWidth(value: unknown) {
    return typeof value === 'number' &&
        Number.isInteger(value) &&
        value > 0 &&
        value <= maximumWidth
        ? value
        : undefined
}

export function selectedImage(selection: Selection) {
    if (
        selection instanceof NodeSelection &&
        selection.node.type.name === 'image'
    )
        return selection.node
}

export function updateImage(
    editor: Editor,
    attributes: { alt?: string; width?: number | undefined },
) {
    const { selection, tr } = editor.state
    const image = selectedImage(selection)
    if (!editor.isEditable || !image) return
    for (const [name, value] of Object.entries(attributes)) {
        if (image.attrs[name] !== value)
            tr.setNodeAttribute(selection.from, name, value)
    }
    if (tr.docChanged) editor.view.dispatch(closeHistory(tr))
}

type Resolve = ReturnType<typeof useUpload>['resolve']

// Share metadata only while this editor still displays a copy of the image.
export function imagePreviews(resolve: Resolve) {
    const requests = new Map<
        string,
        {
            controller: AbortController
            result: ReturnType<Resolve>
            users: number
        }
    >()

    return (id: string, show: (url: string | null) => void) => {
        let request = requests.get(id)
        if (!request) {
            const controller = new AbortController()
            const { signal } = controller
            const result = resolve(id, signal).catch(async (error) => {
                if (
                    signal.aborted ||
                    !(error instanceof UploadError) ||
                    (error.status !== 0 &&
                        error.status !== 429 &&
                        error.status < 500) ||
                    (error.retryAfter ?? 0) > 120
                )
                    throw error
                await new Promise<void>((resume) => {
                    const timer = window.setTimeout(
                        resume,
                        (error.retryAfter ?? 1) * 1000,
                    )
                    signal.addEventListener(
                        'abort',
                        () => {
                            window.clearTimeout(timer)
                            resume()
                        },
                        { once: true },
                    )
                })
                signal.throwIfAborted()
                return resolve(id, signal)
            })
            request = { controller, result, users: 0 }
            requests.set(id, request)
        }

        request.users++
        let active = true
        request.result.then(
            (file) => {
                if (active)
                    show(
                        mediaKind(file.mimeType) === 'image' &&
                            isSafeImageUrl(file.previewUrl)
                            ? file.previewUrl
                            : null,
                    )
            },
            () => {
                if (active) show(null)
            },
        )
        return () => {
            active = false
            if (--request.users === 0) {
                requests.delete(id)
                request.controller.abort()
            }
        }
    }
}

export const ImageContext = createContext<{
    resolve?: ReturnType<typeof imagePreviews>
    previews?: Record<string, string>
    resizable: boolean
}>({ resizable: false })

function EditorImage({ node, selected, editor }: NodeViewProps) {
    const { resolve, previews, resizable } = useContext(ImageContext)
    const { id, alt, width } = node.attrs
    const preview =
        !resolve && previews && Object.hasOwn(previews, id)
            ? previews[id]
            : null
    const t = useTranslations()
    const [source, setSource] = useState<string | null>()
    const stop = useRef<(() => void) | undefined>(undefined)
    const image = useRef<HTMLImageElement>(null)

    useLayoutEffect(() => {
        if (!isImageId(id)) {
            setSource(null)
            return
        }
        if (!resolve) {
            setSource(
                !id.startsWith('tmp:') && isSafeImageUrl(preview)
                    ? preview
                    : null,
            )
            return
        }
        setSource(undefined)
        return resolve(id, setSource)
    }, [id, resolve, preview])

    useLayoutEffect(
        () => () => stop.current?.(),
        [node, selected, resizable, source],
    )

    function resize(event: React.PointerEvent<HTMLSpanElement>) {
        const element = image.current
        if (event.button !== 0 || !element || !editor.isEditable) return
        event.preventDefault()
        stop.current?.()
        const start = event.clientX
        const original = element.offsetWidth
        const direction = event.currentTarget.dataset.resizeHandle?.endsWith(
            'left',
        )
            ? -1
            : 1
        const cleanup = bindDrag(event.currentTarget, event.nativeEvent, {
            cancelOnEscape: true,
            onMove: ({ x }) => {
                element.style.width = `${Math.min(maximumWidth, Math.max(1, original + direction * (x - start)))}px`
            },
            onEnd: (_, cancelled) => {
                const next = element.offsetWidth
                element.style.removeProperty('width')
                if (
                    !cancelled &&
                    imageWidth(next) &&
                    next !== original &&
                    selectedImage(editor.state.selection) === node
                )
                    updateImage(editor, { width: next })
            },
        })
        stop.current = () => {
            cleanup()
            element.style.removeProperty('width')
        }
    }

    return (
        <NodeViewWrapper
            as="span"
            className="fi-fo-rich-editor-image"
            data-selected={selected || undefined}
        >
            {source ? (
                <img
                    key={source}
                    ref={image}
                    src={source}
                    alt={alt}
                    width={width}
                    draggable={false}
                    onError={() => setSource(null)}
                />
            ) : (
                <span>
                    {t(
                        source === null
                            ? 'filament-forms::components.rich_editor.image_unavailable'
                            : 'filament-forms::components.file_upload.editor.status.loading',
                    )}
                </span>
            )}
            {source &&
                selected &&
                resizable &&
                ['top-left', 'top-right', 'bottom-left', 'bottom-right'].map(
                    (corner) => (
                        <span
                            key={corner}
                            data-resize-handle={corner}
                            onPointerDown={resize}
                        />
                    ),
                )}
        </NodeViewWrapper>
    )
}

export function imageExtension(canPaste: React.RefObject<boolean>) {
    return Node.create({
        name: 'image',
        group: 'inline',
        inline: true,
        atom: true,
        draggable: true,
        addAttributes: () => ({
            id: {
                isRequired: true,
                parseHTML: (element) => element.getAttribute('data-id'),
            },
            alt: {
                default: '',
                parseHTML: (element) => imageAlt(element.getAttribute('alt')),
            },
            width: {
                default: undefined,
                parseHTML: (element) => {
                    const width = element.getAttribute('width')?.trim()
                    return width && /^\d+$/.test(width)
                        ? imageWidth(Number(width))
                        : undefined
                },
            },
        }),
        parseHTML: () => [
            {
                tag: 'img[data-id]',
                getAttrs: (element) =>
                    canPaste.current &&
                    isImageId(element.getAttribute('data-id'))
                        ? null
                        : false,
            },
        ],
        // Only the node view knows the preview URL. Clipboard HTML carries the reference instead.
        renderHTML: ({ node: { attrs } }) => [
            'img',
            { 'data-id': attrs.id, alt: attrs.alt, width: attrs.width },
        ],
        addNodeView: () => ReactNodeViewRenderer(EditorImage),
    })
}
