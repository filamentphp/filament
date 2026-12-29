import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import { type ReactNode, useState } from 'react'

import type { RecordGroup, TableProps } from '../core/contract'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { Button } from './button'
import { Icon } from './icon'
import { Select, toSingle } from './select'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

export function TableGrouping({
    table,
    loading,
    load,
}: {
    table: TableProps
    loading: boolean
    load: (change: Pick<TableProps, 'grouping' | 'groupingDirection'>) => void
}) {
    const t = useTranslations()
    const { groups = [], grouping = '', groupingDirection = 'asc' } = table
    const groupBy = t('filament-tables::table.grouping.fields.group.label')
    const action = table.groupRecordsTriggerAction
    const label =
        action?.label || t('filament-tables::table.actions.group.label')
    const color = action?.color ?? 'gray'
    const trigger = actionTrigger(action ?? { trigger: 'iconButton' }, {
        text: label,
        color,
        defaultIcon: action ? undefined : 'tables::actions.group',
    })

    function fields(inline: boolean) {
        const selectProps = {
            wrapper: { hiddenLabel: inline },
            extraInputAttributes: { form: '' },
            native: false,
            selectablePlaceholder: false,
            disabled: loading,
        }

        return (
            <div className="fi-ta-grouping-settings-fields">
                <Select
                    {...selectProps}
                    name="grouping"
                    label={groupBy}
                    prefix={inline ? groupBy : undefined}
                    options={[
                        {
                            value: '',
                            label: t(
                                'filament-tables::table.grouping.fields.group.options.none',
                            ),
                        },
                        ...groups.map(({ id, label }) => ({
                            value: id,
                            label,
                        })),
                    ]}
                    value={grouping}
                    onValueChange={(value) => {
                        const next = toSingle(value) ?? ''
                        load({
                            grouping: next,
                            groupingDirection: next
                                ? groupingDirection
                                : undefined,
                        })
                    }}
                />
                {grouping && !table.groupingDirectionSettingHidden && (
                    <Select
                        {...selectProps}
                        name="groupingDirection"
                        label={t(
                            'filament-tables::table.grouping.fields.direction.label',
                        )}
                        options={[
                            {
                                value: 'asc',
                                label: t(
                                    'filament-tables::table.grouping.fields.direction.options.asc',
                                ),
                            },
                            {
                                value: 'desc',
                                label: t(
                                    'filament-tables::table.grouping.fields.direction.options.desc',
                                ),
                            },
                        ]}
                        value={groupingDirection}
                        onValueChange={(value) =>
                            load({
                                groupingDirection:
                                    value === 'desc' ? 'desc' : 'asc',
                            })
                        }
                    />
                )}
            </div>
        )
    }

    return (
        <div className="fi-ta-grouping-settings">
            <Popover>
                {withTooltip(
                    <PopoverTrigger
                        {...actionAttributes(action?.extraAttributes)}
                        aria-label={withBadge(label, action?.badge)}
                        disabled={loading || action?.disabled}
                        focusableWhenDisabled
                        render={
                            <Button
                                color={color}
                                variant={trigger.variant}
                                size={trigger.size}
                                className={[
                                    trigger.className,
                                    action?.extraAttributes?.class,
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                            />
                        }
                    >
                        {trigger.content}
                    </PopoverTrigger>,
                    action?.tooltip,
                )}
                <PopoverContent
                    className="fi-ta-grouping-dropdown"
                    aria-label={label}
                    align="start"
                    sideOffset={8}
                    collisionPadding={12}
                >
                    {fields(false)}
                </PopoverContent>
            </Popover>
            {!table.groupingSettingsInDropdownOnDesktop && fields(true)}
        </div>
    )
}

function GroupHeader({
    table,
    group,
    colSpan,
    collapsed,
    toggle,
}: {
    table: TableProps
    group: RecordGroup
    colSpan: number
    collapsed: boolean
    toggle: () => void
}) {
    const label = table.groups?.find(({ id }) => id === group.id)?.label
    const prefix = table.titlePrefixedWithLabel !== false && label
    const title = group.title || '—'

    return (
        <tr className="fi-ta-row fi-ta-group-header-row">
            <th
                className="fi-ta-group-header-cell"
                scope="rowgroup"
                colSpan={colSpan}
            >
                <div
                    className={[
                        'fi-ta-group-header',
                        table.collapsible && 'fi-collapsible',
                        collapsed && 'fi-collapsed',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    <div>
                        <div className="fi-ta-group-heading">
                            <bdi>{prefix ? `${prefix}: ${title}` : title}</bdi>
                        </div>
                        {group.description && (
                            <p className="fi-ta-group-description">
                                <bdi>{group.description}</bdi>
                            </p>
                        )}
                    </div>
                    {table.collapsible && (
                        <ButtonRoot
                            className="fi-icon-btn"
                            aria-label={
                                prefix
                                    ? `${prefix}: ${title}`
                                    : group.title || label || group.id
                            }
                            aria-expanded={!collapsed}
                            onClick={toggle}
                        >
                            <Icon
                                alias="tables::grouping.collapse-button"
                                size="sm"
                            />
                        </ButtonRoot>
                    )}
                </div>
            </th>
        </tr>
    )
}

export function TableRecords({
    table,
    colSpan,
    renderRow,
    reorderableRows,
}: {
    table: TableProps
    colSpan: number
    reorderableRows: ReactNode
    renderRow: (
        record: TableProps['records'][number],
        hidden: boolean,
    ) => ReactNode
}) {
    const [collapsed, setCollapsed] = useState(() => new Map<string, boolean>())
    const { records } = table
    if (table.reordering) return reorderableRows
    if (!records.some((record) => record.group)) {
        return (
            <tbody className="fi-ta-records">
                {records.map((record) => renderRow(record, false))}
            </tbody>
        )
    }

    const sections: { group?: RecordGroup; records: TableProps['records'] }[] =
        []
    for (const record of records) {
        const previous = sections.at(-1)
        if (
            previous &&
            previous.group?.id === record.group?.id &&
            previous.group?.key === record.group?.key
        ) {
            previous.records.push(record)
        } else {
            sections.push({ group: record.group, records: [record] })
        }
    }

    return sections.map(({ group, records }) => {
        const identity = JSON.stringify([group?.id, group?.key])
        const hidden = !!(
            group &&
            table.collapsible &&
            (collapsed.get(identity) ?? table.collapsedGroupsByDefault)
        )

        return (
            <tbody key={records[0].key} className="fi-ta-records">
                {group && (
                    <GroupHeader
                        group={group}
                        table={table}
                        colSpan={colSpan}
                        collapsed={hidden}
                        toggle={() =>
                            setCollapsed((previous) =>
                                new Map(previous).set(identity, !hidden),
                            )
                        }
                    />
                )}
                {records.map((record) => renderRow(record, hidden))}
            </tbody>
        )
    })
}
