import type { Editor, EditorEvents } from '@tiptap/core'
import {
    type TextEditorAdapter,
    type TriggerDefinition,
    TriggerMenu,
    TriggerMenuContent,
    type TriggerMenuController,
    type TriggerMenuDataItem,
    TriggerMenuEmpty,
    TriggerMenuItem,
    TriggerMenuList,
    TriggerMenuStatus,
} from '@ui-sdk/react/trigger-menu'
import { useContext, useLayoutEffect, useMemo, useRef } from 'react'

import type { TextContent } from '../core/contract'
import { sameValue } from '../core/expression'
import { useInlineContent } from './rich-content'
import { insertToken, TokenContext } from './rich-editor-tokens'
import { useTranslations } from './translations'

function adapter(editor: Editor): TextEditorAdapter {
    const { view } = editor
    return {
        element: view.dom,
        tokens: true,
        composing: () => view.composing,
        selection() {
            if (!view.hasFocus() || !editor.isEditable) return null
            const { from, to } = view.state.selection
            return { start: from, end: to }
        },
        textBefore(length) {
            const { $from } = view.state.selection
            if (!$from.parent.inlineContent || $from.parent.type.spec.code)
                return null
            // Count the paragraph boundary so the offsets are document positions.
            const start = Math.max($from.start(), $from.pos - length)
            const prefix = start === $from.start() ? '\n' : ''
            return {
                text:
                    prefix +
                    view.state.doc.textBetween(start, $from.pos, '', '\uFFFC'),
                offset: start - prefix.length,
            }
        },
        rectAt(offset) {
            if (view.isDestroyed || offset > view.state.doc.content.size)
                return null
            const { left, top, bottom, right } = view.coordsAtPos(offset)
            return {
                x: left,
                y: top,
                width: right - left,
                height: bottom - top,
            }
        },
        replace({ start, end }, token) {
            if (typeof token === 'string' || view.isDestroyed) return
            const char = token.data?.char as string | undefined
            insertToken(editor, token.value, char, { from: start, to: end })
        },
        subscribe(listener) {
            const changed = ({ transaction }: EditorEvents['transaction']) => {
                const range = transaction.changedRange()
                if (!range) {
                    if (transaction.selectionSet)
                        listener({ type: 'selection' })
                    return
                }
                const { from, to } = range
                listener({
                    type: 'input',
                    inserted: transaction.doc.textBetween(
                        from,
                        to,
                        '\n',
                        '\uFFFC',
                    ),
                    range: {
                        start: from,
                        end: transaction.mapping.invert().map(to),
                    },
                    user: true,
                })
            }
            const start = () => listener({ type: 'compositionstart' })
            const end = () => listener({ type: 'compositionend' })
            editor.on('transaction', changed)
            view.dom.addEventListener('compositionstart', start)
            view.dom.addEventListener('compositionend', end)
            return () => {
                editor.off('transaction', changed)
                view.dom.removeEventListener('compositionstart', start)
                view.dom.removeEventListener('compositionend', end)
            }
        },
    }
}

interface Props {
    editor: Editor
    controller: TriggerMenuController
    noMergeTagSearchResultsMessage?: TextContent
}

export function Suggestions({
    editor,
    controller,
    noMergeTagSearchResultsMessage,
}: Props) {
    const t = useTranslations()
    const { providers, tags, call } = useContext(TokenContext)!
    const empty = useInlineContent(
        noMergeTagSearchResultsMessage ?? null,
        false,
    )
    const field = useMemo(() => adapter(editor), [editor])
    const loaded = useRef<{ char: string; search: string } | null>(null)
    useLayoutEffect(() => {
        // Close before the menu handles Tab so lists, tables and normal focus navigation keep it.
        const tab = (event: KeyboardEvent) => {
            if (
                event.key === 'Tab' &&
                event.target === field.element &&
                controller.isOpen()
            )
                controller.close()
        }
        window.addEventListener('keydown', tab, true)
        return () => window.removeEventListener('keydown', tab, true)
    }, [field, controller])
    const triggers = useMemo(() => {
        const definitions: TriggerDefinition[] = []
        if (tags.size)
            definitions.push({
                char: '{{',
                type: 'mergeTag',
                items: Array.from(tags, ([value, label]) => ({
                    value,
                    label,
                    keywords: [
                        value.replace(/\s/g, ''),
                        label.replace(/\s/g, ''),
                    ],
                })),
            })
        for (const [char, provider] of providers) {
            const items = provider.items.map(({ id, label }) => ({
                value: id,
                label,
            }))
            definitions.push({
                char,
                insert: ({ value, label }) => ({
                    type: 'mention',
                    value,
                    label,
                    data: { char },
                }),
                items: !provider.isSearchable
                    ? items
                    : async (search, { signal }) => {
                          loaded.current = null
                          if (!search) {
                              loaded.current = { char, search }
                              return items
                          }
                          const results = await call.current<
                              typeof provider.items
                          >(
                              'getMentionSearchResultsForJs',
                              {
                                  triggerCharacter: char,
                                  search,
                              },
                              AbortSignal.any([
                                  signal,
                                  AbortSignal.timeout(30000),
                              ]),
                          )
                          const options = results.map(({ id, label }) => ({
                              value: id,
                              label,
                          }))
                          if (!signal.aborted) loaded.current = { char, search }
                          return options
                      },
            })
        }
        return definitions
    }, [providers, tags, call])
    const previous = useRef({ providers, tags })
    useLayoutEffect(() => {
        const before = previous.current
        previous.current = { providers, tags }
        const match = controller.getMatch()
        if (!match || !controller.isOpen()) return

        const provider = providers.get(match.trigger)
        const oldProvider = before.providers.get(match.trigger)
        const mergeTags = match.trigger === '{{' && tags.size > 0
        if (mergeTags && sameValue([...tags], [...before.tags])) return
        if (
            provider &&
            oldProvider &&
            provider.isSearchable === oldProvider.isSearchable &&
            (!provider.isSearchable || !match.query) &&
            sameValue(provider.items, oldProvider.items)
        )
            return

        // The SDK snapshots the active trigger. Rematch without typing it again;
        // a live render can change remote results even for identical settings.
        loaded.current = null
        controller.close()
        if (provider || mergeTags) controller.setOpen(true)
    }, [controller, providers, tags])

    return (
        <TriggerMenu
            editor={field}
            triggers={triggers}
            controller={controller}
            onSelect={(_, { match, preventDefault }) => {
                // The SDK keeps the previous highlight selectable while the next query loads.
                if (
                    providers.get(match.trigger)?.isSearchable &&
                    (loaded.current?.char !== match.trigger ||
                        loaded.current.search !== match.query)
                )
                    preventDefault()
            }}
            loop
            autoHighlight
        >
            <TriggerMenuStatus className="fi-sr-only">
                {({ open, count, status }) =>
                    open && status === 'idle' && count
                        ? t('filament-panels::global-search.results_count', {
                              count,
                          })
                        : null
                }
            </TriggerMenuStatus>
            <TriggerMenuContent
                keepMounted
                className="fi-dropdown-panel fi-dropdown-list fi-scrollable fi-fo-rich-editor-suggestions"
                align="start"
                sideOffset={4}
            >
                {({ trigger, query, status, items }) => {
                    const provider = trigger && providers.get(trigger)
                    const results =
                        status === 'idle'
                            ? (items as TriggerMenuDataItem[])
                            : []
                    let message = empty.label
                    if (provider) {
                        if (status === 'error')
                            message = t(
                                'filament-forms::components.rich_editor.mentions.search_failed',
                            )
                        else if (status === 'loading')
                            message = provider.searchingMessage
                        else if (query)
                            message = provider.noSearchResultsMessage
                        else
                            message = provider.isSearchable
                                ? provider.searchPrompt
                                : provider.noOptionsMessage
                    }
                    return (
                        <>
                            <TriggerMenuEmpty
                                className="fi-dropdown-header"
                                role="status"
                            >
                                {status === 'idle' && message}
                            </TriggerMenuEmpty>
                            {status !== 'idle' && (
                                <div
                                    className="fi-dropdown-header"
                                    role="status"
                                >
                                    {message}
                                </div>
                            )}
                            <TriggerMenuList
                                aria-label={t(
                                    provider
                                        ? 'filament-forms::components.rich_editor.mentions.label'
                                        : 'filament-forms::components.rich_editor.tools.merge_tags',
                                )}
                            >
                                {results.map(({ value, label }) => (
                                    <TriggerMenuItem
                                        key={value}
                                        value={value}
                                        label={label}
                                        className={({ highlighted }) =>
                                            highlighted
                                                ? 'fi-dropdown-list-item fi-selected'
                                                : 'fi-dropdown-list-item'
                                        }
                                    >
                                        <span className="fi-dropdown-list-item-label">
                                            {label}
                                        </span>
                                    </TriggerMenuItem>
                                ))}
                            </TriggerMenuList>
                        </>
                    )
                }}
            </TriggerMenuContent>
        </TriggerMenu>
    )
}
