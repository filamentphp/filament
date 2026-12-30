import { nearestInDirection } from '@ui-sdk/core'
import { Button } from '@ui-sdk/react/button'
import { Input, InputClear, InputGroup } from '@ui-sdk/react/input'
import {
    Fragment,
    type KeyboardEvent,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { RichEditorFieldProps } from '../core/contract'
import { Icon } from './icon'
import type { CustomBlock } from './rich-editor-custom-block'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

interface PanelProps {
    settings: RichEditorFieldProps
    activePanel: string
    focusOnOpen: boolean
    close: () => void
    available: (block: CustomBlock) => boolean
    insert: (block: CustomBlock) => void
    insertTag: (id: string) => void
}

const directions = new Map<string, [number, number]>([
    ['ArrowRight', [1, 0]],
    ['ArrowLeft', [-1, 0]],
    ['ArrowDown', [0, 1]],
    ['ArrowUp', [0, -1]],
])

function navigate(event: KeyboardEvent<HTMLDivElement>) {
    const button = event.target as HTMLButtonElement
    const buttons = Array.from(
        event.currentTarget.querySelectorAll<HTMLButtonElement>(
            'button:not(:disabled)',
        ),
    )
    let target: HTMLElement | undefined
    const direction = directions.get(event.key)
    if (event.key === 'Home') target = buttons[0]
    else if (event.key === 'End') target = buttons.at(-1)
    else if (direction) {
        const next = nearestInDirection(
            button.getBoundingClientRect(),
            buttons.map((element, index) => ({
                key: String(index),
                rect: element.getBoundingClientRect(),
            })),
            direction,
        )
        if (next != null) target = buttons[Number(next)]
    } else return
    event.preventDefault()
    target?.focus()
}

function trackPanel(panel: HTMLElement | null) {
    if (!panel?.classList.contains('fi-fo-rich-editor-sticky-panels')) return
    const toolbar = panel
        .closest('.fi-fo-rich-editor')
        ?.querySelector<HTMLElement>('.fi-fo-rich-editor-sticky-toolbar')
    const modal = panel.closest<HTMLElement>('.fi-modal')
    const footer = modal?.querySelector<HTMLElement>(
        ':scope[data-fi-sticky-footer] > .fi-modal-footer',
    )
    const observer = new ResizeObserver(() => {
        panel.style.setProperty(
            '--rich-editor-toolbar-height',
            `${toolbar?.offsetHeight ?? 0}px`,
        )
        if (modal)
            panel.style.setProperty(
                '--rich-editor-viewport-height',
                `${modal.clientHeight - (footer?.offsetHeight ?? 0)}px`,
            )
    })
    if (toolbar) observer.observe(toolbar)
    if (modal) observer.observe(modal)
    if (footer) observer.observe(footer)
    return () => observer.disconnect()
}

export function EditorPanel({
    settings,
    activePanel,
    close,
    focusOnOpen,
    available,
    insert,
    insertTag,
}: PanelProps) {
    const { customBlocksGrid, stickyPanels } = settings
    const tags = activePanel === 'mergeTags' ? settings.mergeTags : undefined
    const searchableCustomBlocks = !tags && settings.searchableCustomBlocks
    const t = useTranslations()
    const [search, setSearch] = useState('')
    const [focused, setFocused] = useState<string>()
    const panel = useRef<HTMLDivElement>(null)
    const query = searchableCustomBlocks
        ? search.trim().toLocaleLowerCase()
        : ''
    const groups = (tags ? [] : (settings.customBlocks ?? []))
        .map(({ label, blocks }) => ({
            label,
            blocks: label.toLocaleLowerCase().includes(query)
                ? blocks
                : blocks.filter((block) =>
                      block.label.toLocaleLowerCase().includes(query),
                  ),
        }))
        .filter(({ blocks }) => blocks.length)
    const enabled =
        tags ?? groups.flatMap(({ blocks }) => blocks.filter(available))
    const current = enabled.find(({ id }) => id === focused) ?? enabled[0]
    const closeLabel = t(
        'filament-forms::components.rich_editor.actions.close_panel.label',
    )
    const heading = t(
        tags
            ? 'filament-forms::components.rich_editor.tools.merge_tags'
            : 'filament-forms::components.rich_editor.tools.custom_blocks',
    )
    const first = () =>
        panel.current?.querySelector<HTMLElement>(
            '[data-block-id]:not(:disabled), .fi-fo-rich-editor-merge-tag-btn',
        )

    useLayoutEffect(() => {
        if (!focusOnOpen) return
        const target =
            panel.current?.querySelector('input') ??
            first() ??
            panel.current?.querySelector('button')
        target?.focus()
    }, [focusOnOpen])
    useLayoutEffect(
        () => trackPanel(panel.current),
        [stickyPanels, settings.stickyToolbar, settings.toolbarButtons],
    )

    return (
        <div
            ref={panel}
            className={[
                'fi-fo-rich-editor-panels',
                stickyPanels && 'fi-fo-rich-editor-sticky-panels',
            ]
                .filter(Boolean)
                .join(' ')}
            onKeyDown={(event) => {
                if (event.key !== 'Escape' || event.nativeEvent.isComposing)
                    return
                event.stopPropagation()
                event.preventDefault()
                if (search && event.target instanceof HTMLInputElement)
                    setSearch('')
                else close()
            }}
        >
            <section className="fi-fo-rich-editor-panel" aria-label={heading}>
                <div className="fi-fo-rich-editor-panel-header">
                    <p className="fi-fo-rich-editor-panel-heading">{heading}</p>
                    <div className="fi-fo-rich-editor-panel-close-btn-ctn">
                        {withTooltip(
                            <Button
                                className="fi-icon-btn"
                                aria-label={closeLabel}
                                onClick={close}
                            >
                                <Icon
                                    alias={
                                        tags
                                            ? 'forms::components.rich-editor.panels.merge-tags.close-button'
                                            : 'forms::components.rich-editor.panels.custom-blocks.close-button'
                                    }
                                    size="sm"
                                />
                            </Button>,
                            closeLabel,
                        )}
                    </div>
                </div>
                {searchableCustomBlocks && (
                    <InputGroup className="fi-fo-rich-editor-custom-blocks-search">
                        <Icon
                            alias="forms::components.rich-editor.panels.custom-blocks.search"
                            size="sm"
                        />
                        <Input
                            type="search"
                            className="fi-fo-rich-editor-custom-blocks-search-input"
                            aria-label={t(
                                'filament-forms::components.rich_editor.custom_blocks.search_label',
                            )}
                            placeholder={t(
                                'filament-forms::components.rich_editor.custom_blocks.search_prompt',
                            )}
                            value={search}
                            onValueChange={setSearch}
                            onKeyDown={(event) => {
                                if (event.nativeEvent.isComposing) return
                                if (event.key === 'Enter')
                                    event.preventDefault()
                                if (event.key === 'ArrowDown') {
                                    event.preventDefault()
                                    first()?.focus()
                                }
                            }}
                        />
                        <InputClear
                            className="fi-icon-btn"
                            aria-label={t(
                                'filament-forms::components.rich_editor.custom_blocks.actions.clear_search.label',
                            )}
                        >
                            <Icon
                                alias="forms::components.rich-editor.panels.custom-blocks.clear-search"
                                size="sm"
                            />
                        </InputClear>
                    </InputGroup>
                )}
                {tags ? (
                    <div
                        className="fi-fo-rich-editor-merge-tags-list"
                        onKeyDown={navigate}
                    >
                        {tags.map((tag) => (
                            <Button
                                key={tag.id}
                                className="fi-fo-rich-editor-merge-tag-btn"
                                draggable
                                tabIndex={current === tag ? 0 : -1}
                                onFocus={() => setFocused(tag.id)}
                                onClick={() => insertTag(tag.id)}
                                onDragStart={(event) => {
                                    event.dataTransfer.effectAllowed = 'copy'
                                    event.dataTransfer.setData(
                                        'mergeTag',
                                        tag.id,
                                    )
                                }}
                            >
                                <span data-type="mergeTag" data-id={tag.id}>
                                    {tag.label}
                                </span>
                            </Button>
                        ))}
                    </div>
                ) : (
                    <div
                        className="fi-fo-rich-editor-custom-blocks-ctn"
                        onKeyDown={navigate}
                    >
                        {groups.map(({ label, blocks }) => (
                            <Fragment key={label}>
                                {label && (
                                    <p className="fi-fo-rich-editor-custom-blocks-group-header">
                                        {label}
                                    </p>
                                )}
                                <div
                                    role={label ? 'group' : undefined}
                                    aria-label={label || undefined}
                                    className={[
                                        'fi-fo-rich-editor-custom-blocks-list',
                                        customBlocksGrid &&
                                            'fi-fo-rich-editor-custom-blocks-grid',
                                    ]
                                        .filter(Boolean)
                                        .join(' ')}
                                >
                                    {blocks.map((block) => (
                                        <Button
                                            key={block.id}
                                            data-block-id={block.id}
                                            className="fi-fo-rich-editor-custom-block-btn"
                                            draggable={available(block)}
                                            disabled={!available(block)}
                                            tabIndex={
                                                current === block ? 0 : -1
                                            }
                                            onFocus={() => setFocused(block.id)}
                                            onClick={() => insert(block)}
                                            onDragStart={(event) => {
                                                event.dataTransfer.effectAllowed =
                                                    'copy'
                                                event.dataTransfer.setData(
                                                    'customBlock',
                                                    block.id,
                                                )
                                            }}
                                        >
                                            {block.icon && (
                                                <span className="fi-fo-rich-editor-custom-block-icon">
                                                    <Icon
                                                        name={block.icon}
                                                        size={
                                                            customBlocksGrid
                                                                ? 'lg'
                                                                : 'sm'
                                                        }
                                                    />
                                                </span>
                                            )}
                                            <span>{block.label}</span>
                                        </Button>
                                    ))}
                                </div>
                            </Fragment>
                        ))}
                        <div role="status">
                            {!groups.length && (
                                <p className="fi-fo-rich-editor-custom-blocks-no-results">
                                    {t(
                                        'filament-forms::components.rich_editor.custom_blocks.no_search_results_message',
                                    )}
                                </p>
                            )}
                        </div>
                    </div>
                )}
            </section>
        </div>
    )
}
