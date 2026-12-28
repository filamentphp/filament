import {
    type Editor,
    Extension,
    getMarkRange,
    type JSONContent,
} from '@tiptap/core'
import { EditorState, Plugin } from '@tiptap/pm/state'
import { EditorContent, useEditor, useEditorState } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import { Toolbar, ToolbarButton, ToolbarGroup } from '@ui-sdk/react/toolbar'
import {
    Fragment,
    type ReactNode,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { FormValue, RichEditorFieldProps } from '../core/contract'
import type { useField } from './component-methods'
import { Icon } from './icon'
import { withTooltip } from './tooltip'
import { useSurface } from './use-surface'

function content(value: FormValue): JSONContent {
    return value &&
        typeof value === 'object' &&
        'document' in value &&
        typeof value.document === 'string'
        ? JSON.parse(value.document)
        : { type: 'doc', content: [{ type: 'paragraph' }] }
}

function allowsLink(url: string, protocols: string[]) {
    if (!url || /[\p{Cc}\p{Cs} \\]/u.test(url) || url.startsWith('//'))
        return false
    const protocol = /^([^:/?#]*):/.exec(url)
    return !protocol || protocols.includes(protocol[1].toLowerCase())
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
                    if (!allowsLink(href, protocols.current)) {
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
    loading: ReactNode
    loadingFocused: React.RefObject<boolean>
    hasLink: boolean
}

export function RichEditorControl(props: EditorProps) {
    const { field, disabled, linkProtocols } = props
    const editable = !disabled && !field.modalPending
    const surface = useSurface(props.componentKey)
    const toolbar = useRef<HTMLDivElement>(null)
    const sent = useRef<FormValue>(field.value)
    const [initial] = useState(() => content(field.value))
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

    const editor = useEditor({
        immediatelyRender: false,
        injectCSS: false,
        editable,
        extensions: [
            StarterKit.configure({
                trailingNode: false,
                link: {
                    openOnClick: false,
                    HTMLAttributes: {
                        target: null,
                        rel: 'noopener noreferrer',
                    },
                    isAllowedUri: (url) => allowsLink(url, protocols.current),
                },
            }),
            Extension.create({
                name: 'richContent',
                addProseMirrorPlugins: () => [contentPolicy(protocols)],
            }),
        ],
        content: initial,
        editorProps: {
            attributes: {
                ...attributes,
                id: field.id,
                role: 'textbox',
                'aria-label': props.label,
                'aria-multiline': 'true',
                'aria-required': String(props.required),
                'aria-disabled': String(!editable),
                'aria-invalid': String(!!field.error),
                'aria-describedby': describedBy,
                'aria-placeholder': props.placeholder ?? '',
                tabindex: editable ? '0' : '-1',
            },
            handleKeyDown: (_, event) => {
                if (editable && event.altKey && event.key === 'F10') {
                    toolbar.current
                        ?.querySelector<HTMLElement>(
                            'button[tabindex="0"], button:not(:disabled)',
                        )
                        ?.focus()
                    return true
                }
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
        if (!editor) return
        if (editor.isEditable !== editable) editor.setEditable(editable, false)
        if (sent.current === field.value) return
        sent.current = field.value
        const document = editor.schema.nodeFromJSON(content(field.value))
        if (editor.state.doc.eq(document)) return

        // A replacement from the form starts a fresh undo history.
        editor.view.updateState(
            EditorState.create({
                doc: document,
                plugins: editor.state.plugins,
            }),
        )
        editor.view.dispatch(editor.state.tr)
    }, [editor, field.value, linkProtocols, editable])

    const empty = useEditorState({
        editor,
        selector: ({ editor }) => editor?.isEmpty,
    })
    if (!editor) return props.loading

    const link = () => {
        const { doc: document, selection } = editor.state
        const linkType = editor.schema.marks.link
        const range = selection.empty && getMarkRange(selection.$from, linkType)
        const mark = range
            ? linkType.isInSet(document.nodeAt(range.from)?.marks ?? [])?.attrs
            : editor.getAttributes('link')
        let expected = document
        let storedMarks = editor.state.storedMarks
        const opened = surface.open(
            'link',
            {
                url: mark?.href ?? '',
                shouldOpenInNewTab: mark?.target === '_blank',
            },
            {
                trigger: editor.view.dom,
                succeeded: (_, __, result) => {
                    if (
                        editor.isDestroyed ||
                        !editor.isEditable ||
                        editor.state.doc !== document ||
                        !result ||
                        typeof result !== 'object' ||
                        !('url' in result)
                    )
                        return
                    const chain = editor.chain()
                    if (range) chain.setTextSelection(range)
                    else
                        chain.command(({ tr: transaction }) => {
                            transaction
                                .setSelection(selection)
                                .setStoredMarks(storedMarks)
                            return true
                        })
                    if (!result.url) chain.unsetLink().run()
                    else if (
                        typeof result.url === 'string' &&
                        allowsLink(result.url, protocols.current)
                    ) {
                        chain
                            .setLink({
                                href: result.url,
                                target:
                                    'shouldOpenInNewTab' in result &&
                                    result.shouldOpenInNewTab === true
                                        ? '_blank'
                                        : null,
                            })
                            .run()
                    }
                    expected = editor.state.doc
                    storedMarks = editor.state.storedMarks
                },
            },
        )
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
                        .setSelection(selection.getBookmark().resolve(expected))
                        .setStoredMarks(storedMarks),
                )
            }
    }

    return (
        <>
            {!disabled && (
                <Formatting
                    editor={editor}
                    toolbar={toolbar}
                    link={field.hasMethods && props.hasLink ? link : undefined}
                />
            )}
            <div className="fi-fo-rich-editor-main">
                <EditorContent
                    editor={editor}
                    className="fi-fo-rich-editor-content fi-prose"
                    data-placeholder={
                        (empty ?? editor.isEmpty)
                            ? props.placeholder
                            : undefined
                    }
                />
            </div>
        </>
    )
}

function Formatting({
    editor,
    toolbar,
    link,
}: {
    editor: Editor
    toolbar: React.RefObject<HTMLDivElement | null>
    link?: () => void
}) {
    useEditorState({
        editor,
        selector: ({ transactionNumber }) => transactionNumber,
    })
    const groups = [
        [
            'Text',
            [
                [
                    'bold',
                    'Bold',
                    editor.isActive('bold'),
                    () => editor.chain().focus().toggleBold().run(),
                ],
                [
                    'italic',
                    'Italic',
                    editor.isActive('italic'),
                    () => editor.chain().focus().toggleItalic().run(),
                ],
                [
                    'underline',
                    'Underline',
                    editor.isActive('underline'),
                    () => editor.chain().focus().toggleUnderline().run(),
                ],
                [
                    'strike',
                    'Strikethrough',
                    editor.isActive('strike'),
                    () => editor.chain().focus().toggleStrike().run(),
                ],
                ['link', 'Link', editor.isActive('link'), link],
            ],
        ],
        [
            'Headings',
            [
                [
                    'h2',
                    'Heading 2',
                    editor.isActive('heading', { level: 2 }),
                    () =>
                        editor
                            .chain()
                            .focus()
                            .toggleHeading({ level: 2 })
                            .run(),
                ],
                [
                    'h3',
                    'Heading 3',
                    editor.isActive('heading', { level: 3 }),
                    () =>
                        editor
                            .chain()
                            .focus()
                            .toggleHeading({ level: 3 })
                            .run(),
                ],
            ],
        ],
        [
            'Blocks',
            [
                [
                    'blockquote',
                    'Blockquote',
                    editor.isActive('blockquote'),
                    () => editor.chain().focus().toggleBlockquote().run(),
                ],
                [
                    'code-block',
                    'Code block',
                    editor.isActive('codeBlock'),
                    () => editor.chain().focus().toggleCodeBlock().run(),
                ],
                [
                    'bullet-list',
                    'Bullet list',
                    editor.isActive('bulletList'),
                    () => editor.chain().focus().toggleBulletList().run(),
                ],
                [
                    'ordered-list',
                    'Numbered list',
                    editor.isActive('orderedList'),
                    () => editor.chain().focus().toggleOrderedList().run(),
                ],
            ],
        ],
        [
            'History',
            [
                [
                    'undo',
                    'Undo',
                    undefined,
                    editor.can().undo()
                        ? () => editor.chain().focus().undo().run()
                        : undefined,
                ],
                [
                    'redo',
                    'Redo',
                    undefined,
                    editor.can().redo()
                        ? () => editor.chain().focus().redo().run()
                        : undefined,
                ],
            ],
        ],
    ] as const

    return (
        <Toolbar
            ref={toolbar}
            aria-label="Formatting"
            className="fi-fo-rich-editor-toolbar"
            onKeyDown={(event) => {
                if (event.key !== 'Escape') return
                event.stopPropagation()
                editor.commands.focus()
            }}
        >
            {groups.map(([name, tools]) => (
                <ToolbarGroup
                    key={name}
                    aria-label={name}
                    className="fi-fo-rich-editor-toolbar-group"
                >
                    {tools.map(([icon, label, active, run]) => (
                        <Fragment key={icon}>
                            {/* Grouped Toggle controls add a tab stop per tool in UI SDK. */}
                            {withTooltip(
                                <ToolbarButton
                                    type="button"
                                    data-rich-editor-tool={icon}
                                    aria-label={label}
                                    aria-pressed={active}
                                    disabled={!run}
                                    className="fi-fo-rich-editor-tool"
                                    onMouseDown={(event) =>
                                        event.preventDefault()
                                    }
                                    onClick={run}
                                >
                                    <Icon
                                        alias={`forms::components.rich-editor.toolbar.${icon}`}
                                        size="sm"
                                    />
                                </ToolbarButton>,
                                label,
                            )}
                        </Fragment>
                    ))}
                </ToolbarGroup>
            ))}
        </Toolbar>
    )
}
