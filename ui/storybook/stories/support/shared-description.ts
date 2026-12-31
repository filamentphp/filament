import { HocuspocusProvider } from '@hocuspocus/provider'
import { registerRichEditorExtensions } from '@filament-hq/ui/react'
import { type Editor, Extension } from '@tiptap/core'
import { Collaboration } from '@tiptap/extension-collaboration'
import {
    absolutePositionToRelativePosition,
    prosemirrorJSONToYXmlFragment,
    relativePositionToAbsolutePosition,
    yDocToProsemirrorJSON,
    ySyncPluginKey,
} from '@tiptap/y-tiptap'
import * as Y from 'yjs'

export type Connection = 'connecting' | 'connected' | 'offline' | 'unavailable'

export type Snapshot = { document: string; html: string; text: string }

export type Passage = { quote: string; state: 'intact' | 'edited' | 'removed' }

const field = 'description'

// Every client seeds the same content as the same Yjs client, so the copies
// merge into one. A document name must never get a different seed.
function seed(document: Y.Doc, editor: Editor, initial: string) {
    const seeded = new Y.Doc()
    seeded.clientID = 0
    prosemirrorJSONToYXmlFragment(
        editor.schema,
        JSON.parse(initial),
        seeded.getXmlFragment(field),
    )
    Y.applyUpdate(document, Y.encodeStateAsUpdate(seeded))
    seeded.destroy()
}

// Two participants, each with their own Yjs document and connection to the
// Storybook server's Hocuspocus endpoint.
export function sharedDescription(
    name: string,
    initial: string,
    changed: () => void,
) {
    const url = `${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}/collaboration`
    const editors: Editor[] = []
    const connections: Connection[] = ['connecting', 'connecting']
    let anchor:
        | { from: Y.RelativePosition; to: Y.RelativePosition; quote: string }
        | undefined

    const participants = [0, 1].map((index) => {
        const document = new Y.Doc()
        const provider = new HocuspocusProvider({
            url,
            name: `stories.${name}`,
            document,
            token: `participant-${index}`,
            onStatus: ({ status }) => {
                if (status === 'connected') return
                connections[index] =
                    status === 'connecting' ? 'connecting' : 'offline'
                changed()
            },
            onSynced: () => {
                connections[index] = 'connected'
                changed()
            },
        })
        // Storybook's static build has no server.
        const timeout = setTimeout(() => {
            if (connections[index] !== 'connecting') return
            connections[index] = 'unavailable'
            changed()
        }, 5000)

        const extensions = [
            `${field}-${document.guid}`,
            `seed-${document.guid}`,
        ]
        registerRichEditorExtensions({
            // Filament keeps the last extension registered under a name, so
            // this replaces StarterKit's history: undo only reverts this
            // participant's own edits.
            [extensions[0]]: Collaboration.extend({
                name: 'undoRedo',
                // Skips the warning about the history this replaces.
                onCreate() {},
            }).configure({ document, field }),
            [extensions[1]]: Extension.create({
                name: extensions[1],
                onBeforeCreate() {
                    seed(document, this.editor, initial)
                    editors[index] = this.editor
                },
            }),
        })

        return { document, provider, extensions, timeout }
    })

    const [first] = participants
    const fragment = first.document.getXmlFragment(field)
    first.document.on('update', changed)

    function mapping() {
        return ySyncPluginKey.getState(editors[0].state)!.binding.mapping
    }

    return {
        extensions: participants.map(({ extensions }) => extensions),
        connections: () => [...connections],
        snapshot: (): Snapshot => ({
            document: JSON.stringify(
                yDocToProsemirrorJSON(first.document, field),
            ),
            html: editors[0].getHTML(),
            text: editors[0].getText({ blockSeparator: ' ' }),
        }),
        setOnline(index: number, online: boolean) {
            const { provider } = participants[index]
            if (online) {
                void provider.connect()
            } else {
                provider.disconnect()
            }
        },
        // Anchors a discussion to the passage selected in the first editor,
        // by Yjs item rather than by position.
        anchor(): boolean {
            const selection = editors[0]?.state.selection
            if (!selection || selection.empty) return false
            const { from, to } = selection
            anchor = {
                from: absolutePositionToRelativePosition(
                    from,
                    fragment,
                    mapping(),
                ),
                to: absolutePositionToRelativePosition(to, fragment, mapping()),
                quote: editors[0].state.doc.textBetween(from, to, ' '),
            }
            changed()
            return true
        },
        passage(): Passage | undefined {
            if (!anchor || !editors[0]) return
            const resolve = (position: Y.RelativePosition) =>
                relativePositionToAbsolutePosition(
                    first.document,
                    fragment,
                    position,
                    mapping(),
                )
            const from = resolve(anchor.from)
            const to = resolve(anchor.to)
            if (from === null || to === null || from >= to)
                return { quote: anchor.quote, state: 'removed' }
            const text = editors[0].state.doc.textBetween(from, to, ' ')
            return {
                quote: anchor.quote,
                state: text === anchor.quote ? 'intact' : 'edited',
            }
        },
        destroy() {
            for (const { provider, document, timeout } of participants) {
                clearTimeout(timeout)
                provider.destroy()
                document.destroy()
            }
        },
    }
}
