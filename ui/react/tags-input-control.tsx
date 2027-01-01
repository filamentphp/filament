import {
    Autocomplete,
    AutocompleteContent,
    AutocompleteInput,
    AutocompleteItem,
    AutocompleteList,
} from '@ui-sdk/react/autocomplete'
import {
    type ClipboardEvent,
    type KeyboardEvent,
    type ReactNode,
    useEffect,
    useRef,
    useState,
} from 'react'

import type { TagsInputFieldProps } from '../core/contract'
import { BadgeList } from './badge-list'
import type { useField } from './component-methods'
import { useFieldAutofocus } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { tagText } from './tags-input'
import { useTranslations } from './translations'

const escapePattern = (text: string) =>
    text.replace(/[/\-\\^$*+?.()|[\]{}]/g, '\\$&')

export function TagsInputControl({
    props,
    field,
    tags,
    className,
}: {
    props: TagsInputFieldProps & { slots?: Record<string, ReactNode> }
    field: ReturnType<typeof useField>
    tags: string[]
    className: string
}) {
    const t = useTranslations()
    const input = useRef<HTMLInputElement>(null)
    const [draft, setDraft] = useState('')
    const [announcement, setAnnouncement] = useState('')
    const announcementTimer = useRef<ReturnType<typeof setTimeout>>(undefined)
    const editable = !field.disabled && !props.readOnly
    const values = [...new Set(tags)]
    // An expression can resolve to `null`, which the server reads as no suggestions or split keys.
    const splitKeys = props.splitKeys ?? []
    const suggestions = [...new Set(props.suggestions ?? [])].filter(
        (suggestion) => !values.includes(suggestion),
    )
    // Keys such as `Tab` name a key, not text to split a paste by.
    const separators = splitKeys.filter(
        (key) => !/^[A-Z][A-Za-z0-9]+$/.test(key),
    )

    const split = (text: string) =>
        separators.length
            ? text.split(new RegExp(separators.map(escapePattern).join('|')))
            : [text]

    useFieldAutofocus(props.autofocus, field.id)
    useEffect(() => () => clearTimeout(announcementTimer.current), [])

    const announce = (message: string) => {
        clearTimeout(announcementTimer.current)
        setAnnouncement(message)
        // Clear it once read, so the virtual cursor doesn't find a stale message.
        announcementTimer.current = setTimeout(() => setAnnouncement(''), 3000)
    }

    const add = (texts: string[]) => {
        setDraft('')
        const added: string[] = []
        for (const text of texts) {
            const tag = text.trim()
            if (tag && !values.includes(tag) && !added.includes(tag))
                added.push(tag)
        }
        if (!added.length) return
        field.commit([...tags, ...added])
        announce(
            added
                .map((tag) =>
                    t('filament-forms::components.tags_input.tag_added', {
                        tag: tagText(props, tag),
                    }),
                )
                .join(' '),
        )
    }

    const remove = (removed: string) => {
        field.commit(tags.filter((tag) => tag !== removed))
        announce(
            t('filament-forms::components.tags_input.tag_removed', {
                tag: tagText(props, removed),
            }),
        )
        // The removed badge held focus.
        input.current?.focus()
    }

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        // Safari ends a composition with `isComposing` already false, but key code 229.
        if (
            event.nativeEvent.isComposing ||
            event.nativeEvent.keyCode === 229 ||
            event.key === 'Enter'
        )
            return
        if (!splitKeys.includes(event.key)) return
        // A blank tag lets Tab move focus on.
        if (event.key === 'Tab' && !draft.trim()) return
        event.preventDefault()
        add([draft])
    }

    const onPaste = (event: ClipboardEvent<HTMLInputElement>) => {
        if (!editable) return
        const element = event.currentTarget
        // A text input turns line breaks into spaces.
        const pasted = event.clipboardData
            .getData('text')
            .replace(/\r?\n/g, ' ')
        event.preventDefault()
        const text =
            draft.slice(0, element.selectionStart ?? draft.length) +
            pasted +
            draft.slice(element.selectionEnd ?? draft.length)
        add(split(text))
    }

    return (
        <>
            {!(field.disabled && values.length) && (
                <Autocomplete
                    value={draft}
                    items={suggestions}
                    disabled={field.disabled}
                    readOnly={props.readOnly}
                    announcement={(change) =>
                        change.type === 'results' && change.count
                            ? t(
                                  'filament-forms::components.tags_input.suggestions',
                                  { count: change.count },
                              )
                            : null
                    }
                    onValueChange={(next, details) => {
                        if (details.reason === 'item-press') return add([next])
                        // Virtual keyboards don't say which key they typed, so a split key can land in the text.
                        const parts = details.composing ? [next] : split(next)
                        if (parts.length > 1) add(parts.slice(0, -1))
                        setDraft(parts.at(-1) ?? '')
                    }}
                    onSubmit={(next, details) => {
                        // Enter adds the tag instead of submitting the form.
                        details.event?.preventDefault()
                        add([next])
                    }}
                >
                    <AutocompleteInput
                        ref={input}
                        {...withInputAttributes(props.extraInputAttributes, {
                            id: field.id,
                            className,
                            placeholder: props.placeholder ?? undefined,
                            autoComplete: 'off',
                        })}
                        onKeyDown={onKeyDown}
                        onPaste={onPaste}
                        onBlur={() => {
                            // Switching windows keeps the text for when the user returns.
                            if (draft.trim() && document.hasFocus())
                                add([draft])
                            field.blurred()
                        }}
                    />
                    {!!suggestions.length && (
                        <AutocompleteContent
                            align="start"
                            sideOffset={6}
                            // Open below the tags too, not over them.
                            anchor={{
                                getBoundingClientRect: () =>
                                    (
                                        input.current?.closest(
                                            '.fi-input-wrp',
                                        ) ?? input.current
                                    )?.getBoundingClientRect() ?? new DOMRect(),
                            }}
                            className="fi-dropdown-panel fi-fo-tags-input-suggestions"
                        >
                            <AutocompleteList>
                                {(state) =>
                                    (state.items as string[]).map(
                                        (suggestion) => (
                                            <AutocompleteItem
                                                key={suggestion}
                                                value={suggestion}
                                                className="fi-select-input-option"
                                            >
                                                {suggestion}
                                            </AutocompleteItem>
                                        ),
                                    )
                                }
                            </AutocompleteList>
                        </AutocompleteContent>
                    )}
                </Autocomplete>
            )}
            {!!values.length && (
                <BadgeList
                    values={values}
                    label={(tag) => tagText(props, tag)}
                    color={props.color ?? 'primary'}
                    className="fi-fo-tags-input-tags-ctn"
                    reorderable={editable && props.reorderable}
                    reorderText={{
                        drag: t(
                            'filament-forms::components.tags_input.reordering.drag',
                        ),
                        instructions: t(
                            'filament-forms::components.tags_input.reordering.instructions',
                        ),
                        position: (label, position, count) =>
                            t(
                                'filament-forms::components.tags_input.reordering.position',
                                { label, position, count },
                            ),
                    }}
                    onReorder={(order) => field.commit(order)}
                    removeLabel={(tag) =>
                        t(
                            'filament-forms::components.tags_input.actions.delete.label',
                            { tag: tagText(props, tag) },
                        )
                    }
                    onRemove={editable ? remove : undefined}
                />
            )}
            <span role="status" className="fi-sr-only">
                {announcement}
            </span>
        </>
    )
}
