import type { Editor } from '@tiptap/core'
import { AllSelection, TextSelection } from '@tiptap/pm/state'
import { useEditorState } from '@tiptap/react'
import { BubbleMenu, type BubbleMenuProps } from '@tiptap/react/menus'
import {
    Menu,
    MenuCheckboxItem,
    MenuContent,
    MenuItem,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import { Toolbar, ToolbarButton, ToolbarGroup } from '@ui-sdk/react/toolbar'
import {
    Fragment,
    type ReactNode,
    useCallback,
    useLayoutEffect,
    useMemo,
    useRef,
} from 'react'

import type {
    RichEditorFieldProps,
    RichEditorTool,
    ToolbarButtonGroup,
} from '../core/contract'
import { Icon, isIconAlias } from './icon'
import { withAttributes } from './input-attributes'
import { selectedImage } from './rich-editor-image'
import { richEditorTools } from './rich-editor-tools'
import { withTooltip } from './tooltip'
import { type Translate, useTranslations } from './translations'

export type OpenTool = (
    name: string,
    parameters: Record<string, unknown>,
    apply: (result: unknown) => void,
    trigger: HTMLElement | null,
) => void

interface FormattingProps {
    editor: Editor
    disabled: boolean
    settings: RichEditorFieldProps
    picker?: { choose: () => void; disabled: boolean }
    focusToolbar: React.RefObject<(() => boolean) | null>
    canOpen: (name: string) => boolean
    open: OpenTool
    activePanel: string | null
    togglePanel: (panel: string) => void
    editImage: (trigger: HTMLElement | null) => void
    editMark: (name: 'link' | 'textColor', trigger: HTMLElement | null) => void
}

interface Tool extends RichEditorTool {
    active?: boolean
    disabled?: boolean
    run: (trigger: HTMLElement | null) => void
}

function resolveTool(
    {
        editor,
        settings,
        canOpen,
        open,
        editMark,
        activePanel,
        togglePanel,
    }: FormattingProps,
    name: string,
    t: Translate,
): Tool | undefined {
    const custom = settings.tools?.find((tool) => tool.name === name)
    if (custom) {
        const handler = richEditorTools.get(name)
        if (!handler)
            throw new Error(
                `Register the rich editor tool "${name}" with registerRichEditorTools().`,
            )
        const active =
            handler.isActive?.(editor) ??
            editor.isActive(custom.activeKey ?? name, custom.activeOptions)
        return {
            ...custom,
            active,
            disabled:
                handler.isDisabled?.(editor) ||
                (custom.disabledWhenNotActive && !active) ||
                (!!custom.action && !canOpen(custom.action)),
            run: (trigger) => {
                if (custom.action)
                    open(
                        custom.action,
                        handler.arguments?.(editor) ?? {},
                        (result) => handler.run(editor, result),
                        trigger,
                    )
                else handler.run(editor)
            },
        }
    }

    const key = name.replace(/[A-Z]/g, (letter) => `_${letter.toLowerCase()}`)
    const label = t(`filament-forms::components.rich_editor.tools.${key}`)
    const chain = () => editor.chain().focus()
    const button = (run: Tool['run'], disabled = false): Tool => ({
        name,
        label,
        run,
        disabled,
    })
    const toggle = (
        run: Tool['run'],
        active = editor.isActive(name),
    ): Tool => ({
        name,
        label,
        run,
        active,
        toggle: true,
    })
    const inTable = () => editor.isActive('table')
    switch (name) {
        case 'customBlocks':
        case 'mergeTags':
            return toggle(() => togglePanel(name), activePanel === name)
        case 'bold':
            return toggle(() => chain().toggleBold().run())
        case 'italic':
            return toggle(() => chain().toggleItalic().run())
        case 'underline':
            return toggle(() => chain().toggleUnderline().run())
        case 'strike':
            return toggle(() => chain().toggleStrike().run())
        case 'subscript':
            return toggle(() => chain().toggleSubscript().run())
        case 'superscript':
            return toggle(() => chain().toggleSuperscript().run())
        case 'link':
        case 'textColor':
            return {
                ...toggle((trigger) => editMark(name, trigger)),
                action: name,
                disabled: !canOpen(name),
            }
        case 'h1':
        case 'h2':
        case 'h3':
        case 'h4':
        case 'h5':
        case 'h6': {
            const level = Number(name[1]) as 1 | 2 | 3 | 4 | 5 | 6
            return toggle(
                () => chain().toggleHeading({ level }).run(),
                editor.isActive('heading', { level }),
            )
        }
        case 'paragraph':
            return toggle(() => chain().setParagraph().run())
        case 'alignStart':
        case 'alignCenter':
        case 'alignEnd':
        case 'alignJustify': {
            const textAlign = name.slice(5).toLowerCase()
            return toggle(
                () => chain().setTextAlign(textAlign).run(),
                editor.isActive({ textAlign }),
            )
        }
        case 'blockquote':
            return toggle(() => chain().toggleBlockquote().run())
        case 'bulletList':
            return toggle(() => chain().toggleBulletList().run())
        case 'orderedList':
            return toggle(() => chain().toggleOrderedList().run())
        case 'codeBlock':
            return {
                ...toggle(() => chain().toggleCodeBlock().run()),
                disabled: !editor.can().toggleCodeBlock(),
            }
        case 'code':
            return toggle(() => chain().toggleCode().run())
        case 'horizontalRule':
            return button(() => chain().setHorizontalRule().run())
        case 'highlight':
            return toggle(() => chain().toggleHighlight().run())
        case 'small':
            return toggle(() => chain().toggleSmall().run())
        case 'lead':
            return toggle(() => chain().toggleLead().run())
        case 'details':
            return toggle(() =>
                editor.isActive('details')
                    ? chain().unsetDetails().run()
                    : chain().setDetails().run(),
            )
        case 'table':
            return button(() =>
                chain()
                    .insertTable({ rows: 2, cols: 3, withHeaderRow: true })
                    .run(),
            )
        case 'tableAddColumnBefore':
            return button(
                () => chain().addColumnBefore().run(),
                !editor.can().addColumnBefore(),
            )
        case 'tableAddColumnAfter':
            return button(
                () => chain().addColumnAfter().run(),
                !editor.can().addColumnAfter(),
            )
        case 'tableDeleteColumn':
            return button(() => chain().deleteColumn().run(), !inTable())
        case 'tableAddRowBefore':
            return button(
                () => chain().addRowBefore().run(),
                !editor.can().addRowBefore(),
            )
        case 'tableAddRowAfter':
            return button(
                () => chain().addRowAfter().run(),
                !editor.can().addRowAfter(),
            )
        case 'tableDeleteRow':
            return button(() => chain().deleteRow().run(), !inTable())
        case 'tableMergeCells':
            return button(
                () => chain().mergeCells().run(),
                !editor.can().mergeCells(),
            )
        case 'tableSplitCell':
            return button(
                () => chain().splitCell().run(),
                !editor.can().splitCell(),
            )
        case 'tableToggleHeaderRow':
            return button(() => chain().toggleHeaderRow().run(), !inTable())
        case 'tableToggleHeaderCell':
            return button(() => chain().toggleHeaderCell().run(), !inTable())
        case 'tableDelete':
            return button(() => chain().deleteTable().run(), !inTable())
        case 'grid':
            return {
                name,
                label,
                action: name,
                disabled: !canOpen(name),
                run: (trigger) =>
                    open(
                        name,
                        {},
                        (result) => {
                            if (
                                result &&
                                typeof result === 'object' &&
                                'columns' in result &&
                                Array.isArray(result.columns) &&
                                'fromBreakpoint' in result &&
                                typeof result.fromBreakpoint === 'string'
                            )
                                editor.commands.insertGrid({
                                    columns: result.columns,
                                    fromBreakpoint: result.fromBreakpoint,
                                })
                        },
                        trigger,
                    ),
            }
        case 'gridAddColumnBefore':
            return button(
                () => chain().addGridColumnBefore().run(),
                !editor.can().addGridColumnBefore(),
            )
        case 'gridAddColumnAfter':
            return button(
                () => chain().addGridColumnAfter().run(),
                !editor.can().addGridColumnAfter(),
            )
        case 'gridDeleteColumn':
            return button(
                () => chain().deleteGridColumn().run(),
                !editor.can().deleteGridColumn(),
            )
        case 'gridDelete':
            return button(
                () => chain().deleteGrid().run(),
                !editor.can().deleteGrid(),
            )
        case 'clearFormatting':
            return button(() => chain().clearNodes().unsetAllMarks().run())
        case 'undo':
            return button(() => chain().undo().run(), !editor.can().undo())
        case 'redo':
            return button(() => chain().redo().run(), !editor.can().redo())
    }
}

function toolIcon(tool: Tool) {
    if (isIconAlias(tool.iconAlias))
        return <Icon alias={tool.iconAlias} size="sm" />
    if (tool.icon) return <Icon name={tool.icon} size="sm" />
    const alias = `forms::components.rich-editor.toolbar.${tool.name.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`)}`
    return isIconAlias(alias) ? <Icon alias={alias} size="sm" /> : null
}

function ToolButton({ tool }: { tool: Tool }) {
    const icon = toolIcon(tool)
    const showLabel = !icon || tool.hiddenLabel === false
    return withTooltip(
        <ToolbarButton
            {...withAttributes(tool.extraAttributes, {
                className: [
                    'fi-fo-rich-editor-tool',
                    showLabel && 'fi-fo-rich-editor-tool-with-label',
                    tool.active && tool.activeStyling !== false && 'fi-active',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
            type="button"
            data-rich-editor-tool={tool.name}
            aria-label={tool.label}
            aria-pressed={tool.toggle ? !!tool.active : undefined}
            disabled={tool.disabled}
            // A dialog restores focus before its action becomes available again.
            focusableWhenDisabled={!!tool.action}
            onMouseDown={(event) => event.preventDefault()}
            onClick={(event) => tool.run(event.currentTarget)}
        >
            {icon}
            {showLabel && (
                <span className="fi-fo-rich-editor-tool-label">
                    {tool.label}
                </span>
            )}
        </ToolbarButton>,
        showLabel ? null : tool.label,
    )
}

function Dropdown({
    group,
    tools,
}: {
    group: ToolbarButtonGroup
    tools: Tool[]
}) {
    const trigger = useRef<HTMLButtonElement>(null)
    const selected = tools.find(
        (tool) => tool.active && tool.activeStyling !== false,
    )
    const disabled = tools.every((tool) => tool.disabled)
    return (
        <div
            className={[
                'fi-fo-rich-editor-dropdown-tool',
                group.textualButtons &&
                    'fi-fo-rich-editor-dropdown-tool-textual',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            <Menu>
                {withTooltip(
                    <ToolbarButton
                        {...withAttributes(group.extraAttributes, {
                            className: [
                                'fi-fo-rich-editor-dropdown-tool-trigger',
                                selected && 'fi-active',
                            ]
                                .filter(Boolean)
                                .join(' '),
                        })}
                        ref={trigger}
                        render={<MenuTrigger />}
                        type="button"
                        aria-label={group.label}
                        data-rich-editor-tool={group.label}
                        disabled={disabled}
                        focusableWhenDisabled={tools.some(
                            (tool) => tool.action,
                        )}
                    >
                        {group.icon ? (
                            <Icon name={group.icon} size="sm" />
                        ) : (
                            (toolIcon(selected ?? tools[0]) ?? group.label)
                        )}
                        <Icon
                            alias="actions::action-group.dropdown-indicator"
                            className="fi-fo-rich-editor-dropdown-tool-chevron"
                            size="xs"
                        />
                    </ToolbarButton>,
                    group.label,
                )}
                <MenuContent
                    className="fi-fo-rich-editor-dropdown-tool-panel"
                    align="start"
                    sideOffset={4}
                    onKeyDownCapture={(event) => {
                        if (
                            group.textualButtons ||
                            (event.key !== 'ArrowLeft' &&
                                event.key !== 'ArrowRight')
                        )
                            return
                        event.preventDefault()
                        event.stopPropagation()
                        const forward =
                            (event.key === 'ArrowRight') !==
                            event.currentTarget.matches(':dir(rtl)')
                        event.target.dispatchEvent(
                            new KeyboardEvent('keydown', {
                                key: forward ? 'ArrowDown' : 'ArrowUp',
                                bubbles: true,
                                cancelable: true,
                            }),
                        )
                    }}
                >
                    <div className="fi-fo-rich-editor-dropdown-tool-menu">
                        {tools.map((tool) => {
                            const icon = toolIcon(tool)
                            const item = withAttributes(tool.extraAttributes, {
                                className: [
                                    'fi-fo-rich-editor-dropdown-tool-option',
                                    tool.active &&
                                        tool.activeStyling !== false &&
                                        'fi-active',
                                ]
                                    .filter(Boolean)
                                    .join(' '),
                                value: tool.name,
                                'aria-label': tool.label,
                                disabled: tool.disabled,
                                children: (
                                    <>
                                        {icon}
                                        {(group.textualButtons ||
                                            !icon ||
                                            tool.hiddenLabel === false) &&
                                            tool.label}
                                    </>
                                ),
                            })
                            const run = () => tool.run(trigger.current)
                            return tool.toggle ? (
                                <MenuCheckboxItem
                                    key={tool.name}
                                    {...item}
                                    checked={!!tool.active}
                                    onCheckedChange={run}
                                    closeOnSelect
                                />
                            ) : (
                                <MenuItem
                                    key={tool.name}
                                    {...item}
                                    onSelect={run}
                                />
                            )
                        })}
                    </div>
                </MenuContent>
            </Menu>
        </div>
    )
}

function eligible(editor: Editor, name: string, paragraph: boolean) {
    const { selection } = editor.state
    if (
        paragraph &&
        !selection.empty &&
        (selection instanceof TextSelection ||
            selection instanceof AllSelection) &&
        editor.isActive('paragraph')
    )
        return name === 'paragraph'
    return name !== 'paragraph' && editor.isActive(name)
}

function FloatingToolbar({
    editor,
    name,
    paragraph,
    children,
}: {
    editor: Editor
    name: string
    paragraph: boolean
    children: ReactNode
}) {
    const element = useRef<HTMLDivElement>(null)
    const scroller = editor.view.dom.closest<HTMLElement>(
        '.fi-fo-rich-editor-content',
    )
    useLayoutEffect(() => {
        const bubble = element.current
        if (!bubble || !scroller || name !== 'table') return

        // The table tools can wrap onto several lines in a narrow field.
        scroller.style.setProperty(
            '--table-toolbar-height',
            'var(--fi-control-min-height)',
        )
        const observer = new ResizeObserver(() => {
            if (!bubble.isConnected || editor.isDestroyed) return
            scroller.style.setProperty(
                '--table-toolbar-height',
                `${bubble.offsetHeight}px`,
            )
            editor.view.dispatch(
                editor.state.tr.setMeta(
                    'floatingToolbar::table',
                    'updatePosition',
                ),
            )
        })
        observer.observe(bubble)
        return () => {
            observer.disconnect()
            scroller.style.removeProperty('--table-toolbar-height')
        }
    }, [editor, name, scroller])

    const options = useMemo<BubbleMenuProps['options']>(
        () => ({
            placement: name === 'grid' ? 'top-end' : 'bottom',
            offset: ({ elements }) =>
                name === 'table' || elements.reference instanceof Range
                    ? 6
                    : 15,
            flip:
                name === 'table' && scroller
                    ? { boundary: scroller, crossAxis: false, padding: 6 }
                    : true,
            shift: { boundary: scroller ?? undefined, padding: 8 },
            size: {
                boundary: scroller ?? undefined,
                padding: 8,
                apply({ availableWidth, elements }) {
                    elements.floating.style.maxWidth = `${Math.max(0, availableWidth)}px`
                },
            },
            hide: true,
            scrollTarget: scroller ?? window,
            onShow: () => {
                // TipTap puts the wrapper in the tab order. Alt+F10 focuses its tools directly.
                if (element.current) element.current.tabIndex = -1
            },
        }),
        [name, scroller],
    )
    const reference = useCallback(() => {
        const { selection } = editor.state
        const parentAt = (position: number) => {
            const { node } = editor.view.domAtPos(position)
            return node instanceof Element ? node : node.parentElement
        }
        if (name === 'grid')
            return parentAt(selection.from)?.closest('.grid-layout') ?? null

        // Keep adjacent rows clickable without sending the tools to the end of a long table.
        let { from, to } = selection
        for (const range of selection.ranges) {
            from = Math.min(from, range.$from.pos)
            to = Math.max(to, range.$to.pos)
        }
        const first = parentAt(from)?.closest('tr')
        const last = parentAt(to)?.closest('tr')
        if (!first || !last || first.parentElement !== last.parentElement)
            return null
        const rows = document.createRange()
        rows.setStartBefore(first.previousElementSibling ?? first)
        rows.setEndAfter(last.nextElementSibling ?? last)
        return rows.getBoundingClientRect().height <
            Math.min(window.innerHeight, scroller?.clientHeight ?? Infinity)
            ? rows
            : null
    }, [editor, name, scroller])
    const shouldShow = useCallback(
        () =>
            !editor.isDestroyed &&
            editor.isEditable &&
            (editor.isFocused ||
                !!element.current?.contains(document.activeElement)) &&
            eligible(editor, name, paragraph),
        [editor, name, paragraph],
    )
    return (
        <BubbleMenu
            ref={element}
            editor={editor}
            pluginKey={`floatingToolbar::${name}`}
            updateDelay={0}
            appendTo={scroller?.parentElement ?? undefined}
            shouldShow={shouldShow}
            getReferencedVirtualElement={reference}
            options={options}
            className="fi-fo-rich-editor-bubble"
        >
            {children}
        </BubbleMenu>
    )
}

export function Formatting(props: FormattingProps) {
    const { editor, settings, focusToolbar } = props
    const t = useTranslations()
    const { toolbarButtons, floatingToolbars, stickyToolbar } = settings
    const toolbars = useRef(new Map<string, HTMLDivElement>())
    useEditorState({
        editor,
        selector: ({ transactionNumber }) => transactionNumber,
    })

    const tools = new Map<string, Tool | undefined>()
    function tool(name: string, optional = false): Tool[] {
        if (
            ((name === 'customBlocks' &&
                !settings.customBlocks?.some(({ blocks }) => blocks.length)) ||
                (name === 'mergeTags' && !settings.mergeTags?.length)) &&
            !settings.tools?.some((tool) => tool.name === name)
        )
            return []
        if (
            name === 'attachFiles' &&
            !settings.tools?.some((tool) => tool.name === name)
        ) {
            if (!settings.fileAttachments) return []
            const image = selectedImage(editor.state.selection)
            const buttons: Tool[] = []
            if (props.picker)
                buttons.push({
                    name: image ? 'replaceImage' : name,
                    label: t(
                        image
                            ? 'filament-forms::components.rich_editor.tools.replace_image'
                            : 'filament-forms::components.rich_editor.tools.attach_files',
                    ),
                    disabled: props.picker.disabled,
                    run: () => props.picker?.choose(),
                })
            buttons.push({
                name: 'editImage',
                label: t(
                    'filament-forms::components.rich_editor.tools.edit_image',
                ),
                action: name,
                disabled: !image || !props.canOpen(name),
                run: props.editImage,
            })
            return buttons
        }
        if (!tools.has(name)) tools.set(name, resolveTool(props, name, t))
        const button = tools.get(name)
        if (!button && optional) return []
        if (!button) throw new Error(`Unknown rich editor tool "${name}".`)
        return [button]
    }
    const floating = floatingToolbars.flatMap(({ node, buttons }) => {
        const content = toolbar(node, [buttons])
        return content ? [{ node, content }] : []
    })
    const paragraph = floating.some(({ node }) => node === 'paragraph')

    useLayoutEffect(() => {
        focusToolbar.current = () => {
            const names = [
                ...floatingToolbars
                    .filter(({ node }) => eligible(editor, node, paragraph))
                    .map(({ node }) => node),
                '',
            ]
            const current = names.findIndex((name) =>
                toolbars.current.get(name)?.contains(document.activeElement),
            )
            for (let offset = 1; offset <= names.length; offset++) {
                const name = names[(current + offset) % names.length]
                const toolbar = toolbars.current.get(name)
                const button =
                    toolbar?.querySelector<HTMLElement>(
                        'button[tabindex="0"]:not(:disabled)',
                    ) ??
                    toolbar?.querySelector<HTMLElement>('button:not(:disabled)')
                if (!button) continue
                if (name) {
                    const key = `floatingToolbar::${name}`
                    editor.view.dispatch(editor.state.tr.setMeta(key, 'show'))
                    editor.view.dispatch(
                        editor.state.tr.setMeta(key, 'updatePosition'),
                    )
                }
                button.focus()
                return true
            }
            return false
        }
        return () => {
            focusToolbar.current = null
        }
    }, [editor, floatingToolbars, focusToolbar, paragraph])

    function toolbar(
        name: string,
        groups: RichEditorFieldProps['toolbarButtons'],
    ) {
        const content = groups.flatMap((buttons, index) => {
            const items = buttons.flatMap((item, position) => {
                if (typeof item === 'string') {
                    return tool(item).map((button) => (
                        <ToolButton
                            key={`${position}:${button.name}`}
                            tool={button}
                        />
                    ))
                }
                const available = item.buttons.flatMap((name) =>
                    tool(name, true),
                )
                if (!available.length) return []
                return (
                    <Dropdown
                        key={`${position}:${item.label}`}
                        group={item}
                        tools={available}
                    />
                )
            })
            if (!items.length) return []
            return (
                <ToolbarGroup
                    key={`${index}:${JSON.stringify(buttons)}`}
                    className="fi-fo-rich-editor-toolbar-group"
                >
                    {items}
                </ToolbarGroup>
            )
        })
        if (!content.length) return null
        return (
            <Toolbar
                disabled={props.disabled}
                ref={(element) => {
                    if (element) toolbars.current.set(name, element)
                    else toolbars.current.delete(name)
                }}
                aria-label={t(
                    name
                        ? 'filament-forms::components.rich_editor.toolbar.contextual_label'
                        : 'filament-forms::components.rich_editor.toolbar.label',
                )}
                className={
                    name
                        ? 'fi-fo-rich-editor-floating-toolbar'
                        : [
                              'fi-fo-rich-editor-toolbar',
                              stickyToolbar &&
                                  'fi-fo-rich-editor-sticky-toolbar',
                          ]
                              .filter(Boolean)
                              .join(' ')
                }
                onBlur={(event) => {
                    if (
                        name &&
                        !editor.isDestroyed &&
                        !event.currentTarget.contains(event.relatedTarget)
                    )
                        editor.view.dispatch(
                            editor.state.tr.setMeta(
                                `floatingToolbar::${name}`,
                                'hide',
                            ),
                        )
                }}
                onKeyDown={(event) => {
                    if ((event.target as HTMLElement).closest('[role="menu"]'))
                        return
                    if (event.key === 'Escape') {
                        event.stopPropagation()
                        editor.commands.focus()
                    } else if (
                        event.key === 'F10' &&
                        event.altKey &&
                        !event.ctrlKey &&
                        !event.metaKey &&
                        !event.shiftKey &&
                        focusToolbar.current?.()
                    )
                        event.preventDefault()
                }}
            >
                {content}
            </Toolbar>
        )
    }
    return (
        <Fragment>
            {toolbar('', toolbarButtons)}
            {floating.map(({ node: name, content }) => (
                <FloatingToolbar
                    key={name}
                    editor={editor}
                    name={name}
                    paragraph={paragraph}
                >
                    {content}
                </FloatingToolbar>
            ))}
        </Fragment>
    )
}
