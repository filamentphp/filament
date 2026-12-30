import {
    Menu,
    MenuContent,
    MenuGroup,
    MenuGroupLabel,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@ui-sdk/react/segmented-control'
import {
    Fragment,
    type ReactNode,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type { FormValue, RuleBuilderProps } from '../core/contract'
import { validationMessages } from '../core/object'
import { Button } from './button'
import { useField } from './component-methods'
import { DropdownItem } from './dropdown'
import { FieldWrapper } from './field-wrapper'
import { useFieldState } from './form'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { LocalFields } from './local-fields'
import { ItemIds } from './schema'
import { Select } from './select'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

type Constraint = RuleBuilderProps['constraints'][number]
type Operator = Constraint['operators'][number]
type Condition = {
    constraint: string
    operator: string
    settings?: Record<string, FormValue>
}
type Group = { boolean: 'and' | 'or'; rules: Rule[] }
export type Rule = Group | Condition

export function countRules(rule: Rule): number {
    return 'rules' in rule
        ? rule.rules.reduce((count, child) => count + countRules(child), 0)
        : 1
}

function condition(
    constraint: Constraint,
    operator: Operator,
    previous?: Condition,
    inverse = false,
): Condition {
    return {
        constraint: constraint.name,
        operator: inverse ? `${operator.name}.inverse` : operator.name,
        ...(operator.schema.length > 0 && {
            settings: previous?.settings ?? { ...operator.defaults },
        }),
    }
}

function ConstraintPicker({
    builder,
    addsGroup = false,
    full,
    add,
}: {
    builder: RuleBuilderProps
    addsGroup?: boolean
    full: boolean
    add: (rule: Condition) => void
}) {
    const t = useTranslations()
    const groups = Map.groupBy(
        builder.constraints.filter(({ operators }) => operators.length),
        ({ group }) => group,
    )
    const disabled = builder.disabled || full || !groups.size
    const items = (constraints: Constraint[]) =>
        constraints.map((constraint) => (
            <DropdownItem
                key={constraint.name}
                icon={constraint.icon}
                onClick={() =>
                    add(condition(constraint, constraint.operators[0]))
                }
            >
                {constraint.label}
            </DropdownItem>
        ))

    return (
        <Menu>
            {withTooltip(
                <MenuTrigger
                    disabled={disabled}
                    focusableWhenDisabled={full}
                    render={<Button color="gray" />}
                >
                    <Icon
                        alias={
                            addsGroup
                                ? 'query-builder::or-group.add-group-action'
                                : 'query-builder::add-rule-action'
                        }
                        size="sm"
                    />
                    {addsGroup
                        ? t(
                              'filament-query-builder::query-builder.actions.add_rule_group.label',
                          )
                        : t(
                              'filament-query-builder::query-builder.actions.add_rule.label',
                          )}
                </MenuTrigger>,
                full
                    ? t(
                          'filament-query-builder::query-builder.max_rules_reached_tooltip',
                          { count: builder.maxRules },
                      )
                    : null,
                { type: 'description' },
            )}
            {!disabled && (
                <MenuContent
                    className="fi-action-group-menu fi-fo-builder-block-picker"
                    align="start"
                    sideOffset={6}
                    collisionPadding={12}
                >
                    {items(groups.get(null) ?? [])}
                    {[...groups].map(
                        ([label, constraints]) =>
                            label !== null && (
                                <MenuGroup
                                    key={label}
                                    className="fi-fo-builder-block-picker-group"
                                >
                                    <MenuGroupLabel className="fi-fo-builder-block-picker-group-label">
                                        {label}
                                    </MenuGroupLabel>
                                    {items(constraints)}
                                </MenuGroup>
                            ),
                    )}
                </MenuContent>
            )}
        </Menu>
    )
}

function RuleFields({
    rule,
    constraint,
    path,
    disabled,
    change,
}: {
    rule: Condition
    constraint: Constraint
    path: string
    disabled: boolean
    change: (rule: Condition, typing?: boolean) => void
}) {
    const form = useFieldState()!
    const choices = constraint.operators.flatMap((operator) => [
        {
            value: operator.name,
            label: operator.label,
            operator,
            inverse: false,
        },
        {
            value: `${operator.name}.inverse`,
            label: operator.inverseLabel,
            operator,
            inverse: true,
        },
    ])
    const operator = choices.find(
        ({ value }) => value === rule.operator,
    )?.operator

    return (
        <div className="fi-fo-builder-item-content">
            <Select
                name={`${path}.operator`}
                label={constraint.label}
                prefixIcon={constraint.icon}
                inlinePrefix
                disabled={disabled}
                selectablePlaceholder={false}
                extraInputAttributes={{ form: '' }}
                options={choices}
                value={rule.operator}
                onValueChange={(value) => {
                    const selected = choices.find(
                        (choice) => choice.value === value,
                    )
                    if (selected)
                        change(
                            condition(
                                constraint,
                                selected.operator,
                                operator === selected.operator ||
                                    JSON.stringify(operator?.schema) ===
                                        JSON.stringify(selected.operator.schema)
                                    ? rule
                                    : undefined,
                                selected.inverse,
                            ),
                        )
                }}
            />
            {!!operator?.schema.length && (
                <ItemIds key={operator.name} schema={operator.schema}>
                    <LocalFields
                        componentKey={`${form.componentKey}.${path}.settings`}
                        schema={operator.schema}
                        values={rule.settings ?? {}}
                        submitting={form.submitting}
                        errors={form.errors}
                        errorPrefix={`${path}.settings.`}
                        setValue={(name, value, debounce) => {
                            change(
                                {
                                    ...rule,
                                    settings: {
                                        ...rule.settings,
                                        [name]: value,
                                    },
                                },
                                Boolean(debounce),
                            )
                            return undefined
                        }}
                    />
                </ItemIds>
            )}
        </div>
    )
}

function RuleGroup({
    builder,
    group,
    depth,
    path,
    remaining,
    actions,
    change,
}: {
    builder: RuleBuilderProps
    group: Group
    depth: number
    path: string
    remaining: number
    actions?: ReactNode
    change: (group: Group, typing?: boolean) => void
}) {
    const t = useTranslations()
    const { rules, boolean } = group
    const separators = {
        and: t('filament-query-builder::query-builder.item_separators.and'),
        or: t('filament-query-builder::query-builder.item_separators.or'),
    }
    const root = useRef<HTMLDivElement>(null)
    const focus = useRef<number>(null)
    // Keep the editor mounted across edits and sibling removals without adding keys to the filter.
    const [identity] = useState(() => ({
        keys: new WeakMap<Rule, number>(),
        next: 0,
    }))

    useLayoutEffect(() => {
        if (focus.current === null) return
        const item = root.current?.querySelectorAll(
            ':scope > .fi-fo-builder-items > .fi-fo-builder-item',
        )[focus.current]
        const target =
            item?.querySelector<HTMLElement>(
                'select, [role="radio"][aria-checked="true"]',
            ) ??
            root.current?.querySelector<HTMLElement>(
                ':scope > .fi-fo-builder-actions button',
            )
        focus.current = null
        target?.focus()
    }, [rules])

    function insert(rule: Rule, index = rules.length) {
        if (countRules(rule) > remaining) return
        focus.current = index
        change({ boolean, rules: rules.toSpliced(index, 0, rule) })
    }

    function item(rule: Rule, index: number) {
        const key = identity.keys.get(rule) ?? identity.next++
        identity.keys.set(rule, key)
        const name = `${path}.rules.${index}`
        const constraint =
            'constraint' in rule
                ? builder.constraints.find(
                      ({ name }) => name === rule.constraint,
                  )
                : undefined
        const label =
            'rules' in rule
                ? t(
                      'filament-query-builder::query-builder.form.or_groups.group.label',
                  )
                : t(
                      'filament-query-builder::query-builder.form.rules.item.label',
                      { label: constraint?.label ?? rule.constraint },
                  )
        const cloneLabel = t(
            'filament-query-builder::query-builder.actions.clone.label',
            { label },
        )
        const deleteLabel = t(
            'filament-query-builder::query-builder.actions.delete.label',
            { label },
        )
        const cloneable = countRules(rule) <= remaining

        function update(next: Rule | null, typing?: boolean) {
            if (!next || ('rules' in next && !next.rules.length)) {
                focus.current = index
                change({ boolean, rules: rules.toSpliced(index, 1) })
                return
            }
            identity.keys.set(next, key)
            change({ boolean, rules: rules.with(index, next) }, typing)
        }

        const controls = (
            <div className="fi-fo-builder-item-actions">
                {withTooltip(
                    <Button
                        variant="outlined"
                        color="gray"
                        aria-label={cloneLabel}
                        disabled={builder.disabled || !cloneable}
                        focusableWhenDisabled={!cloneable}
                        onClick={() => insert(structuredClone(rule), index + 1)}
                    >
                        <Icon
                            alias="forms::components.builder.actions.clone"
                            size="sm"
                        />
                    </Button>,
                    cloneable
                        ? cloneLabel
                        : t(
                              'filament-query-builder::query-builder.max_rules_reached_tooltip',
                              { count: builder.maxRules },
                          ),
                    { type: 'description' },
                )}
                {withTooltip(
                    <Button
                        variant="outlined"
                        color="danger"
                        aria-label={deleteLabel}
                        disabled={builder.disabled}
                        onClick={() => update(null)}
                    >
                        <Icon
                            alias="forms::components.builder.actions.delete"
                            size="sm"
                        />
                    </Button>,
                    deleteLabel,
                )}
            </div>
        )

        return (
            <Fragment key={key}>
                {index > 0 && (
                    <div
                        className="fi-fo-builder-label-between-items-ctn"
                        aria-hidden="true"
                    >
                        <span className="fi-fo-builder-label-between-items">
                            {separators[boolean]}
                        </span>
                        <span className="fi-fo-builder-label-between-items-divider-after" />
                    </div>
                )}
                <div
                    className="fi-fo-builder-item"
                    role="group"
                    aria-label={
                        'rules' in rule
                            ? t(
                                  'filament-query-builder::query-builder.form.or_groups.group.description',
                                  { operator: separators[rule.boolean] },
                              )
                            : label
                    }
                >
                    {'rules' in rule ? (
                        <RuleGroup
                            builder={builder}
                            group={rule}
                            path={name}
                            remaining={remaining}
                            depth={depth + 1}
                            actions={controls}
                            change={update}
                        />
                    ) : (
                        <>
                            {constraint ? (
                                <RuleFields
                                    rule={rule}
                                    constraint={constraint}
                                    path={name}
                                    disabled={builder.disabled}
                                    change={update}
                                />
                            ) : (
                                <span>
                                    {t(
                                        'filament-query-builder::query-builder.form.rules.item.unavailable',
                                    )}
                                </span>
                            )}
                            {controls}
                        </>
                    )}
                </div>
            </Fragment>
        )
    }

    return (
        <div className="fi-fo-builder fi-fo-builder-not-contained" ref={root}>
            {rules.length > 0 && (
                <>
                    <div className="fi-fo-rule-builder-header">
                        <SegmentedControl
                            aria-label={t(
                                'filament-query-builder::query-builder.form.rules.combine',
                            )}
                            className="fi-fo-rule-builder-boolean"
                            value={boolean}
                            disabled={builder.disabled}
                            onValueChange={(value) => {
                                if (value === 'and' || value === 'or')
                                    change({ boolean: value, rules })
                            }}
                        >
                            <SegmentedControlItem value="and">
                                {separators.and}
                            </SegmentedControlItem>
                            <SegmentedControlItem value="or">
                                {separators.or}
                            </SegmentedControlItem>
                        </SegmentedControl>
                        <span>
                            {boolean === 'and'
                                ? t(
                                      'filament-query-builder::query-builder.form.rules.match_all',
                                  )
                                : t(
                                      'filament-query-builder::query-builder.form.rules.match_any',
                                  )}
                        </span>
                        {actions}
                    </div>
                    <div className="fi-fo-builder-items">{rules.map(item)}</div>
                </>
            )}
            <div className="fi-fo-builder-actions">
                <ConstraintPicker
                    builder={builder}
                    full={remaining <= 0}
                    add={(rule) => insert(rule)}
                />
                {depth < builder.maxNestingDepth && (
                    <ConstraintPicker
                        builder={builder}
                        addsGroup
                        full={remaining <= 0}
                        add={(rule) =>
                            insert({
                                boolean: boolean === 'and' ? 'or' : 'and',
                                rules: [rule],
                            })
                        }
                    />
                )}
                {depth === 1 && (
                    <span
                        className="fi-fo-rule-builder-count"
                        aria-live="polite"
                    >
                        <bdi>
                            {t(
                                'filament-query-builder::query-builder.form.rules.count',
                                {
                                    count: builder.maxRules - remaining,
                                    max: builder.maxRules,
                                },
                            )}
                        </bdi>
                    </span>
                )}
            </div>
        </div>
    )
}

export function RuleBuilder(
    props: RuleBuilderProps & { slots: Record<string, ReactNode> },
) {
    const field = useField(props)
    const group = (field.value as Group | null) ?? { boolean: 'and', rules: [] }
    const invalid = validationMessages(field.error).length > 0
    const describedBy = [
        props.helperText && field.descriptionId,
        invalid && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <FieldWrapper
            {...props}
            group
            field={field}
            rootProps={withInputAttributes(
                props.extraAttributes,
                withInputAttributes(props.extraInputAttributes, {
                    id: field.id,
                    className: 'fi-fo-rule-builder',
                    tabIndex: -1,
                    'aria-invalid': invalid || undefined,
                    'aria-describedby': describedBy || undefined,
                }),
            )}
        >
            <RuleGroup
                builder={props}
                depth={1}
                group={group}
                path={props.name}
                remaining={props.maxRules - countRules(group)}
                change={(next, typing) => {
                    if (props.disabled) return
                    const update = typing ? field.setValue : field.commit
                    update(next.rules.length ? next : null)
                }}
            />
        </FieldWrapper>
    )
}
