import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import { Fragment, type ReactNode, useState } from 'react'

import type { HeadingLevel, RecordGroup, TableProps } from '../core/contract'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { Button } from './button'
import { Icon } from './icon'
import { Select, toSingle } from './select'
import {
    type KeyedSummary,
    SummaryHeaderCells,
    type SummaryLayout,
    SummaryRow,
    summaryHeaderSpan,
    SummaryTable,
} from './table-summary'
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
    heading: Heading,
    collapsed,
    toggle,
}: {
    table: TableProps
    group: RecordGroup
    heading: HeadingLevel | 'p' | 'div'
    collapsed: boolean
    toggle: () => void
}) {
    const label = table.groups?.find(({ id }) => id === group.id)?.label
    const prefix = table.titlePrefixedWithLabel !== false && label
    const title = group.title || '—'

    return (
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
                <Heading className="fi-ta-group-heading">
                    <bdi>{prefix ? `${prefix}: ${title}` : title}</bdi>
                </Heading>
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
                    <Icon alias="tables::grouping.collapse-button" size="sm" />
                </ButtonRoot>
            )}
        </div>
    )
}

export function TableRecords({
    table,
    label,
    groupHeading,
    stacked,
    colSpan,
    renderRow,
    reorderableRows,
    summaryLayout,
}: {
    table: TableProps
    label: string
    groupHeading: HeadingLevel | 'p' | 'div'
    stacked: boolean
    colSpan: number
    reorderableRows: ReactNode
    summaryLayout: SummaryLayout
    renderRow: (
        record: TableProps['records'][number],
        hidden: boolean,
        striped: boolean,
    ) => ReactNode
}) {
    const [collapsed, setCollapsed] = useState(() => new Map<string, boolean>())
    const { records } = table
    if (table.reordering) return reorderableRows
    const list = stacked || !!table.hasColumnsLayout

    function listSummary(
        summaries: KeyedSummary[],
        hidden?: boolean,
        className?: string,
    ) {
        const content = (
            <SummaryTable
                summaries={summaries}
                columns={summaryLayout.columns}
                className={className}
            />
        )
        if (table.hasColumnsLayout)
            return (
                <div className="fi-ta-group-summary" hidden={hidden}>
                    {content}
                </div>
            )
        return (
            <tbody className="fi-ta-group-summary" hidden={hidden}>
                <tr>
                    <td>{content}</td>
                </tr>
            </tbody>
        )
    }

    if (table.groupsOnly) {
        const summaries = (table.groupSummaries ?? []).map((summary) => ({
            key: JSON.stringify([summary.id, summary.key]),
            summary,
        }))
        if (list) return listSummary(summaries, false, 'fi-ta-groups-only')
        return (
            <tbody className="fi-ta-records fi-ta-groups-only">
                {summaries.map(({ key, summary }) => (
                    <SummaryRow
                        key={key}
                        summary={summary}
                        layout={summaryLayout}
                    />
                ))}
            </tbody>
        )
    }

    const grouped = records.some((record) => record.group)
    const sections: { group?: RecordGroup; records: TableProps['records'] }[] =
        grouped ? [] : [{ records }]
    for (const record of grouped ? records : []) {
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

        const header = group && (
            <GroupHeader
                group={group}
                table={table}
                heading={groupHeading}
                collapsed={hidden}
                toggle={() =>
                    setCollapsed((previous) =>
                        new Map(previous).set(identity, !hidden),
                    )
                }
            />
        )
        // Stripes restart in each group, as the first row of a group is never striped.
        const rows = records.map((record, index) =>
            renderRow(record, hidden, !!table.striped && index % 2 === 1),
        )
        const key = grouped ? records[0].key : 'records'
        const name = group?.title || label
        const summary =
            group &&
            table.groupSummaries?.find(
                ({ id, key }) => id === group.id && key === group.key,
            )
        const span =
            summary && table.summariesInHeader && !list
                ? summaryHeaderSpan(summary, summaryLayout.columns)
                : 0
        // Without a column before the first summary, the title has no cell of its own,
        // so the summary takes the next row and stays visible while collapsed.
        const inHeader = !!table.summariesInHeader && (list || span > 0)
        const listSummaries = summary && [
            { key: JSON.stringify([summary.id, summary.key]), summary },
        ]
        if (table.hasColumnsLayout) {
            return (
                <Fragment key={key}>
                    {header && (
                        <div className="fi-ta-group-header-cell">{header}</div>
                    )}
                    {listSummaries && inHeader && listSummary(listSummaries)}
                    <ul className="fi-ta-content" aria-label={name}>
                        {rows}
                    </ul>
                    {listSummaries &&
                        !inHeader &&
                        listSummary(listSummaries, hidden)}
                </Fragment>
            )
        }
        const headerSummary = summary && inHeader && !list
        const headingRow = header && (
            <tr className="fi-ta-row fi-ta-group-header-row">
                <th
                    className="fi-ta-group-header-cell"
                    scope={stacked ? undefined : 'rowgroup'}
                    colSpan={
                        headerSummary ? summaryLayout.before + span : colSpan
                    }
                >
                    {header}
                </th>
                {headerSummary && (
                    <SummaryHeaderCells
                        summary={summary}
                        layout={summaryLayout}
                        span={span}
                    />
                )}
            </tr>
        )
        return (
            <Fragment key={key}>
                {stacked && headingRow && <tbody>{headingRow}</tbody>}
                {stacked &&
                    listSummaries &&
                    inHeader &&
                    listSummary(listSummaries)}
                <tbody
                    className={stacked ? 'fi-ta-content' : 'fi-ta-records'}
                    role={stacked ? 'list' : undefined}
                    aria-label={stacked ? name : undefined}
                >
                    {!stacked && headingRow}
                    {!stacked &&
                        summary &&
                        !inHeader &&
                        table.summariesInHeader && (
                            <SummaryRow
                                summary={summary}
                                layout={summaryLayout}
                            />
                        )}
                    {rows}
                    {!stacked && summary && !table.summariesInHeader && (
                        <SummaryRow
                            summary={summary}
                            layout={summaryLayout}
                            hidden={hidden}
                        />
                    )}
                </tbody>
                {stacked &&
                    listSummaries &&
                    !inHeader &&
                    listSummary(listSummaries, hidden)}
            </Fragment>
        )
    })
}
