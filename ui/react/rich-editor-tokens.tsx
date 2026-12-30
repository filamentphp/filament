import { type Editor, Node, type Range } from '@tiptap/core'
import { closeHistory } from '@tiptap/pm/history'
import {
    NodeViewWrapper,
    ReactNodeViewRenderer,
    type NodeViewProps,
} from '@tiptap/react'
import {
    createContext,
    useContext,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type { RichEditorFieldProps } from '../core/contract'
import { ownValue } from '../core/object'
import { useComponentMethod } from './component-methods'
import { withAttributes } from './input-attributes'
import { isBlockId } from './rich-editor-custom-block'

interface Mention {
    triggerCharacter: string
    id: string
}

interface Request {
    mention: Mention
    listeners: Set<(label: string) => void>
    label?: string
    release?: () => void
}

type Labels = Record<string, Record<string, string>>

// A node can move during a read. Share the result by identity, never by position.
function mentionLabels(
    call: React.RefObject<ReturnType<typeof useComponentMethod>['call']>,
) {
    const requests = new Map<string, Request>()
    const pending = new Set<Request>()

    async function load(batch: Request[]) {
        const controller = new AbortController()
        let active = batch.length
        for (const request of batch)
            request.release = () => {
                if (--active === 0) controller.abort()
            }

        const labels = await call
            .current<Labels>(
                'getMentionLabelsForJs',
                { mentions: batch.map(({ mention }) => mention) },
                AbortSignal.any([
                    controller.signal,
                    AbortSignal.timeout(30000),
                ]),
            )
            .catch(() => null)
        for (const request of batch) {
            request.release = undefined
            const { triggerCharacter, id } = request.mention
            const group = labels && ownValue(labels, triggerCharacter)
            const label = group && ownValue(group, id)
            request.label = typeof label === 'string' ? label : id
            for (const show of request.listeners) show(request.label)
        }
    }

    return (mention: Mention, show: (label: string) => void) => {
        const key = JSON.stringify([mention.triggerCharacter, mention.id])
        let request = requests.get(key)
        if (!request) {
            request = { mention, listeners: new Set() }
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
        if (request.label !== undefined) show(request.label)
        return () => {
            request.listeners.delete(show)
            if (request.listeners.size) return
            requests.delete(key)
            pending.delete(request)
            request.release?.()
        }
    }
}

export function useTokens(
    componentKey: string,
    { mentions, mergeTags }: RichEditorFieldProps,
) {
    const { call } = useComponentMethod(componentKey)
    const latest = useRef(call)
    useLayoutEffect(() => {
        latest.current = call
    })
    const providers = useMemo(
        () =>
            new Map(
                mentions?.map((provider) => [
                    provider.triggerCharacter,
                    {
                        ...provider,
                        labels: new Map(
                            provider.items.map(({ id, label }) => [id, label]),
                        ),
                    },
                ]),
            ),
        [mentions],
    )
    const resolve = useMemo(
        () => mentionLabels(latest),
        [componentKey, mentions],
    )
    const tags = useMemo(
        () => new Map(mergeTags?.map(({ id, label }) => [id, label])),
        [mergeTags],
    )
    return useMemo(
        () => ({ providers, tags, resolve, call: latest }),
        [providers, tags, resolve],
    )
}

export const TokenContext = createContext<ReturnType<typeof useTokens> | null>(
    null,
)

function Token({ node }: NodeViewProps) {
    const { providers, tags, resolve } = useContext(TokenContext)!
    const { id, char } = node.attrs
    const provider = providers.get(char)
    const local = provider?.hasDynamicLabels
        ? undefined
        : provider?.labels.get(id)
    const [label, setLabel] = useState<string>()
    useLayoutEffect(() => {
        setLabel(undefined)
        if (provider && (provider.isSearchable || local === undefined))
            return resolve({ triggerCharacter: char, id }, setLabel)
    }, [provider, char, id, local, resolve])

    return (
        <NodeViewWrapper
            dir="auto"
            {...withAttributes(provider?.extraAttributes, {})}
            as="span"
            data-type={node.type.name}
            data-id={id}
            data-char={char}
            contentEditable={false}
        >
            {char ? `${char}${label ?? local ?? id}` : (tags.get(id) ?? id)}
        </NodeViewWrapper>
    )
}

export function tokenExtension(name: 'mergeTag' | 'mention') {
    const mention = name === 'mention'
    return Node.create({
        name,
        group: 'inline',
        inline: true,
        atom: true,
        selectable: false,
        priority: 101,
        addAttributes: () => ({
            id: { parseHTML: (element) => element.getAttribute('data-id') },
            ...(mention && {
                char: {
                    parseHTML: (element: HTMLElement) =>
                        element.getAttribute('data-char'),
                },
            }),
        }),
        parseHTML: () => [
            {
                // Rendered mentions can be anchors. Match them before ProseMirror parses link marks.
                priority: 60,
                tag: `:is(span, a)[data-type="${name}"]`,
                getAttrs: (element) =>
                    isBlockId(element.getAttribute('data-id')) &&
                    (!mention || isBlockId(element.getAttribute('data-char')))
                        ? null
                        : false,
            },
            { tag: `[data-type="${name}"]`, priority: 60, ignore: true },
        ],
        renderHTML: ({ node: { attrs } }) => [
            'span',
            { 'data-type': name, 'data-id': attrs.id, 'data-char': attrs.char },
            mention ? `${attrs.char}${attrs.id}` : attrs.id,
        ],
        renderText: ({ node: { attrs } }) =>
            mention ? `${attrs.char}${attrs.id}` : `{{ ${attrs.id} }}`,
        addNodeView: () => ReactNodeViewRenderer(Token),
        addKeyboardShortcuts() {
            return {
                Backspace: () => {
                    const { selection, tr } = this.editor.state
                    if (
                        !selection.empty ||
                        selection.$from.nodeBefore?.type.name !== name
                    )
                        return false
                    this.editor.view.dispatch(
                        tr.insertText(
                            mention ? '' : '{{',
                            selection.from - 1,
                            selection.from,
                        ),
                    )
                    return true
                },
            }
        },
    })
}

export function insertToken(
    editor: Editor,
    id: string,
    char?: string,
    range?: Range,
) {
    if (!editor.isEditable) return
    const { selection, doc } = editor.state
    const { from, to } = range ?? selection
    if (doc.resolve(from).parent.type.spec.code) return
    const replaceSpace =
        range && doc.resolve(to).nodeAfter?.text?.startsWith(' ')
    editor
        .chain()
        .focus()
        .command(({ tr }) => {
            closeHistory(tr)
            return true
        })
        .insertContentAt({ from, to: replaceSpace ? to + 1 : to }, [
            char
                ? { type: 'mention', attrs: { id, char } }
                : { type: 'mergeTag', attrs: { id } },
            { type: 'text', text: ' ' },
        ])
        .run()
}
