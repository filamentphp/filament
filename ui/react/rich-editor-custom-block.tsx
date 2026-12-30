import { Node, type Editor } from '@tiptap/core'
import { closeHistory } from '@tiptap/pm/history'
import { Fragment } from '@tiptap/pm/model'
import { NodeSelection } from '@tiptap/pm/state'
import {
    NodeViewWrapper,
    ReactNodeViewRenderer,
    type NodeViewProps,
} from '@tiptap/react'
import { Toolbar, ToolbarButton } from '@ui-sdk/react/toolbar'
import {
    createContext,
    useContext,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type { RichEditorFieldProps } from '../core/contract'
import { useComponentMethod } from './component-methods'
import { Icon } from './icon'
import { MethodError } from './method-error'
import { sanitizeRichContent } from './rich-content'
import type { OpenTool } from './rich-editor-toolbar'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

type Groups = NonNullable<RichEditorFieldProps['customBlocks']>
export type CustomBlock = Groups[number]['blocks'][number]

export function isBlockId(id: unknown): id is string {
    return (
        typeof id === 'string' &&
        !!id.trim() &&
        !/[\p{Cc}\p{Cs}\uFFFD]/u.test(id)
    )
}

export function blockConfig(value: unknown) {
    function valid(item: unknown, depth: number): boolean {
        if (typeof item === 'string') return item.isWellFormed()
        if (typeof item === 'number') return Number.isFinite(item)
        if (!item || typeof item !== 'object') return true
        return (
            depth < 63 &&
            Object.entries(item).every(
                ([key, child]) => key.isWellFormed() && valid(child, depth + 1),
            )
        )
    }
    return value &&
        typeof value === 'object' &&
        !Array.isArray(value) &&
        valid(value, 0)
        ? value
        : {}
}

interface Preview {
    key: number
    label: string
    preview: string | null
    shouldApplyProseStylingToPreview: boolean
}

type Result = Preview | 'failed' | 'unavailable'

interface Request {
    id: string
    config: object
    listeners: Set<(preview: Result) => void>
    result?: Result
    release?: () => void
}

// Share each preview only while at least one node still displays this configuration.
function previewQueue(
    call: React.RefObject<ReturnType<typeof useComponentMethod>['call']>,
) {
    const requests = new Map<string, Request>()
    const pending = new Set<Request>()

    async function load(batch: Request[], canSplit = true) {
        const controller = new AbortController()
        let active = batch.length
        for (const request of batch)
            request.release = () => {
                if (--active === 0) controller.abort()
            }
        let results: Map<number, Preview> | undefined
        try {
            const customBlocks = batch.map(({ id, config }, key) => ({
                key,
                id,
                config,
            }))
            const previews = await call.current<Preview[]>(
                'getCustomBlockPreviewsForJs',
                { customBlocks },
                AbortSignal.any([
                    controller.signal,
                    AbortSignal.timeout(30000),
                ]),
            )
            results = new Map(previews.map((preview) => [preview.key, preview]))
        } catch (error) {
            if (controller.signal.aborted) return
            // The method's value and byte limits include the surrounding form.
            // Split only once: the form itself may already exceed either limit.
            if (
                canSplit &&
                batch.length > 1 &&
                error instanceof MethodError &&
                error.status === 413
            ) {
                const middle = Math.ceil(batch.length / 2)
                for (const half of [
                    batch.slice(0, middle),
                    batch.slice(middle),
                ]) {
                    const live = half.filter(
                        (request) => request.listeners.size,
                    )
                    if (live.length) void load(live, false)
                }
                return
            }
        }
        batch.forEach((request, key) => {
            request.release = undefined
            request.result = results
                ? (results.get(key) ?? 'unavailable')
                : 'failed'
            for (const show of request.listeners) show(request.result)
        })
    }

    return (id: string, config: object, show: (preview: Result) => void) => {
        const key = JSON.stringify([id, config])
        let request = requests.get(key)
        if (!request) {
            request = { id, config, listeners: new Set() }
            requests.set(key, request)
            pending.add(request)
            if (pending.size === 1)
                queueMicrotask(() => {
                    const batch = [...pending]
                    pending.clear()
                    for (let index = 0; index < batch.length; index += 100)
                        void load(batch.slice(index, index + 100))
                })
        }
        request.listeners.add(show)
        if (request.result) show(request.result)
        return () => {
            request.listeners.delete(show)
            if (request.listeners.size) return
            pending.delete(request)
            requests.delete(key)
            request.release?.()
        }
    }
}

export function useCustomBlocks(componentKey: string, groups?: Groups) {
    const { call } = useComponentMethod(componentKey)
    const latest = useRef(call)
    useLayoutEffect(() => {
        latest.current = call
    })
    return useMemo(
        () => ({
            blocks: new Map(
                groups?.flatMap(({ blocks }) =>
                    blocks.map((block) => [block.id, block] as const),
                ),
            ),
            preview: previewQueue(latest),
        }),
        [componentKey, groups],
    )
}

export const BlockContext = createContext<
    | (ReturnType<typeof useCustomBlocks> & {
          editable: boolean
          minimal?: boolean
          hasMethods: boolean
          canOpen: (name: string) => boolean
          open: OpenTool
      })
    | null
>(null)

export function insertBlock(
    editor: Editor,
    open: OpenTool,
    { id, action }: CustomBlock,
    position?: number,
) {
    function insert(result: unknown) {
        if (!result || typeof result !== 'object') return
        // Only the first submission targets the drop. Subsequent submissions
        // use the selection restored after the previous insertion.
        const { selection } = editor.state
        const target =
            position ??
            (selection instanceof NodeSelection ? selection.to : selection)
        position = undefined
        editor
            .chain()
            .command(({ tr }) => {
                closeHistory(tr)
                return true
            })
            .insertContentAt(target, {
                type: 'customBlock',
                attrs: { id, config: blockConfig(result) },
            })
            .run()
    }
    if (action) open(action, { config: {}, mode: 'insert' }, insert, null)
    else {
        insert({})
        editor.commands.focus()
    }
}

export function editBlock(
    editor: Editor,
    open: OpenTool,
    action: string,
    position: number,
) {
    const node = editor.state.doc.nodeAt(position)
    if (!node || node.type.name !== 'customBlock') return
    editor.commands.setNodeSelection(position)
    open(
        action,
        { config: node.attrs.config, mode: 'edit' },
        (result) => {
            if (!result || typeof result !== 'object') return
            // `open()` guards the document between submissions. Updating
            // the configuration replaces the node but keeps its position.
            const transaction = editor.state.tr.setNodeAttribute(
                position,
                'config',
                blockConfig(result),
            )
            editor.view.dispatch(closeHistory(transaction))
        },
        null,
    )
}

function moveBlock(
    editor: Editor,
    position: number,
    up: boolean,
    apply: boolean,
) {
    const { doc } = editor.state
    const start = doc.resolve(position)
    const block = start.nodeAfter
    if (block?.type.name !== 'customBlock') return false
    const sibling = up
        ? start.nodeBefore
        : doc.resolve(position + block.nodeSize).nodeAfter
    if (!sibling) return false
    const index = start.index() - (up ? 1 : 0)
    const content = Fragment.fromArray(up ? [block, sibling] : [sibling, block])
    if (!start.parent.canReplace(index, index + 2, content)) return false
    if (apply) {
        const { tr } = editor.state
        const from = up ? position - sibling.nodeSize : position
        tr.replaceWith(from, from + content.size, content)
        tr.setSelection(
            NodeSelection.create(tr.doc, up ? from : from + sibling.nodeSize),
        )
        editor.view.dispatch(closeHistory(tr).scrollIntoView())
        editor.commands.focus()
    }
    return true
}

function EditorBlock({ editor, node, selected, getPos }: NodeViewProps) {
    const { blocks, editable, minimal, preview, hasMethods, canOpen, open } =
        useContext(BlockContext)!
    const { id, config } = node.attrs
    const block = blocks.get(id)
    const t = useTranslations()
    const [result, setResult] = useState<Result>()
    useLayoutEffect(() => {
        setResult(undefined)
        if (block && hasMethods) return preview(id, config, setResult)
    }, [block, hasMethods, preview, id, config])
    const resolved = typeof result === 'object' ? result : null
    const html = useMemo(
        () =>
            resolved?.preview &&
            sanitizeRichContent(resolved.preview, {
                applicationHtml: true,
                links: false,
            }).html,
        [resolved],
    )
    const label =
        !block || result === 'unavailable'
            ? t(
                  'filament-forms::components.rich_editor.custom_blocks.unavailable',
              )
            : (resolved?.label ?? block.label)

    function control(
        name: 'edit' | 'delete' | 'move-up' | 'move-down',
        run: (position: number) => void,
        disabled = false,
    ) {
        const text = t(
            `filament-forms::components.rich_editor.custom_blocks.actions.${name.replace('-', '_')}.label`,
        )
        return (
            <div className={`fi-fo-rich-editor-custom-block-${name}-btn-ctn`}>
                {withTooltip(
                    <ToolbarButton
                        type="button"
                        className="fi-icon-btn"
                        aria-label={text}
                        disabled={disabled}
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => {
                            const position = getPos()
                            if (
                                editor.isEditable &&
                                position !== undefined &&
                                editor.state.doc.nodeAt(position)?.eq(node)
                            )
                                run(position)
                        }}
                    >
                        <Icon
                            alias={`forms::components.rich-editor.panels.custom-block.${name}-button`}
                            size="sm"
                        />
                    </ToolbarButton>,
                    text,
                )}
            </div>
        )
    }
    const position = getPos()
    const action = block?.confirmationOnly ? undefined : block?.action
    return (
        <NodeViewWrapper
            data-type="customBlock"
            data-id={id}
            data-selected={selected || undefined}
            data-drag-handle={editable || undefined}
            className={
                minimal && html
                    ? 'fi-fo-rich-editor-custom-block-minimal'
                    : undefined
            }
        >
            <div className="fi-fo-rich-editor-custom-block-header fi-not-prose">
                <span className="fi-fo-rich-editor-custom-block-heading">
                    {label}
                </span>
                {editable && position !== undefined && (
                    <Toolbar
                        className="fi-fo-rich-editor-custom-block-actions"
                        aria-label={label}
                        onKeyDown={(event) => {
                            if (event.key !== 'Escape') return
                            event.stopPropagation()
                            editor
                                .chain()
                                .setNodeSelection(position)
                                .focus()
                                .run()
                        }}
                    >
                        {action &&
                            control(
                                'edit',
                                (position) =>
                                    editBlock(editor, open, action, position),
                                !canOpen(action),
                            )}
                        {control(
                            'move-up',
                            (position) =>
                                moveBlock(editor, position, true, true),
                            !moveBlock(editor, position, true, false),
                        )}
                        {control(
                            'move-down',
                            (position) =>
                                moveBlock(editor, position, false, true),
                            !moveBlock(editor, position, false, false),
                        )}
                        {control('delete', (position) =>
                            editor
                                .chain()
                                .focus()
                                .setNodeSelection(position)
                                .deleteSelection()
                                .run(),
                        )}
                    </Toolbar>
                )}
            </div>
            {result === 'failed' && (
                <div
                    role="status"
                    className="fi-fo-rich-editor-custom-block-error"
                >
                    {t(
                        'filament-forms::components.rich_editor.custom_blocks.preview_failed',
                    )}
                </div>
            )}
            {html && (
                <div
                    className={[
                        'fi-fo-rich-editor-custom-block-preview',
                        !resolved?.shouldApplyProseStylingToPreview &&
                            'fi-not-prose',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                    dangerouslySetInnerHTML={{ __html: html }}
                />
            )}
        </NodeViewWrapper>
    )
}

export const customBlockExtension = Node.create({
    name: 'customBlock',
    group: 'block',
    atom: true,
    defining: true,
    draggable: true,
    isolating: true,
    allowGapCursor: true,
    addAttributes: () => ({
        id: {
            isRequired: true,
            parseHTML: (element) => element.getAttribute('data-id'),
        },
        config: {
            default: {},
            parseHTML: (element) => {
                try {
                    return blockConfig(
                        JSON.parse(element.getAttribute('data-config') ?? '{}'),
                    )
                } catch {
                    return {}
                }
            },
        },
    }),
    parseHTML: () => [
        {
            tag: 'div[data-type="customBlock"]',
            getAttrs: (element) =>
                isBlockId(element.getAttribute('data-id')) ? null : false,
        },
        {
            tag: 'div[data-type="customBlock"], div[data-type="renderedCustomBlock"]',
            ignore: true,
        },
    ],
    renderHTML: ({ node: { attrs } }) => [
        'div',
        {
            'data-type': 'customBlock',
            'data-id': attrs.id,
            'data-config': JSON.stringify(attrs.config),
        },
    ],
    addNodeView: () =>
        ReactNodeViewRenderer(EditorBlock, {
            trackNodeViewPosition: true,
            stopEvent: ({ event }) =>
                event.target instanceof Element &&
                !!event.target.closest('button'),
        }),
    addKeyboardShortcuts() {
        const move = (up: boolean) => {
            const { selection } = this.editor.state
            return (
                selection instanceof NodeSelection &&
                moveBlock(this.editor, selection.from, up, true)
            )
        }
        return {
            'Alt-ArrowUp': () => move(true),
            'Alt-ArrowDown': () => move(false),
        }
    },
})
