import {
    commands,
    type CommandProps,
    Extension,
    flattenExtensions,
    getMarkRange,
    InputRule,
    type JSONContent,
} from '@tiptap/core'
import type { Schema } from '@tiptap/pm/model'
import { EditorState, NodeSelection, Plugin } from '@tiptap/pm/state'
import { EditorContent, useEditor, useEditorState } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import { createTriggerMenuController } from '@ui-sdk/react/trigger-menu'
import {
    type ReactNode,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type { FormValue, RichEditorFieldProps } from '../core/contract'
import type { useField } from './component-methods'
import { attachmentSelection, useAttachments } from './rich-editor-attachments'
import {
    blockConfig,
    BlockContext,
    type CustomBlock,
    customBlockExtension,
    editBlock,
    insertBlock,
    isBlockId,
    useCustomBlocks,
} from './rich-editor-custom-block'
import { formattingExtensions, paletteStyle } from './rich-editor-extensions'
import {
    imageAlt,
    ImageContext,
    imageExtension,
    imageWidth,
    isImageId,
    selectedImage,
    updateImage,
} from './rich-editor-image'
import { EditorPanel } from './rich-editor-panel'
import { Suggestions } from './rich-editor-suggestions'
import {
    insertToken,
    TokenContext,
    tokenExtension,
    useTokens,
} from './rich-editor-tokens'
import { Formatting, type OpenTool } from './rich-editor-toolbar'
import { richEditorExtensions } from './rich-editor-tools'
import { useTranslations } from './translations'
import { useSurface } from './use-surface'

function content(value: FormValue, schema: Schema): JSONContent {
    const doc: JSONContent =
        value &&
        typeof value === 'object' &&
        'document' in value &&
        typeof value.document === 'string'
            ? JSON.parse(value.document)
            : { type: 'doc', content: [{ type: 'paragraph' }] }

    // A live schema change or a second editor on this path can remove an extension.
    // TipTap otherwise replaces the entire draft when it encounters one unknown mark.
    function supported(node: JSONContent): JSONContent[] {
        if (node.marks)
            node.marks = node.marks.filter(({ type }) =>
                Object.hasOwn(schema.marks, type),
            )
        if (node.type === 'renderedCustomBlock') return []
        if (node.type === 'mention' || node.type === 'mergeTag') {
            const { id, char } = node.attrs ?? {}
            if (!isBlockId(id)) return []
            if (node.type === 'mergeTag')
                return [{ type: node.type, attrs: { id }, marks: node.marks }]
            if (!isBlockId(char)) return []
            return [
                {
                    type: node.type,
                    attrs: { id, char },
                    marks: node.marks?.filter((mark) => mark.type !== 'link'),
                },
            ]
        }
        if (node.type === 'customBlock') {
            const { id, config } = node.attrs ?? {}
            return isBlockId(id)
                ? [
                      {
                          type: 'customBlock',
                          attrs: { id, config: blockConfig(config) },
                      },
                  ]
                : []
        }
        if (node.type === 'image') {
            const { id, alt, width } = node.attrs ?? {}
            if (!isImageId(id)) return []
            return [
                {
                    type: 'image',
                    attrs: { id, alt: imageAlt(alt), width: imageWidth(width) },
                    marks: node.marks,
                },
            ]
        }
        if (node.content) node.content = node.content.flatMap(supported)
        if (node.type && Object.hasOwn(schema.nodes, node.type)) return [node]
        return node.content ?? []
    }
    const blocks: JSONContent[] = []
    for (const node of doc.content?.flatMap(supported) ?? []) {
        if (schema.nodes[node.type!].isInline) {
            blocks.push({ type: 'paragraph', content: [node] })
        } else blocks.push(node)
    }
    return {
        type: 'doc',
        content: blocks.length ? blocks : [{ type: 'paragraph' }],
    }
}

function allowsLink(url: string, protocols: string[]) {
    if (!url || /[\p{Cc}\p{Cs} \\]/u.test(url) || url.startsWith('//'))
        return false
    const protocol = /^([^:/?#]*):/.exec(url)
    return !protocol || protocols.includes(protocol[1].toLowerCase())
}

// ProseMirror drops inline atoms when it converts a whole text block to code.
function protectedInline(node: { type: { name: string } }) {
    return ['image', 'mention', 'mergeTag'].includes(node.type.name)
}

function canConvertToCode({ doc, selection }: EditorState) {
    return selection.ranges.every(({ $from, $to }) => {
        let allowed = true
        doc.nodesBetween($from.pos, $to.pos, (node) => {
            if (!node.isTextblock) return allowed
            if (node.children.some(protectedInline)) allowed = false
            return false
        })
        return allowed
    })
}

function protectJoin({ state, commands }: CommandProps, forward: boolean) {
    const { $from, empty } = state.selection
    if (!empty) return false
    let cut = $from
    if ($from.parent.isTextblock) {
        if ($from.parentOffset !== (forward ? $from.parent.content.size : 0))
            return false
        cut = state.doc.resolve(forward ? $from.after() : $from.before())
    }
    // ProseMirror otherwise deletes the adjacent atom as part of the join.
    const block = forward ? cut.nodeAfter : cut.nodeBefore
    if (block?.type.name === 'customBlock')
        return commands.setNodeSelection(
            forward ? cut.pos : cut.pos - block.nodeSize,
        )
    return (
        cut.nodeBefore?.type.name === 'codeBlock' &&
        cut.nodeBefore.content.size > 0 &&
        cut.nodeAfter?.children.some(protectedInline)
    )
}

// Input rules and automatic links can add attributes after paste. Keep the server's
// attributes so a round trip doesn't replace the document under an open dialog.
function contentPolicy(protocols: React.RefObject<string[]>) {
    return new Plugin({
        appendTransaction(_, previous, state) {
            if (previous.doc === state.doc) return
            const from = previous.doc.content.findDiffStart(state.doc.content)
            if (from === null) return
            const end = previous.doc.content.findDiffEnd(state.doc.content)
            const transaction = state.tr
            state.doc.nodesBetween(
                from,
                Math.max(from, end?.b ?? from),
                (node, position) => {
                    // A split surrogate in pasted text invalidates the entire document on decode.
                    if (node.text && !node.text.isWellFormed()) {
                        transaction.replaceWith(
                            position,
                            position + node.nodeSize,
                            state.schema.text(
                                node.text.toWellFormed(),
                                node.marks,
                            ),
                        )
                    }
                    if (
                        node.type.name === 'codeBlock' &&
                        node.attrs.language !== null
                    )
                        transaction.setNodeAttribute(position, 'language', null)
                    if (node.type.name === 'orderedList') {
                        const { start, type } = node.attrs
                        if (type !== null)
                            transaction.setNodeAttribute(position, 'type', null)
                        if (
                            !Number.isInteger(start) ||
                            Math.abs(start) > 2147483647
                        )
                            transaction.setNodeAttribute(position, 'start', 1)
                    }
                    const link = state.schema.marks.link.isInSet(node.marks)
                    if (!link) return
                    const { href, target } = link.attrs
                    const to = position + node.nodeSize
                    if (
                        node.type.name === 'mention' ||
                        !allowsLink(href, protocols.current)
                    ) {
                        transaction.removeMark(position, to, link)
                        return
                    }
                    const clean = link.type.create({
                        href,
                        target: target === '_blank' ? '_blank' : null,
                    })
                    if (!link.eq(clean))
                        transaction.addMark(position, to, clean)
                },
            )
            if (transaction.docChanged) {
                // Normalization keeps all offsets, including a caret inside replaced text.
                return transaction
                    .setSelection(
                        state.selection.getBookmark().resolve(transaction.doc),
                    )
                    .setMeta('preventAutolink', true)
            }
        },
    })
}

interface EditorProps extends RichEditorFieldProps {
    componentKey: string
    field: ReturnType<typeof useField>
    savingAttachments: boolean
    loading: ReactNode
    loadingFocused: React.RefObject<boolean>
}

export function RichEditorControl(props: EditorProps) {
    const { field, disabled, linkProtocols } = props
    const t = useTranslations()
    const showToolbar = !disabled && !field.modalPending
    // A late edit would keep the entire draft instead of the refill's permanent image IDs.
    const editable = showToolbar && !props.savingAttachments
    const surface = useSurface(props.componentKey)
    const custom = useCustomBlocks(props.componentKey, props.customBlocks)
    const tokens = useTokens(props.componentKey, props)
    const [suggestions] = useState(createTriggerMenuController)
    const [panel, setPanel] = useState<string | null>()
    const selectedPanel = panel === undefined ? props.activePanel : panel
    const activePanel =
        editable &&
        ((selectedPanel === 'customBlocks' && custom.blocks.size) ||
            (selectedPanel === 'mergeTags' && tokens.tags.size))
            ? selectedPanel
            : null
    const focusToolbar = useRef<(() => boolean) | null>(null)
    const canPasteImages = useRef(false)
    const colors = useRef(props.textColors)
    const palette = useMemo(
        () => paletteStyle(props.textColors),
        [props.textColors],
    )
    const sent = useRef<FormValue>(field.value)
    const restore = useRef<(() => void) | null>(null)
    const protocols = useRef(linkProtocols)
    const describedBy = [
        props.extraInputAttributes?.['aria-describedby'],
        props.helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')
    const attributes: Record<string, string> = {}
    for (const [name, value] of Object.entries(
        props.extraInputAttributes ?? {},
    )) {
        if (!/^on/i.test(name) && value != null)
            attributes[name] = String(value)
    }

    const [extensions] = useState(() => {
        const starter = StarterKit.configure({
            trailingNode: false,
            link: {
                openOnClick: false,
                HTMLAttributes: {
                    target: null,
                    rel: 'noopener noreferrer',
                },
                isAllowedUri: (url) => allowsLink(url, protocols.current),
            },
        })
        const configured = [
            ...flattenExtensions([starter]).flatMap((extension) => {
                if (extension === starter) return []
                if (extension.name !== 'codeBlock') return extension
                return extension.extend({
                    addCommands() {
                        const commands = this.parent!()
                        return {
                            setCodeBlock: (attributes) => (props) =>
                                canConvertToCode(props.state) &&
                                commands.setCodeBlock!(attributes)(props),
                            toggleCodeBlock: (attributes) => (props) =>
                                canConvertToCode(props.state) &&
                                commands.toggleCodeBlock!(attributes)(props),
                        }
                    },
                    addInputRules() {
                        return this.parent!().map(
                            (rule) =>
                                new InputRule({
                                    find: rule.find,
                                    undoable: rule.undoable,
                                    handler: (props) =>
                                        canConvertToCode(props.state)
                                            ? rule.handler(props)
                                            : null,
                                }),
                        )
                    },
                })
            }),
            ...formattingExtensions(colors, t),
            ...(props.extensions ?? []).map((name) => {
                const extension = richEditorExtensions.get(name)
                if (!extension)
                    throw new Error(
                        `Register the rich editor extension "${name}" with registerRichEditorExtensions().`,
                    )
                return extension
            }),
            imageExtension(canPasteImages),
            customBlockExtension,
            tokenExtension('mention'),
            tokenExtension('mergeTag'),
            Extension.create({
                name: 'richContent',
                addCommands: () => ({
                    joinBackward: () => (props) =>
                        protectJoin(props, false) ||
                        commands.joinBackward()(props),
                    joinForward: () => (props) =>
                        protectJoin(props, true) ||
                        commands.joinForward()(props),
                }),
                addProseMirrorPlugins: () => [
                    contentPolicy(protocols),
                    attachmentSelection(),
                ],
            }),
        ]
        return [
            ...new Map(
                configured.map((extension) => [extension.name, extension]),
            ).values(),
        ]
    })
    const editor = useEditor({
        immediatelyRender: false,
        injectCSS: false,
        editable,
        extensions,
        onBeforeCreate: ({ editor }) => {
            editor.options.content = content(field.value, editor.schema)
        },
        editorProps: {
            attributes: {
                ...attributes,
                id: field.id,
                role: 'textbox',
                'aria-label': props.label,
                'aria-multiline': 'true',
                'aria-required': String(!!props.required),
                'aria-disabled': String(!editable),
                'aria-invalid': String(!!field.error),
                'aria-describedby': describedBy,
                'aria-placeholder': props.placeholder ?? '',
                tabindex: editable ? '0' : '-1',
            },
            handleKeyDown: (_, event) => {
                if (
                    editable &&
                    event.altKey &&
                    event.key === 'F10' &&
                    !event.shiftKey &&
                    !event.ctrlKey &&
                    !event.metaKey
                )
                    return focusToolbar.current?.() ?? false
                return false
            },
        },
        onCreate: ({ editor }) => {
            if (
                (props.autofocus || props.loadingFocused.current) &&
                editable &&
                document.activeElement === document.body
            )
                editor.commands.focus()
        },
        onFocus: () => {
            const pending = restore.current
            restore.current = null
            if (pending) queueMicrotask(pending)
        },
        onUpdate: ({ editor }) => {
            if (!editor.isEditable) return
            sent.current = { document: JSON.stringify(editor.getJSON()) }
            field.setValue(sent.current)
        },
        onBlur: () => field.blurred(),
    })

    useLayoutEffect(() => {
        protocols.current = linkProtocols
        colors.current = props.textColors
        if (!editor) return
        if (editor.isEditable !== editable) editor.setEditable(editable, false)
        if (sent.current === field.value) return
        sent.current = field.value
        const document = editor.schema.nodeFromJSON(
            content(field.value, editor.schema),
        )
        if (editor.state.doc.eq(document)) return

        // A replacement from the form starts a fresh undo history.
        editor.view.updateState(
            EditorState.create({
                doc: document,
                plugins: editor.state.plugins,
            }),
        )
        suggestions.close()
        editor.view.dispatch(editor.state.tr)
    }, [
        editor,
        field.value,
        linkProtocols,
        editable,
        props.textColors,
        suggestions,
    ])

    const empty = useEditorState({
        editor,
        selector: ({ editor }) => editor?.isEmpty,
    })
    const { images, picker, control } = useAttachments(
        editor,
        props.componentKey,
        props.fileAttachments,
        editable,
        canPasteImages,
    )
    if (!editor) return props.loading

    const open: OpenTool = (name, parameters, apply, trigger) => {
        const { doc: document, selection } = editor.state
        let expected = document
        let bookmark = selection.getBookmark()
        let storedMarks = editor.state.storedMarks
        const opened = surface.open(name, parameters, {
            trigger: trigger?.closest('.fi-fo-rich-editor-toolbar')
                ? trigger
                : editor.view.dom,
            succeeded: (_, __, result) => {
                if (
                    editor.isDestroyed ||
                    !editor.isEditable ||
                    editor.state.doc !== expected
                )
                    return
                editor.view.dispatch(
                    editor.state.tr
                        .setSelection(bookmark.resolve(expected))
                        .setStoredMarks(storedMarks),
                )
                apply(result)
                expected = editor.state.doc
                bookmark = editor.state.selection.getBookmark()
                storedMarks = editor.state.storedMarks
            },
        })
        if (opened)
            restore.current = () => {
                if (
                    editor.isDestroyed ||
                    !editor.isEditable ||
                    !editor.view.hasFocus() ||
                    editor.state.doc !== expected
                )
                    return
                editor.view.dispatch(
                    editor.state.tr
                        .setSelection(bookmark.resolve(expected))
                        .setStoredMarks(storedMarks),
                )
            }
    }

    const canOpen = (name: string) => field.hasMethods && surface.canOpen(name)
    const available = (block: CustomBlock) =>
        editable && (!block.action || canOpen(block.action))
    const togglePanel = (name: string) => {
        setPanel(activePanel === name ? null : name)
        if (activePanel === name) editor.commands.focus()
    }
    const editSelectedBlock = () => {
        const { selection } = editor.state
        if (
            !editable ||
            !(selection instanceof NodeSelection) ||
            selection.node.type.name !== 'customBlock'
        )
            return false
        const block = custom.blocks.get(selection.node.attrs.id)
        if (!block?.action || block.confirmationOnly || !canOpen(block.action))
            return false
        editBlock(editor, open, block.action, selection.from)
        return true
    }

    const editImage = (trigger: HTMLElement | null) => {
        const image = selectedImage(editor.state.selection)
        if (
            !image ||
            !editable ||
            !field.hasMethods ||
            !surface.canOpen('attachFiles')
        )
            return false
        const resizable = props.fileAttachments?.resizableImages
        open(
            'attachFiles',
            {
                alt: image.attrs.alt,
                ...(resizable && { width: image.attrs.width ?? null }),
            },
            (result) => {
                if (
                    result &&
                    typeof result === 'object' &&
                    'alt' in result &&
                    (result.alt === null || typeof result.alt === 'string')
                )
                    updateImage(editor, {
                        alt: imageAlt(result.alt),
                        ...(resizable &&
                            'width' in result && {
                                width: imageWidth(result.width),
                            }),
                    })
            },
            trigger,
        )
        return true
    }

    const editMark = (
        name: 'link' | 'textColor',
        trigger: HTMLElement | null,
    ) => {
        const { doc: document, selection } = editor.state
        const type = editor.schema.marks[name]
        const range = selection.empty && getMarkRange(selection.$from, type)
        const mark = range
            ? type.isInSet(document.nodeAt(range.from)?.marks ?? [])?.attrs
            : editor.getAttributes(name)
        open(
            name,
            name === 'link'
                ? {
                      url: mark?.href ?? '',
                      shouldOpenInNewTab: mark?.target === '_blank',
                  }
                : { color: mark?.['data-color'] ?? null },
            (result) => {
                if (!result || typeof result !== 'object') return
                const chain = editor.chain()
                if (range) chain.setTextSelection(range)
                if (name === 'textColor' && 'color' in result) {
                    if (!result.color) chain.unsetTextColor()
                    else if (typeof result.color === 'string')
                        chain.setTextColor({ color: result.color })
                } else if (name === 'link' && 'url' in result) {
                    if (!result.url) chain.unsetLink()
                    else if (
                        typeof result.url === 'string' &&
                        allowsLink(result.url, protocols.current)
                    )
                        chain.setLink({
                            href: result.url,
                            target:
                                'shouldOpenInNewTab' in result &&
                                result.shouldOpenInNewTab === true
                                    ? '_blank'
                                    : null,
                        })
                }
                if (range) chain.setTextSelection(selection.from)
                chain.run()
            },
            trigger,
        )
    }

    return (
        <>
            {showToolbar && (
                <Formatting
                    editor={editor}
                    disabled={props.savingAttachments}
                    settings={props}
                    picker={picker}
                    focusToolbar={focusToolbar}
                    canOpen={canOpen}
                    activePanel={activePanel}
                    togglePanel={togglePanel}
                    open={open}
                    editMark={editMark}
                    editImage={editImage}
                />
            )}
            {control}
            <div
                className="fi-fo-rich-editor-main"
                style={palette}
                onPasteCapture={(event) => {
                    if (
                        !event.clipboardData.files.length ||
                        !editor.view.dom.contains(event.target as Node)
                    )
                        return
                    event.preventDefault()
                    event.stopPropagation()
                    picker?.choose(event.clipboardData.files)
                }}
                onDragOverCapture={(event) => {
                    if (
                        event.dataTransfer.types.includes('Files') ||
                        event.dataTransfer.types.includes('mergetag') ||
                        event.dataTransfer.types.includes('customblock')
                    )
                        event.preventDefault()
                }}
                onDropCapture={(event) => {
                    if (event.dataTransfer.types.includes('mergetag')) {
                        event.preventDefault()
                        event.stopPropagation()
                        const id = event.dataTransfer.getData('mergeTag')
                        if (
                            !editable ||
                            !tokens.tags.has(id) ||
                            !editor.view.dom.contains(event.target as Node)
                        )
                            return
                        const position = editor.view.posAtCoords({
                            left: event.clientX,
                            top: event.clientY,
                        })
                        if (
                            position &&
                            !editor.state.doc.resolve(position.pos).parent.type
                                .spec.code
                        )
                            editor.commands.insertContentAt(position.pos, {
                                type: 'mergeTag',
                                attrs: { id },
                            })
                        return
                    }
                    if (event.dataTransfer.types.includes('customblock')) {
                        event.preventDefault()
                        event.stopPropagation()
                        const block = custom.blocks.get(
                            event.dataTransfer.getData('customBlock'),
                        )
                        if (
                            !block ||
                            !available(block) ||
                            !editor.view.dom.contains(
                                event.target as HTMLElement,
                            )
                        )
                            return
                        const position = editor.view.posAtCoords({
                            left: event.clientX,
                            top: event.clientY,
                        })
                        if (position)
                            insertBlock(editor, open, block, position.pos)
                        return
                    }
                    if (
                        !event.dataTransfer.files.length ||
                        editor.view.dragging
                    )
                        return
                    event.preventDefault()
                    event.stopPropagation()
                    if (!editor.view.dom.contains(event.target as Node)) return
                    const position = editor.view.posAtCoords({
                        left: event.clientX,
                        top: event.clientY,
                    })
                    picker?.choose(
                        event.dataTransfer.files,
                        position?.pos ?? editor.state.selection.from,
                    )
                }}
            >
                <TokenContext.Provider value={tokens}>
                    <BlockContext.Provider
                        value={{
                            ...custom,
                            editable,
                            minimal: props.minimalCustomBlockControls,
                            hasMethods: field.hasMethods,
                            canOpen,
                            open,
                        }}
                    >
                        <ImageContext.Provider value={images}>
                            <EditorContent
                                editor={editor}
                                onKeyDown={(event) => {
                                    if (
                                        event.key === 'F2' &&
                                        !event.defaultPrevented &&
                                        !event.shiftKey &&
                                        !event.ctrlKey &&
                                        !event.altKey &&
                                        !event.metaKey &&
                                        (editImage(null) || editSelectedBlock())
                                    )
                                        event.preventDefault()
                                    // Let TipTap handle Tab in tables and lists before leaving the field.
                                    if (
                                        event.key !== 'Tab' ||
                                        event.defaultPrevented
                                    )
                                        return
                                    for (const {
                                        node: name,
                                    } of props.floatingToolbars)
                                        editor.view.dispatch(
                                            editor.state.tr.setMeta(
                                                `floatingToolbar::${name}`,
                                                'hide',
                                            ),
                                        )
                                }}
                                {...(disabled && props.maxHeight
                                    ? {
                                          role: 'region',
                                          'aria-label': props.label,
                                          tabIndex: 0,
                                      }
                                    : {})}
                                className="fi-fo-rich-editor-content fi-prose"
                                data-max-height={props.maxHeight || undefined}
                                data-placeholder={
                                    (empty ?? editor.isEmpty)
                                        ? props.placeholder
                                        : undefined
                                }
                            />
                        </ImageContext.Provider>
                    </BlockContext.Provider>
                    {editable &&
                        (tokens.tags.size > 0 || tokens.providers.size > 0) && (
                            <Suggestions
                                editor={editor}
                                controller={suggestions}
                                noMergeTagSearchResultsMessage={
                                    props.noMergeTagSearchResultsMessage
                                }
                            />
                        )}
                </TokenContext.Provider>
                {activePanel && (
                    <EditorPanel
                        key={activePanel}
                        activePanel={activePanel}
                        settings={props}
                        focusOnOpen={!!panel}
                        close={() => togglePanel(activePanel)}
                        available={available}
                        insert={(block) => insertBlock(editor, open, block)}
                        insertTag={(id) => insertToken(editor, id)}
                    />
                )}
            </div>
        </>
    )
}
