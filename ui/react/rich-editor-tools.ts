import type { AnyExtension, Editor } from '@tiptap/core'

export interface RichEditorToolHandler {
    /** Runs immediately, or with the validated result of the tool's dialog. */
    run: (editor: Editor, result?: unknown) => void
    /** Supplies the initial values for a tool's dialog. */
    arguments?: (editor: Editor) => Record<string, unknown>
    isActive?: (editor: Editor) => boolean
    isDisabled?: (editor: Editor) => boolean
}

export const richEditorTools = new Map<string, RichEditorToolHandler>()
export const richEditorExtensions = new Map<string, AnyExtension>()

/** Registers the code for named tools before rendering an editor. */
export function registerRichEditorTools(
    tools: Record<string, RichEditorToolHandler>,
) {
    for (const [name, tool] of Object.entries(tools))
        richEditorTools.set(name, tool)
}

/** Registers TipTap extensions that a rich content plugin can request by name. */
export function registerRichEditorExtensions(
    extensions: Record<string, AnyExtension>,
) {
    for (const [name, extension] of Object.entries(extensions))
        richEditorExtensions.set(name, extension)
}
