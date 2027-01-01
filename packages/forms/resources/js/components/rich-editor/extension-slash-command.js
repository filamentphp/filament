import { Extension } from '@tiptap/core'
import { PluginKey } from '@tiptap/pm/state'
import Suggestion from '@tiptap/suggestion'

export default Extension.create({
    name: 'slashCommand',

    addOptions() {
        return {
            triggerCharacter: '/',
            runCommandUsing: () => {},
            suggestion: {},
        }
    },

    addProseMirrorPlugins() {
        return [
            Suggestion({
                editor: this.editor,
                char: this.options.triggerCharacter,
                pluginKey: new PluginKey('slashCommand'),
                command: ({ editor, range, props }) => {
                    // Remove the trigger character and search query before running the command,
                    // so that it acts on the position where the user typed it.
                    editor.chain().focus().deleteRange(range).run()

                    this.options.runCommandUsing(props)
                },
                allow: ({ state, range }) => {
                    const $from = state.doc.resolve(range.from)

                    return !$from.parent.type.spec.code
                },
                ...this.options.suggestion,
            }),
        ]
    },
})
