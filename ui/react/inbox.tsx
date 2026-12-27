import { type ReactNode, useState } from 'react'

import type {
    BuiltInSchemaComponent,
    InboxItemProps,
    InboxProps,
    SchemaComponent,
    SchemaLayout,
} from '../core/contract'
import { EmptyState } from './empty-state'
import { withAttributes } from './input-attributes'
import { InputWrapper } from './input-wrapper'
import { Schema, useSchemaVisibility } from './schema'

type Item = Extract<BuiltInSchemaComponent, { type: 'inbox-item' }>

function queue({ assignee }: InboxItemProps) {
    return assignee ? `${assignee.type}:${assignee.id}` : 'unassigned'
}

export function Inbox({
    schema,
    layout,
    extraAttributes,
}: InboxProps & {
    schema: SchemaComponent[]
    layout?: SchemaLayout
}) {
    const [filter, setFilter] = useState('mine')
    const isVisible = useSchemaVisibility()
    const items: Item[] = []
    const placeholders: SchemaComponent[] = []
    for (const item of schema) {
        if (!isVisible(item)) continue
        if (item.type === 'inbox-item' && 'title' in item.props)
            items.push(item as Item)
        else placeholders.push(item)
    }
    const assignees = new Map<string, string>()
    for (const { props } of items) {
        const { assignee } = props
        if (assignee)
            assignees.set(
                queue(props),
                `${assignee.type === 'group' ? 'Group' : 'Person'}: ${assignee.label}`,
            )
    }
    const current =
        filter.includes(':') && !assignees.has(filter) ? 'mine' : filter
    if (filter !== current) setFilter(current)

    const visible = items.filter(
        ({ props }) =>
            current === 'all' ||
            (current === 'mine'
                ? props.assignee?.mine
                : queue(props) === current),
    )

    return (
        <section
            aria-label="Inbox"
            {...withAttributes(extraAttributes, { className: 'fi-inbox' })}
        >
            <div className="fi-inbox-header">
                <span aria-live="polite">{visible.length} outstanding</span>
                <InputWrapper>
                    <div className="fi-select-input-ctn">
                        <select
                            className="fi-input fi-select-input fi-select-input-btn"
                            aria-label="Filter by assignee"
                            value={current}
                            onChange={(event) => setFilter(event.target.value)}
                        >
                            <option value="mine">Mine</option>
                            <option value="all">All work</option>
                            <option value="unassigned">Unassigned</option>
                            {[...assignees]
                                .sort(([, a], [, b]) => a.localeCompare(b))
                                .map(([key, label]) => (
                                    <option key={key} value={key}>
                                        {label}
                                    </option>
                                ))}
                        </select>
                    </div>
                </InputWrapper>
            </div>
            {visible.length || placeholders.length ? (
                <Schema
                    schema={[...visible, ...placeholders]}
                    layout={layout}
                    list="ul"
                />
            ) : (
                <EmptyState
                    heading={
                        items.length
                            ? 'No work matches this filter'
                            : 'No outstanding work'
                    }
                    description={
                        items.length
                            ? 'Choose All work to see other items.'
                            : null
                    }
                    contained={false}
                />
            )}
        </section>
    )
}

export function InboxItem({
    title,
    assignee,
    extraAttributes,
    children,
}: InboxItemProps & { children: ReactNode }) {
    return (
        <div
            {...withAttributes(extraAttributes, { className: 'fi-inbox-item' })}
        >
            <div>
                <strong>{title}</strong>
                <div className="fi-inbox-assignee">
                    {assignee?.type === 'group' && 'Group: '}
                    {assignee?.label ?? 'Unassigned'}
                </div>
            </div>
            {children}
        </div>
    )
}
