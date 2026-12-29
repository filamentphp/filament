import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandGroupLabel,
    CommandInput,
    CommandItem,
    CommandList,
} from '@ui-sdk/react/command'
import {
    Menu,
    MenuContent,
    MenuGroup,
    MenuGroupLabel,
    MenuItem,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import { type ReactElement, useRef, useState } from 'react'

import type { BuilderFieldProps, FormValue } from '../core/contract'
import { Button, type ButtonProps } from './button'
import { gridStyle } from './grid'
import { Icon } from './icon'
import { Schema } from './schema'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

export function blockPicker(builder?: BuilderFieldProps) {
    if (!builder) return

    return (
        trigger: ReactElement<ButtonProps>,
        choose: (values: Record<string, unknown>) => void,
        tooltip?: string | null,
    ) => (
        <BlockPicker
            builder={builder}
            trigger={trigger}
            tooltip={tooltip}
            choose={(block) => choose({ block })}
        />
    )
}

function BlockPicker({
    builder,
    trigger,
    tooltip,
    choose,
}: {
    builder: BuilderFieldProps
    trigger: ReactElement<ButtonProps>
    tooltip?: string | null
    choose: (block: string) => void
}) {
    const t = useTranslations()
    const [open, setOpen] = useState(false)
    const button = useRef<HTMLButtonElement>(null)
    const { blocks, searchable, searchPrompt, blockPickerWidth } = builder
    const groups = new Map<string | null, typeof blocks>([[null, []]])
    if (open) {
        for (const block of blocks) {
            const group = groups.get(block.group) ?? []
            group.push(block)
            groups.set(block.group, group)
        }
    }
    const select = (block: string) => {
        if (trigger.props.disabled) return
        setOpen(false)
        // The action (and any modal it opens) should restore focus to its own trigger.
        button.current?.focus()
        choose(block)
    }
    const Group = searchable ? CommandGroup : MenuGroup
    const Label = searchable ? CommandGroupLabel : MenuGroupLabel
    const Item = searchable ? CommandItem : MenuItem
    const List = searchable ? CommandList : 'div'
    const option = (block: (typeof blocks)[number]) => (
        <Item
            key={block.name}
            label={block.label}
            value={block.name}
            className="fi-dropdown-list-item fi-action-group-item"
            render={<Button type="button" color="gray" variant="outlined" />}
        >
            {block.icon && <Icon name={block.icon} size="sm" />}
            <bdi>{block.label}</bdi>
        </Item>
    )
    const list = (
        <List
            className="fi-sc fi-fo-builder-block-picker-groups"
            data-columns=""
            style={gridStyle({ columns: builder.blockPickerColumns })}
        >
            {groups.get(null)?.map(option)}
            {[...groups].map(
                ([name, items]) =>
                    name !== null && (
                        <Group
                            key={name}
                            className="fi-fo-builder-block-picker-group"
                        >
                            <Label className="fi-fo-builder-block-picker-group-label">
                                {name}
                            </Label>
                            {items.map(option)}
                        </Group>
                    ),
            )}
        </List>
    )
    const Trigger = searchable ? PopoverTrigger : MenuTrigger
    const control = withTooltip(
        <Trigger
            ref={button}
            disabled={trigger.props.disabled}
            render={trigger}
        />,
        tooltip,
    )
    const panel = {
        'aria-label': trigger.props['aria-label'],
        sideOffset: 6,
        collisionPadding: 12,
        className: [
            'fi-dropdown-panel fi-fo-builder-block-picker',
            blockPickerWidth && `fi-width-${blockPickerWidth}`,
        ]
            .filter(Boolean)
            .join(' '),
    }
    if (!searchable)
        return (
            <Menu open={open} onOpenChange={setOpen} onAction={select}>
                {control}
                <MenuContent {...panel}>{list}</MenuContent>
            </Menu>
        )
    return (
        <Popover open={open} onOpenChange={setOpen}>
            {control}
            <PopoverContent {...panel} initialFocus="input">
                <Command
                    filter="contains"
                    onAction={select}
                    announcement={(change) =>
                        change.type === 'results' && change.count
                            ? t(
                                  'filament-forms::components.select.announcements.results',
                                  { count: change.count },
                              )
                            : null
                    }
                >
                    <CommandInput
                        className="fi-select-input-search-ctn fi-fo-builder-block-picker-search-ctn"
                        aria-label={searchPrompt}
                        placeholder={searchPrompt}
                    />
                    {list}
                    <CommandEmpty className="fi-fo-builder-block-picker-no-search-results-message">
                        {builder.noSearchResultsMessage}
                    </CommandEmpty>
                </Command>
            </PopoverContent>
        </Popover>
    )
}

/** Index the form's flat state once, even when many blocks share a preview. */
export function blockData(name: string, values: Record<string, FormValue>) {
    const data = new Map<string, Record<string, FormValue>>()
    const prefix = `${name}.`
    for (const [path, value] of Object.entries(values)) {
        if (!path.startsWith(prefix)) continue
        const separator = path.indexOf('.', prefix.length)
        if (!path.startsWith('.data.', separator)) continue
        const item = path.slice(prefix.length, separator)
        const fields = data.get(item) ?? Object.create(null)
        fields[path.slice(separator + '.data.'.length)] = value
        data.set(item, fields)
    }
    return data
}

export function BlockPreview({
    preview,
    rootHeadingLevel,
    data,
    interactive,
    edit,
    label,
}: {
    preview: string
    rootHeadingLevel?: number
    data?: Record<string, FormValue>
    interactive: boolean
    edit?: (trigger: HTMLElement) => void
    label: string
}) {
    return (
        <>
            <div
                className={[
                    'fi-fo-builder-item-preview',
                    interactive && 'fi-interactive',
                ]
                    .filter(Boolean)
                    .join(' ')}
                inert={!interactive}
                dir="auto"
            >
                <Schema
                    unwrapped
                    layout={{ rootHeadingLevel }}
                    schema={[{ type: preview, props: data ?? {} }]}
                />
            </div>
            {!interactive && edit && (
                <button
                    type="button"
                    className="fi-fo-builder-item-preview-edit-overlay"
                    aria-label={label}
                    onClick={(event) => edit(event.currentTarget)}
                />
            )}
        </>
    )
}
