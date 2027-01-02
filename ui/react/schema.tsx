import {
    createContext,
    createRef,
    type Dispatch,
    Fragment,
    type ReactNode,
    type SetStateAction,
    useContext,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react'

import type {
    ExtraAttributes,
    FormValue,
    GridPlacement,
    Localization,
    ModalSurfaceDefinition,
    PreparedProps,
    SchemaComponent,
    SchemaComponentProps,
    SchemaLayout,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue, validationMessages } from '../core/object'
import { Action } from './action'
import { ActionGroup } from './action-group'
import { Agent } from './agent'
import { Button } from './button'
import { EmbeddedSchemaContext, MethodsUrlContext } from './call-method'
import { Callout } from './callout'
import { Center } from './center'
import { Chart, ChartPlot } from './chart'
import { CheckboxField } from './checkbox'
import { CheckboxColumn } from './checkbox-column'
import { ColorColumn } from './color-column'
import { CollaborationCenter } from './collaboration-center'
import { useComponentTransport } from './component-methods'
import {
    type ComponentRenderer,
    type ComponentRendererContext,
    getComponent,
    liveProps,
    ownsPlacement,
    registerBuiltIns,
    refreshedAt,
    retryRefresh,
    visibleWhenEmbedded,
} from './components'
import { DateTimePickerField } from './date-time-picker'
import { EmptyState } from './empty-state'
import { ErrorBoundary, LoadingError } from './error-boundary'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FileUpload } from './file-upload'
import { Fieldset } from './fieldset'
import { Image } from './image'
import { MethodError } from './method-error'
import { Inbox, InboxItem } from './inbox'
import { Flex } from './flex'
import { Grid, gridStyle, LiveGridItem } from './grid'
import { RootHeadingLevel } from './heading'
import { Form, FormContext, LocalFieldContext, useFieldState } from './form'
import type { SchemaMethods } from './data'
import { FooterAction } from './footer-action'
import { FormTargets, FormTargetsContext } from './form-targets'
import { HiddenField } from './hidden'
import { Icon } from './icon'
import { IconColumn } from './icon-column'
import { ImageColumn } from './image-column'
import { withAttributes } from './input-attributes'
import { ColorEntry } from './infolists/color-entry'
import { IconEntry } from './infolists/icon-entry'
import { ImageEntry } from './infolists/image-entry'
import { KeyValueEntry } from './infolists/key-value-entry'
import { RepeatableEntry } from './infolists/repeatable-entry'
import { TextEntry } from './infolists/text-entry'
import { ModalTableSelectField } from './modal-table-select'
import { MultiFactorAuthentication } from './multi-factor-authentication'
import { OperationScopeContext } from './operation-scope'
import {
    createLazyGroups,
    LazyContent,
    LazyGroupsContext,
} from './lazy-content'
import { PanelIdContext } from './panel-id'
import { notifyPageState, subscribeToPageState } from './page-state'
import { nextRefreshSequence, poll } from './poll'
import { RadioField } from './radio'
import { CheckboxListField } from './checkbox-list'
import { ToggleButtonsField } from './toggle-buttons'
import { ColorPickerField } from './color-picker'
import { denied, subscribeToSubject } from './realtime'
import { RepeatableItem } from './repeatable-table'
import { KeyValueField, KeyValueInputField } from './key-value'
import { RepeaterField, RepeaterItem } from './repeater'
import { canCloneRichEditorValue, RichEditorField } from './rich-editor'
import { RuleBuilder } from './rule-builder'
import { SchemaIcon } from './schema-icon'
import { SchemaTabs } from './schema-tabs'
import { Presence, PresenceScope } from './presence'
import { componentProps, fieldNames, renderKeys } from './schema-values'
import { Section } from './section'
import { convertSelectValue, SelectField } from './select'
import { SelectColumn } from './select-column'
import { SimpleHeader } from './simple-header'
import { Stat } from './stat'
import { MethodTransportContext, RefreshScopeContext } from './surface-context'
import { Table, TextColumn } from './table'
import { tableControls } from './table-layout'
import { TagsInputField } from './tags-input'
import { Text } from './text'
import { convertTextInputValue, TextInputField } from './text-input'
import { TextareaField } from './textarea'
import { Timeline } from './timeline'
import { ToggleField } from './toggle'
import { TranslationProvider, useTranslations } from './translations'
import { UnorderedList } from './unordered-list'
import { canCloneFiles } from './upload-queue'
import { type SurfaceAnchor, SurfaceOwner, SurfaceTrigger } from './use-surface'
import { Wizard, WizardStep } from './wizard'

// These controls require a server-managed draft, not just local field state.
function SyncedField({ children }: { children: ReactNode }) {
    return useContext(LocalFieldContext) ? null : children
}

/** Filament's original renderers, including their value conversion and layout settings. */
export const builtInRenderers: {
    readonly [Type in keyof SchemaComponentProps]: ComponentRenderer<
        SchemaComponentProps[Type]
    >
} = {
    slot: Object.assign(
        (
            _props: SchemaComponentProps['slot'],
            { children }: ComponentRendererContext,
        ) => children,
        { layoutOnly: true },
    ),
    center: Object.assign(
        (
            props: SchemaComponentProps['center'],
            { children }: ComponentRendererContext,
        ) => <Center {...props}>{children}</Center>,
        { layoutOnly: true },
    ),
    grid: Grid,
    group: Grid,
    flex: Object.assign(
        (
            props: SchemaComponentProps['flex'],
            { schema, layout }: ComponentRendererContext,
        ) => <Flex {...props} schema={schema} layout={layout} />,
        { layoutOnly: true },
    ),
    fieldset: Object.assign(
        (
            props: SchemaComponentProps['fieldset'],
            { children }: ComponentRendererContext,
        ) => <Fieldset {...props}>{children}</Fieldset>,
        { layoutOnly: true },
    ),
    tabs: Object.assign(
        ((props, { schema, layout, slots, children }) =>
            schema.some((child) => !child.key && loading in child) ? (
                children
            ) : (
                <SchemaTabs
                    {...props}
                    schema={schema}
                    layout={layout}
                    slots={slots}
                />
            )) satisfies ComponentRenderer<SchemaComponentProps['tabs']>,
        { layoutOnly: true },
    ),
    tab: Object.assign(
        ((_props, { children }) => children) satisfies ComponentRenderer<
            SchemaComponentProps['tab']
        >,
        { layoutOnly: true },
    ),
    section: Object.assign(
        ((props, { children, key, slots }) => (
            <Section {...props} componentKey={key} slots={slots}>
                {children}
            </Section>
        )) satisfies ComponentRenderer<SchemaComponentProps['section']>,
        { layoutOnly: true },
    ),
    wizard: Object.assign(
        ((props, { schema, layout }) => (
            <Wizard {...props} schema={schema} layout={layout} />
        )) satisfies ComponentRenderer<SchemaComponentProps['wizard']>,
        { layoutOnly: true, ownsSlots: true },
    ),
    'wizard-step': Object.assign(
        ((props, { children, key, gridContainer }) => (
            <WizardStep
                {...props}
                componentKey={key}
                gridContainer={gridContainer}
            >
                {children}
            </WizardStep>
        )) satisfies ComponentRenderer<SchemaComponentProps['wizard-step']>,
        { layoutOnly: true },
    ),
    'simple-header': Object.assign(
        (
            props: SchemaComponentProps['simple-header'],
            { children }: ComponentRendererContext,
        ) => <SimpleHeader {...props}>{children}</SimpleHeader>,
        { layoutOnly: true },
    ),
    callout: Object.assign(
        ((props, { slots }) => (
            <Callout {...props} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['callout']>,
        { layoutOnly: true },
    ),
    'empty-state': Object.assign(
        ((props, { slots }) => (
            <EmptyState {...props} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['empty-state']>,
        { layoutOnly: true },
    ),
    chart: Object.assign(
        ((props, { children, slots, key }) => (
            <Chart {...props} componentKey={key} emptyState={slots.emptyState}>
                {children}
            </Chart>
        )) satisfies ComponentRenderer<SchemaComponentProps['chart']>,
        { layoutOnly: true },
    ),
    'chart-plot': (props) => <ChartPlot {...props} />,
    stat: (props: SchemaComponentProps['stat']) => <Stat {...props} />,
    text: (props: SchemaComponentProps['text']) => <Text {...props} />,
    'multi-factor-authentication': (props, { key }) => (
        <MultiFactorAuthentication {...props} component={key} />
    ),
    timeline: (props: SchemaComponentProps['timeline'], { key }) => (
        <Timeline {...props} component={key} />
    ),
    presence: (
        props: SchemaComponentProps['presence'],
        { key }: ComponentRendererContext,
    ) => <Presence {...props} componentKey={key} />,
    icon: (props: SchemaComponentProps['icon']) => <SchemaIcon {...props} />,
    image: (props: SchemaComponentProps['image']) => <Image {...props} />,
    'footer-action': Object.assign(
        (props: SchemaComponentProps['footer-action']) => (
            <FooterAction {...props} />
        ),
        { [ownsPlacement]: true },
    ),
    'text-entry': (
        props: SchemaComponentProps['text-entry'],
        { children, slots },
    ) => (
        <TextEntry {...props} slots={slots}>
            {children}
        </TextEntry>
    ),
    'icon-entry': (
        props: SchemaComponentProps['icon-entry'],
        { children, slots },
    ) => (
        <IconEntry {...props} slots={slots}>
            {children}
        </IconEntry>
    ),
    'color-entry': (
        props: SchemaComponentProps['color-entry'],
        { children, slots },
    ) => (
        <ColorEntry {...props} slots={slots}>
            {children}
        </ColorEntry>
    ),
    'image-entry': (
        props: SchemaComponentProps['image-entry'],
        { children, slots },
    ) => (
        <ImageEntry {...props} slots={slots}>
            {children}
        </ImageEntry>
    ),
    'repeatable-entry': (
        props: SchemaComponentProps['repeatable-entry'],
        { schema, layout, slots },
    ) => (
        <RepeatableEntry
            {...props}
            schema={schema}
            layout={layout}
            slots={slots}
        />
    ),
    'repeatable-item': Object.assign(
        (
            _props: SchemaComponentProps['repeatable-item'],
            { children, schema, layout }: ComponentRendererContext,
        ) => (
            <RepeatableItem
                schema={schema}
                rootHeadingLevel={layout?.rootHeadingLevel}
            >
                {children}
            </RepeatableItem>
        ),
        { hideWhenEmpty: true, scopesIds: true },
    ),
    'key-value-entry': (
        props: SchemaComponentProps['key-value-entry'],
        { children, slots },
    ) => (
        <KeyValueEntry {...props} slots={slots}>
            {children}
        </KeyValueEntry>
    ),
    table: Object.assign(
        ((
            props,
            {
                key,
                schema,
                [retryRefresh]: retry,
                [refreshedAt]: changedAt,
                [liveProps]: live,
            },
        ) => (
            <Table
                initial={props}
                live={live}
                componentKey={key}
                schema={schema}
                retry={retry}
                refreshedAt={changedAt}
            />
        )) satisfies ComponentRenderer<SchemaComponentProps['table']>,
        { ownsSlots: true, [retryRefresh]: true },
    ),
    ...tableControls,
    'table-toolbar': Object.assign(
        ((props, { schema, layout }) => (
            <Flex {...props} schema={schema} layout={layout} toolbar />
        )) satisfies ComponentRenderer<SchemaComponentProps['table-toolbar']>,
        { layoutOnly: true, hideWhenEmpty: true },
    ),
    'text-column': (props) => <TextColumn {...props} />,
    'checkbox-column': (props) => <CheckboxColumn {...props} />,
    'icon-column': (props) => <IconColumn {...props} />,
    'color-column': (props) => <ColorColumn {...props} />,
    'image-column': (props) => <ImageColumn {...props} />,
    'select-column': (props) => <SelectColumn {...props} />,
    inbox: (props, { schema, layout }) => (
        <Inbox {...props} schema={schema} layout={layout} />
    ),
    'inbox-item': (props, { children }) => (
        <InboxItem {...props}>{children}</InboxItem>
    ),
    'collaboration-center': (props, { key }) => (
        <CollaborationCenter {...props} component={key} />
    ),
    agent: (props) => <Agent {...props} />,
    'unordered-list': Object.assign(
        (
            props: SchemaComponentProps['unordered-list'],
            { schema, layout }: ComponentRendererContext,
        ) => <UnorderedList {...props} schema={schema} layout={layout} />,
        { hideWhenEmpty: true, layoutOnly: true },
    ),
    button: Object.assign(
        ((props, { key, surfaces }) => (
            <Action
                {...props}
                componentKey={key}
                surfaceKey={
                    props.surface ? surfaces?.[props.surface]?.key : undefined
                }
            />
        )) satisfies ComponentRenderer<SchemaComponentProps['button']>,
        {
            isRegistration: (props: SchemaComponentProps['button']) =>
                props.hiddenTrigger === true,
            [visibleWhenEmbedded]: (props: SchemaComponentProps['button']) =>
                !!props.url &&
                !props.postToUrl &&
                !props.surface &&
                !props.action &&
                !props.submit,
        },
    ),
    'action-group': Object.assign(
        (
            props: SchemaComponentProps['action-group'],
            { children }: ComponentRendererContext,
        ) => <ActionGroup {...props}>{children}</ActionGroup>,
        { hideWhenEmpty: true, layoutOnly: true },
    ),
    form: Object.assign(
        ((props, { schema, key, layout, surfaces }) => (
            <Form
                {...props}
                key={props.submitDirectly ? 'direct' : 'managed'}
                componentKey={key}
                schema={schema}
                layout={layout}
                surfaces={surfaces}
            />
        )) satisfies ComponentRenderer<SchemaComponentProps['form']>,
        { ownsSurfaces: true, ownsSlots: true, [ownsPlacement]: true },
    ),
    'text-input': Object.assign(
        ((props, { slots }) => (
            <TextInputField {...props} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['text-input']>,
        { convertValue: convertTextInputValue },
    ),
    'date-time-picker': (props, { key, slots }) => (
        <DateTimePickerField {...props} componentKey={key} slots={slots} />
    ),
    'date-range-picker': (props, { key, slots }) => (
        <DateTimePickerField {...props} componentKey={key} slots={slots} />
    ),
    textarea: ((props, { slots }) => (
        <TextareaField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['textarea']>,
    'tags-input': ((props, { slots }) => (
        <TagsInputField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['tags-input']>,
    'rich-editor': Object.assign(
        ((props, { key, slots }) => (
            <RichEditorField {...props} componentKey={key} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['rich-editor']>,
        { canCloneValue: canCloneRichEditorValue },
    ),
    hidden: (props) => <HiddenField {...props} />,
    checkbox: ((props, { slots }) => (
        <CheckboxField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['checkbox']>,
    toggle: ((props, { slots }) => (
        <ToggleField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['toggle']>,
    radio: ((props, { slots }) => (
        <RadioField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['radio']>,
    'checkbox-list': ((props, { key, slots }) => (
        <CheckboxListField {...props} componentKey={key} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['checkbox-list']>,
    'color-picker': ((props, { key, slots }) => (
        <ColorPickerField {...props} componentKey={key} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['color-picker']>,
    'toggle-buttons': ((props, { slots }) => (
        <ToggleButtonsField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['toggle-buttons']>,
    'file-upload': Object.assign(
        ((props, { key, slots }) => (
            <SyncedField>
                <FileUpload {...props} componentKey={key} slots={slots} />
            </SyncedField>
        )) satisfies ComponentRenderer<SchemaComponentProps['file-upload']>,
        { canCloneValue: canCloneFiles, [visibleWhenEmbedded]: () => false },
    ),
    select: Object.assign(
        ((props, { key, slots }) => (
            <SelectField {...props} componentKey={key} slots={slots} />
        )) satisfies ComponentRenderer<SchemaComponentProps['select']>,
        { convertValue: convertSelectValue },
    ),
    modalTableSelect: Object.assign(
        ((props, { key, slots }) => (
            <ModalTableSelectField
                {...props}
                componentKey={key}
                slots={slots}
            />
        )) satisfies ComponentRenderer<
            SchemaComponentProps['modalTableSelect']
        >,
        { convertValue: convertSelectValue },
    ),
    'rule-builder': (props, { slots }) => (
        <RuleBuilder {...props} slots={slots} />
    ),
    'collection-item': Object.assign(
        (
            _props: SchemaComponentProps['collection-item'],
            { children }: ComponentRendererContext,
        ) => children,
        { scopesIds: true },
    ),
    repeater: Object.assign(
        ((props, { children, schema, key, slots }) => (
            <SyncedField>
                <RepeaterField
                    {...props}
                    componentKey={key}
                    schema={schema}
                    slots={slots}
                >
                    {children}
                </RepeaterField>
            </SyncedField>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater']>,
        { preserveEmptySlots: true },
    ),
    'repeater-item': Object.assign(
        ((props, { children, schema, layout, slots }) => (
            <RepeaterItem
                {...props}
                schema={schema}
                slots={slots}
                rootHeadingLevel={layout?.rootHeadingLevel}
            >
                {children}
            </RepeaterItem>
        )) satisfies ComponentRenderer<SchemaComponentProps['repeater-item']>,
        { preserveEmptySlots: true, scopesIds: true },
    ),
    builder: Object.assign(
        ((props, { schema, key, slots }) => (
            <SyncedField>
                <RepeaterField
                    {...props}
                    builder={props}
                    componentKey={key}
                    schema={schema}
                    slots={slots}
                />
            </SyncedField>
        )) satisfies ComponentRenderer<SchemaComponentProps['builder']>,
        { preserveEmptySlots: true },
    ),
    'builder-item': Object.assign(
        ((props, { children, schema, layout, slots, key }) => (
            <RepeaterItem
                {...props}
                block={props}
                itemKey={key}
                schema={schema}
                slots={slots}
                rootHeadingLevel={layout?.rootHeadingLevel}
            >
                {children}
            </RepeaterItem>
        )) satisfies ComponentRenderer<SchemaComponentProps['builder-item']>,
        { preserveEmptySlots: true, scopesIds: true },
    ),
    'key-value': Object.assign(
        ((props, { schema, key, slots }) => (
            <SyncedField>
                <KeyValueField
                    {...props}
                    componentKey={key}
                    schema={schema}
                    slots={slots}
                />
            </SyncedField>
        )) satisfies ComponentRenderer<SchemaComponentProps['key-value']>,
        { preserveEmptySlots: true },
    ),
    'key-value-input': ((props, { slots }) => (
        <KeyValueInputField {...props} slots={slots} />
    )) satisfies ComponentRenderer<SchemaComponentProps['key-value-input']>,
}

registerBuiltIns(builtInRenderers)

const noValues: Record<string, FormValue> = {}
const noSurfaces: Record<string, ModalSurfaceDefinition> = {}

const unavailableSubject = Symbol('unavailableSubject')
export const RefuseRefreshContext = createContext<
    ((key: string) => void) | null
>(null)
const loading = Symbol('loading')
const deferred = Symbol('deferred')
// An installed entry keeps the definition it loaded from so its layout stays mounted.
const loadedFrom = Symbol('loadedFrom')
// A component shown by page state keeps the hidden definition it replaced, which its refreshes follow.
const shownFrom = Symbol('shownFrom')
// Page state hid the component after it rendered. It renders nothing but keeps following the state.
const hiddenByPageState = Symbol('hiddenByPageState')
type Node = Exclude<SchemaComponent, { hidden: true }> & {
    [unavailableSubject]?: true
    [retryRefresh]?: () => Promise<void>
    [refreshedAt]?: number
    [loading]?: (context?: ComponentRendererContext) => ReactNode
    [loadedFrom]?: Node
    [shownFrom]?: SchemaComponent
    [hiddenByPageState]?: true
    /** Renders a loaded deferred entry in the layout it loaded in, so its slots and children stay mounted. */
    [deferred]?: (
        context: ComponentRendererContext,
        props: unknown,
        output: ReactNode,
    ) => ReactNode
}

// A refresh the page state hid keeps following it, so it can show again. Any other hidden result is unavailable.
function refreshedView(
    node: SchemaComponent | null,
    component: string,
    at: number,
): Node | null {
    if (node?.key !== component) return null
    if (!node.hidden) return { ...node, [refreshedAt]: at }
    return node.pageState
        ? {
              type: node.type,
              key: component,
              props: {},
              pageState: node.pageState,
              [hiddenByPageState]: true,
          }
        : null
}

interface SubjectView {
    node: Node | null
    definition?: SchemaComponent
    sequence: number
}

function markStale(
    setViews: Dispatch<SetStateAction<Map<string, SubjectView>>>,
    component: string,
    definition: SchemaComponent,
    retry: () => Promise<void>,
    sequence: number,
) {
    setViews((views) => {
        const view = views.get(component)
        if (view && (view.sequence > sequence || !view.node)) return views
        const node = view?.definition === definition ? view.node : definition
        if (!node || node.hidden || node.lazyLoaded) return views
        return new Map(views).set(component, {
            definition,
            // A notice is not a new snapshot. Keep newer child reads and pending denials.
            sequence: view?.definition === definition ? view.sequence : 0,
            node: { ...node, [retryRefresh]: retry },
        })
    })
}

// A grouped read returns a nested member beside the parent that resends it deferred.
function withNestedResults(
    node: Node,
    results: Map<string, SchemaComponent>,
): Node {
    if (!node.schema) return node
    let changed = false
    const schema = node.schema.map((child) => {
        if (child.hidden) return child
        const result =
            child.key && child.lazyLoaded ? results.get(child.key) : undefined
        const next =
            result && !result.hidden && result.type === child.type
                ? withNestedResults(
                      { ...result, [loadedFrom]: child as Node },
                      results,
                  )
                : withNestedResults(child, results)
        if (next !== child) changed = true
        return next
    })
    return changed ? { ...node, schema } : node
}

export function RefreshNotice({ retry }: { retry: () => Promise<void> }) {
    const t = useTranslations()
    return (
        <div className="fi-sc-refresh-notice">
            <p role="status">
                <Icon alias="schemas::refresh-notice" size="sm" />
                {t('filament-schemas::refresh.outdated')}
            </p>
            <Button
                type="button"
                color="gray"
                variant="outlined"
                size="sm"
                onClick={retry}
            >
                {t('filament-schemas::refresh.retry')}
            </Button>
        </div>
    )
}

const IdScope = createContext(new Map<string, string>())
const RefreshAnchorsContext = createContext(new Map<string, Set<HTMLElement>>())
const targets = [
    'extraAttributes',
    'extraFieldWrapperAttributes',
    'extraInputAttributes',
    'extraEntryWrapperAttributes',
    'extraDropdownAttributes',
    'extraPanelAttributes',
] as const

export function ItemIds({
    schema,
    children,
}: {
    schema?: SchemaComponent[]
    children: ReactNode
}) {
    const parent = useContext(IdScope)
    const panel = useContext(PanelIdContext)
    const suffix = useId()
    const ids = useMemo(() => {
        const local = new Map(parent)
        function collect(nodes: SchemaComponent[]) {
            for (const node of nodes) {
                if (node.hidden || getComponent(node.type, panel)?.scopesIds)
                    continue
                const props = node.props as Partial<
                    Record<(typeof targets)[number], ExtraAttributes>
                >
                for (const target of targets) {
                    const id = props[target]?.id
                    if (typeof id === 'string' && id)
                        local.set(id, `${id}-${suffix}`)
                }
                if (node.schema) collect(node.schema)
            }
        }
        if (schema) collect(schema)
        return local
    }, [schema, parent, suffix, panel])

    return <IdScope.Provider value={ids}>{children}</IdScope.Provider>
}

/** Resolves a child's expressions and repeated IDs in its layout's scope. */
export function useSchemaProps() {
    const ids = useContext(IdScope)
    const values = useFieldState()?.shownValues ?? noValues
    return <Child extends PreparedProps<object>>(child: Child) =>
        scopeIds(
            child.expressions ? componentProps(child, values) : child.props,
            ids,
        ) as Child['props']
}

function scopeIds(props: object, ids: Map<string, string>) {
    if (!ids.size) return props

    const scoped = { ...props } as Partial<
        Record<(typeof targets)[number], ExtraAttributes>
    >
    for (const target of targets) {
        const attributes = scoped[target]
        if (!attributes) continue
        const local = { ...attributes }
        for (const name of [
            'id',
            'for',
            'aria-describedby',
            'aria-labelledby',
            'aria-controls',
            'aria-details',
            'aria-errormessage',
            'aria-owns',
            'aria-flowto',
            'aria-activedescendant',
        ]) {
            const value = attributes[name]
            if (typeof value === 'string')
                local[name] = value.replace(/\S+/g, (id) => ids.get(id) ?? id)
        }
        scoped[target] = local
    }
    return scoped
}

// Only mark the new body and slot arrays we pass to layout renderers. A nested
// `Schema` can then skip the scan without caching any application-owned schema.
const separatedLayouts = new WeakMap<
    SchemaComponent[],
    Map<Node, SurfaceAnchor>
>()

// A registration must survive its last visible sibling leaving a menu, list or
// disclosure. Keep it in the nearest state scope, outside the layout it opens from.
function separateRegistrations(schema: SchemaComponent[], panel?: string) {
    const inherited = separatedLayouts.get(schema)
    const anchors = inherited ?? new Map<Node, SurfaceAnchor>()
    const registrations: {
        node: Node
        parents: Node[]
        render?: ComponentRenderer<unknown>
        anchor?: SurfaceAnchor
    }[] = []
    const parents: Node[] = []
    function separate(nodes: SchemaComponent[]): SchemaComponent[] {
        let remaining: SchemaComponent[] | undefined
        for (const [index, node] of nodes.entries()) {
            if (node.hidden) continue
            const render = getComponent(node.type, panel)
            if (render?.isRegistration?.(node.props)) {
                registrations.push({ node, parents: [...parents], render })
                remaining ??= nodes.slice()
                remaining[index] = {
                    type: node.type,
                    key: node.key,
                    hidden: true,
                    props: {},
                }
            } else if (render?.isRegistration && node.key && node.surfaces) {
                const anchor: SurfaceAnchor = createRef()
                anchors.set(node, anchor)
                registrations.push({ node, parents: [...parents], anchor })
            } else if (render?.layoutOnly && node.schema) {
                parents.push(node)
                const children = separate(node.schema)
                parents.pop()
                if (children === node.schema) continue
                remaining ??= nodes.slice()
                remaining[index] = { ...node, schema: children }
            }
        }
        return remaining ?? nodes
    }
    const visible = inherited ? schema : separate(schema)
    return { visible, registrations, anchors }
}

export function useActionLayout(schema: SchemaComponent[]) {
    const panel = useContext(PanelIdContext)
    const { visible, registrations, anchors } = separateRegistrations(
        schema,
        panel,
    )
    const actions = visible.slice()
    separatedLayouts.set(actions, anchors)
    return { actions, owners: <Registrations registrations={registrations} /> }
}

function prepareSchema(schema: SchemaComponent[], panel?: string) {
    const { visible, registrations, anchors } = separateRegistrations(
        schema,
        panel,
    )
    const keys = renderKeys(visible)
    const items = visible.map((component, index) => {
        const body: SchemaComponent[] = []
        const slots: { name: string; schema: [Node] }[] = []
        if (!component.hidden) {
            const render = getComponent(component.type, panel)
            for (const child of component.schema ?? []) {
                if (child.type !== 'slot' || render?.ownsSlots) body.push(child)
                else if (!child.hidden && typeof child.props.slot === 'string')
                    slots.push({ name: child.props.slot, schema: [child] })
            }
            if (render?.layoutOnly) {
                separatedLayouts.set(body, anchors)
                for (const slot of slots)
                    separatedLayouts.set(slot.schema, anchors)
            }
        }
        return {
            component,
            key: keys[index],
            body,
            slots,
            anchor: component.hidden ? undefined : anchors.get(component),
        }
    })
    return { items, registrations }
}

/** Applies the same visibility rules to raw schema rows and ordinary components. */
export function useSchemaVisibility() {
    const values = useFieldState()?.shownValues ?? noValues
    const embedded = useContext(EmbeddedSchemaContext)
    const panel = useContext(PanelIdContext)

    return function isVisible(node: SchemaComponent): node is Node {
        if (
            node.hidden ||
            (node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)
        )
            return false
        if (hiddenByPageState in node) return false
        if (unavailableSubject in node || node.lazyLoaded) return true
        const render = getComponent(node.type, panel)
        if (
            embedded &&
            render?.[visibleWhenEmbedded] &&
            !render[visibleWhenEmbedded](componentProps(node, values))
        )
            return false
        if (!render?.hideWhenEmpty) return true
        return (
            node.schema?.some(
                (child) => child.type !== 'slot' && isVisible(child),
            ) ?? false
        )
    }
}

interface SchemaProps {
    localization?: Localization
    schema: SchemaComponent[]
    /** The server-provided URL for reads outside a Filament page. */
    methodsUrl?: string
    /**
     * Answers the component reads of a schema built in the browser, such as
     * {@link dataMethods}, instead of a server-defined `methodsUrl`.
     */
    methods?: SchemaMethods
    /** The form's submit action shares the footer's layout. */
    children?: ReactNode
    layout?: SchemaLayout
    list?: 'ul' | 'ol'
    className?: string
    /** A component's `extraAttributes`, for the schema's root element. */
    attributes?: ExtraAttributes
    /** Render directly into a parent that owns the layout, such as a table body. */
    unwrapped?: boolean
    /** Mark each child that grows in a flex layout with `fi-growable`. */
    growable?: boolean
}

/** Renders a schema, evaluating expressions against the surrounding form's shown values. */
export function Schema(props: SchemaProps) {
    const targets = useContext(FormTargetsContext)
    const scope = useContext(RefreshScopeContext)
    const form = useContext(FormContext)
    if (props.localization) {
        const { localization, ...schema } = props
        return (
            <TranslationProvider {...localization}>
                <Schema
                    {...schema}
                    attributes={{
                        lang: localization.locale.replaceAll('_', '-'),
                        dir: localization.direction,
                        ...schema.attributes,
                    }}
                />
            </TranslationProvider>
        )
    }
    if (props.methodsUrl !== undefined) {
        return <EmbeddedSchema key={props.methodsUrl} {...props} />
    }
    if (props.methods) {
        return <BrowserSchema {...props} methods={props.methods} />
    }
    if (targets)
        return scope === (form?.componentKey ?? '') ? (
            <SchemaContent {...props} />
        ) : (
            <PageSchema {...props} />
        )
    return (
        <FormTargets schema={props.schema}>
            <PresenceScope>
                <PageSchema {...props} />
            </PresenceScope>
        </FormTargets>
    )
}

function BrowserSchema({
    methods,
    ...props
}: SchemaProps & { methods: SchemaMethods }) {
    const instance = useId()

    return (
        <EmbeddedSchemaContext.Provider value={instance}>
            <MethodsUrlContext.Provider value={null}>
                <MethodTransportContext.Provider value={methods}>
                    <FormContext.Provider value={null}>
                        <FormTargets schema={props.schema}>
                            <ItemIds schema={props.schema}>
                                <BrowserMethodsContext.Provider value>
                                    <LazyGroupsContext.Provider value={null}>
                                        <PageSchema {...props} />
                                    </LazyGroupsContext.Provider>
                                </BrowserMethodsContext.Provider>
                            </ItemIds>
                        </FormTargets>
                    </FormContext.Provider>
                </MethodTransportContext.Provider>
            </MethodsUrlContext.Provider>
        </EmbeddedSchemaContext.Provider>
    )
}

// Nested schemas, such as a form's, resolve lazy nodes through the browser's methods too.
const BrowserMethodsContext = createContext(false)

function EmbeddedSchema({ methodsUrl, ...props }: SchemaProps) {
    const instance = useId()
    if (
        !methodsUrl ||
        !/^\/(?![\\/])/.test(methodsUrl) ||
        /[\r\n\t]/.test(methodsUrl)
    ) {
        throw new Error('An embedded schema needs a same-origin method path.')
    }

    return (
        <EmbeddedSchemaContext.Provider value={instance}>
            <MethodsUrlContext.Provider value={methodsUrl}>
                <MethodTransportContext.Provider value={null}>
                    <FormContext.Provider value={null}>
                        <LazyGroupsContext.Provider value={null}>
                            <FormTargets schema={props.schema}>
                                <ItemIds schema={props.schema}>
                                    <PageSchema {...props} />
                                </ItemIds>
                            </FormTargets>
                        </LazyGroupsContext.Provider>
                    </FormContext.Provider>
                </MethodTransportContext.Provider>
            </MethodsUrlContext.Provider>
        </EmbeddedSchemaContext.Provider>
    )
}

// An empty list may disappear from the layout, but still needs its first update.
function PageSchema(props: SchemaProps) {
    const url = useContext(MethodsUrlContext)
    const browser = useContext(BrowserMethodsContext)
    const panel = useContext(PanelIdContext)
    const form = useContext(FormContext)
    const values = form?.shownValues ?? noValues
    const [anchors] = useState(() => new Map<string, Set<HTMLElement>>())
    const [views, setViews] = useState(() => new Map<string, SubjectView>())
    // A form, page or dialog shares its groups between its schemas. Embeds keep their own.
    const sharedLazyGroups = useContext(LazyGroupsContext)
    const [schemaLazyGroups] = useState(createLazyGroups)
    const lazyGroups = form?.lazyGroups ?? sharedLazyGroups ?? schemaLazyGroups
    const [page, setPage] = useState(props.schema)
    if (page !== props.schema) {
        setPage(props.schema)
        // Partial renders and lazy form loads keep unaffected definitions by reference.
        const retained = new Map<string, SubjectView>()
        function retain(node: SchemaComponent) {
            if (node.hidden && !node.pageState) return
            const view = node.key ? views.get(node.key) : undefined
            if (node.key && view?.definition === node) {
                retained.set(node.key, view)
                view.node?.schema?.forEach(retain)
            } else if (!node.hidden) node.schema?.forEach(retain)
        }
        if (views.size) props.schema.forEach(retain)
        setViews(retained)
    }
    if (!url && !browser) return <SchemaContent {...props} />

    const subscriptions: ReactNode[] = []
    function resolve(
        nodes: SchemaComponent[],
        parentSequence = 0,
    ): SchemaComponent[] {
        let resolved: SchemaComponent[] | undefined
        for (const [index, node] of nodes.entries()) {
            if (node.hidden) {
                // A hidden component that follows page state may be shown again by it.
                const view =
                    node.key && node.pageState && url
                        ? views.get(node.key)
                        : undefined
                if (
                    view?.node &&
                    view.definition === node &&
                    !(hiddenByPageState in view.node)
                ) {
                    resolved ??= nodes.slice()
                    resolved[index] = resolve(
                        [{ ...view.node, [shownFrom]: node } as Node],
                        Math.max(parentSequence, view.sequence),
                    )[0]
                } else if (node.key && node.pageState && url)
                    subscriptions.push(
                        <PageStateSubscription
                            key={`${node.key}:pageState`}
                            definition={node}
                            component={node.key}
                            paths={node.pageState}
                            hidden
                            setViews={setViews}
                        />,
                    )
                continue
            }
            if (node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)
                continue
            let current: Node = node
            let sequence = parentSequence
            const definition = (node as Node)[shownFrom] ?? node
            if (node.key) {
                const snapshot = views.get(node.key)
                const view =
                    snapshot &&
                    (snapshot.node === null ||
                        snapshot.definition === definition) &&
                    (snapshot.sequence > parentSequence ||
                        snapshot.node?.[retryRefresh])
                        ? snapshot
                        : undefined
                if (view?.node === null) {
                    current = {
                        type: node.type,
                        key: node.key,
                        props: {},
                        // It keeps following page state, which may show it again.
                        ...(node.pageState && { pageState: node.pageState }),
                        [unavailableSubject]: true,
                    }
                } else if (view) {
                    current = view.node
                    sequence = Math.max(parentSequence, view.sequence)
                }
                const origin = (node as Node)[loadedFrom] ?? node
                const entry =
                    origin.lazyLoaded && 'entry' in origin.lazyLoaded
                        ? origin.lazyLoaded.entry
                        : undefined
                // A loaded entry keeps its wrapper, so its slots and children stay mounted.
                if (
                    current.lazyLoaded ||
                    (entry && !(unavailableSubject in current))
                ) {
                    const component = node.key
                    const lazyLoaded = current.lazyLoaded ?? origin.lazyLoaded!
                    const loaded = !current.lazyLoaded
                    const placeholder = (
                        context?: ComponentRendererContext,
                        props?: unknown,
                        output?: ReactNode,
                    ) => (
                        <LazyContent
                            slots={context?.slots}
                            body={context?.children}
                            loadedProps={props}
                            component={component}
                            definition={origin}
                            loading={lazyLoaded}
                            loaded={loaded}
                            groups={lazyGroups}
                            replace={(loadedNode, sequence, results) => {
                                const result =
                                    loadedNode && results
                                        ? withNestedResults(loadedNode, results)
                                        : loadedNode
                                // Read-only snapshots retain the lazy definition for isolated polls.
                                if (
                                    form &&
                                    result &&
                                    node.lazyLoaded?.target === 'schema' &&
                                    node.lazyLoaded.fields?.length
                                ) {
                                    form.installSchemaNode(result, node)
                                    return
                                }
                                // The form owns an entry's editable children, so their own loads and validation find them.
                                if (
                                    form &&
                                    result &&
                                    entry &&
                                    fieldNames([result]).size &&
                                    form.installSchemaNode(
                                        {
                                            ...result,
                                            [loadedFrom]: node as Node,
                                        } as Node,
                                        node,
                                    )
                                )
                                    return
                                setViews((views) => {
                                    if (
                                        (views.get(component)?.sequence ?? 0) >
                                        sequence
                                    )
                                        return views
                                    return new Map(views).set(component, {
                                        node: result,
                                        definition: node,
                                        sequence,
                                    })
                                })
                            }}
                        >
                            {output}
                        </LazyContent>
                    )
                    if (current.lazyLoaded?.target === 'schema') {
                        // Custom layouts can render the raw schema instead of `children`.
                        const child: Node = {
                            type: 'lazy-loading',
                            props: {},
                            [loading]: placeholder,
                        }
                        current = {
                            ...current,
                            schema: [...(current.schema ?? []), child],
                        }
                    } else if (loaded)
                        current = { ...current, [deferred]: placeholder }
                    else current = { ...current, [loading]: placeholder }
                }
                const interval = current.pollingInterval
                const visible = () => {
                    let anchor: HTMLElement | undefined
                    for (const candidate of anchors.get(node.key!) ?? []) {
                        if (!candidate.isConnected) continue
                        if (
                            !anchor ||
                            anchor.parentElement?.contains(
                                candidate.parentElement,
                            )
                        )
                            anchor = candidate
                    }
                    if (!anchor) return false
                    for (
                        let parent = anchor.parentElement;
                        parent;
                        parent = parent.parentElement
                    ) {
                        const style = getComputedStyle(parent)
                        if (
                            parent.hidden ||
                            style.display === 'none' ||
                            style.visibility === 'hidden'
                        )
                            return false
                    }
                    return true
                }
                if (current.realtime) {
                    subscriptions.push(
                        <SubjectSubscription
                            key={node.key}
                            page={page}
                            definition={definition}
                            component={node.key}
                            channel={current.realtime.channel}
                            scope={current.realtime.scope}
                            available={view?.node !== null}
                            interval={interval}
                            visible={visible}
                            setViews={setViews}
                        />,
                    )
                } else if (interval) {
                    subscriptions.push(
                        <PollingSubscription
                            key={node.key}
                            page={page}
                            definition={definition}
                            component={node.key}
                            interval={interval}
                            visible={visible}
                            setViews={setViews}
                        />,
                    )
                }
                if (current.pageState?.length && url) {
                    subscriptions.push(
                        <PageStateSubscription
                            key={`${node.key}:pageState`}
                            definition={definition}
                            component={node.key}
                            paths={current.pageState}
                            hidden={hiddenByPageState in current}
                            setViews={setViews}
                        />,
                    )
                }
            }
            if (
                current.schema &&
                !getComponent(current.type, panel)?.ownsSurfaces
            ) {
                const children = resolve(current.schema, sequence)
                if (children !== current.schema)
                    current = { ...current, schema: children }
            }
            if (current === node) continue
            resolved ??= nodes.slice()
            resolved[index] = current
        }
        return resolved ?? nodes
    }
    const schema = resolve(props.schema)
    function refuseRefresh(component: string) {
        const sequence = nextRefreshSequence()
        setViews((views) =>
            new Map(views).set(component, { node: null, sequence }),
        )
    }
    return (
        <RefreshScopeContext.Provider value={form?.componentKey ?? ''}>
            <RefreshAnchorsContext.Provider value={anchors}>
                {subscriptions}
                <RefuseRefreshContext.Provider value={refuseRefresh}>
                    <SchemaContent {...props} schema={schema} />
                </RefuseRefreshContext.Provider>
            </RefreshAnchorsContext.Provider>
        </RefreshScopeContext.Provider>
    )
}

function refreshAnchor(
    node: SchemaComponent,
    anchors: Map<string, Set<HTMLElement>>,
    values: Record<string, FormValue>,
    panel?: string,
) {
    const keys: string[] = []
    function visit(node: SchemaComponent) {
        if (
            node.hidden ||
            (node.hiddenWhen && evaluate(node.hiddenWhen, values) === true)
        )
            return
        if (node.key && (node.pollingInterval || node.realtime))
            keys.push(node.key)
        if (!getComponent(node.type, panel)?.ownsSurfaces)
            node.schema?.forEach(visit)
    }
    visit(node)
    if (!keys.length) return null
    return (
        <span
            hidden
            ref={(element) => {
                if (!element) return
                for (const key of keys) {
                    const markers = anchors.get(key) ?? new Set<HTMLElement>()
                    markers.add(element)
                    anchors.set(key, markers)
                }
                return () => {
                    for (const key of keys) {
                        const markers = anchors.get(key)
                        markers?.delete(element)
                        if (!markers?.size) anchors.delete(key)
                    }
                }
            }}
        />
    )
}

// Both Vite and esbuild replace `process.env.NODE_ENV` without requiring Node types.
declare const process: { env: { NODE_ENV: string } }

const reportedTypes = new Set<string>()

function reportUnknownType(type: string) {
    if (process.env.NODE_ENV === 'production' || reportedTypes.has(type)) return
    reportedTypes.add(type)
    console.error(
        `Filament has no component for the schema type \`${type}\`. Register it with \`registerComponents()\`.`,
    )
}

// Renderers run while their schema renders, so only catching here keeps a throw to its own item.
function reportRenderError(error: unknown) {
    if (process.env.NODE_ENV !== 'production') console.error(error)
}

function SchemaContent({
    schema,
    children,
    layout,
    list,
    className,
    attributes,
    unwrapped,
    growable,
}: SchemaProps) {
    const t = useTranslations()
    const form = useFieldState()
    const values = form?.shownValues ?? noValues
    const isVisible = useSchemaVisibility()
    const resolveProps = useSchemaProps()
    const panel = useContext(PanelIdContext)
    const anchors = useContext(RefreshAnchorsContext)
    const inheritedLevel = useContext(RootHeadingLevel)
    const Root = list ?? 'div'
    const Item = list ? 'li' : 'div'

    const { items, registrations } = useMemo(
        () => prepareSchema(schema, panel),
        [schema, panel],
    )
    const actionsOnly =
        !layout?.columns &&
        items.every(({ component }) =>
            ['button', 'action-group', 'footer-action'].includes(
                component.type,
            ),
        )
    const submitFirst = actionsOnly && layout?.alignment
    const extra = children && <Item className="fi-sc-item">{children}</Item>
    const rendered = items.map(
        ({ component, key, body, slots: namedSlots, anchor }) => {
            const render: ComponentRenderer<unknown> | undefined =
                loading in component
                    ? (_props, context) =>
                          (component as Node)[loading]!(context)
                    : getComponent(component.type, panel)

            // An omitted empty body still needs a visible ancestor from which to start polling.
            const marker = refreshAnchor(component, anchors, values, panel)

            if (!isVisible(component) || (list && component.type === 'slot'))
                return marker && <Fragment key={key}>{marker}</Fragment>

            const wrap = (content: ReactNode) => {
                if (unwrapped) {
                    return (
                        <Fragment key={key}>
                            {marker}
                            {content}
                        </Fragment>
                    )
                }

                const group =
                    form &&
                    render?.layoutOnly &&
                    component.key?.startsWith(`${form.componentKey}.`)
                        ? component.key.slice(form.componentKey.length + 1)
                        : undefined
                const errors =
                    form && group && !Object.hasOwn(values, group)
                        ? validationMessages(ownValue(form.errors, group))
                        : []

                const cell = (placement: GridPlacement, state = values) => (
                    <Item
                        key={key}
                        className={[
                            'fi-sc-item',
                            placement.gridContainer && 'fi-grid-ctn',
                            growable &&
                                (component.growWhen
                                    ? evaluate(component.growWhen, values) ===
                                      true
                                    : component.grow !== false) &&
                                'fi-growable',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        data-fi-lazy-owner={component.lazyLoaded && ''}
                        style={
                            growable ? undefined : gridStyle(placement, state)
                        }
                    >
                        {marker}
                        {content}
                        {errors.map((message, index) => (
                            <p
                                key={index}
                                className="fi-fo-field-wrp-error-message"
                                data-fi-error-for={group}
                            >
                                {message}
                            </p>
                        ))}
                    </Item>
                )

                return render?.[ownsPlacement] ? (
                    <LiveGridItem key={key} initial={component}>
                        {cell}
                    </LiveGridItem>
                ) : (
                    cell(component)
                )
            }

            if (unavailableSubject in component)
                return wrap(
                    <p role="status">
                        {t('filament-schemas::refresh.unavailable')}
                    </p>,
                )

            // The server may send a `type` that nothing registered, such as after a deploy.
            if (!render) {
                reportUnknownType(component.type)
                return wrap(<LoadingError />)
            }

            const slots: Record<string, ReactNode> = Object.create(null)
            for (const { name, schema } of namedSlots) {
                const [child] = schema
                if (isVisible(child) && child.schema?.some(isVisible)) {
                    slots[name] = <Schema schema={schema} />
                } else if (render.preserveEmptySlots) {
                    slots[name] = null
                }
            }

            const retry = (component as Node)[retryRefresh]
            const context: ComponentRendererContext = {
                [retryRefresh]: retry,
                [refreshedAt]: (component as Node)[refreshedAt],
                [liveProps]: component.expressions,
                children: (render.hideWhenEmpty || body.some(isVisible)) && (
                    <Schema schema={body} layout={component.schemaLayout} />
                ),
                schema: body,
                key: component.key ?? '',
                layout: component.schemaLayout,
                gridContainer: component.gridContainer,
                slots,
                surfaces: component.surfaces,
            }
            let content: ReactNode
            try {
                const scopedProps = resolveProps(component)
                const output = render(scopedProps, context)
                const keep = (component as Node)[deferred]
                content = keep ? keep(context, scopedProps, output) : output
            } catch (error) {
                reportRenderError(error)
                return wrap(<LoadingError />)
            }

            if (list && (content == null || typeof content === 'boolean')) {
                return null
            }

            const owned = anchor ? (
                <SurfaceTrigger componentKey={component.key!} anchor={anchor}>
                    {content}
                </SurfaceTrigger>
            ) : render.ownsSurfaces ? (
                content
            ) : (
                <SurfaceOwner
                    key={key}
                    componentKey={component.key ?? ''}
                    definitions={component.surfaces ?? noSurfaces}
                >
                    {content}
                </SurfaceOwner>
            )
            const scoped = render.scopesIds ? (
                <ItemIds schema={component.schema}>{owned}</ItemIds>
            ) : (
                owned
            )
            return wrap(
                <ErrorBoundary fallback={<LoadingError />} resetKey={component}>
                    {retry && !render[retryRefresh] && (
                        <RefreshNotice retry={retry} />
                    )}
                    {scoped}
                </ErrorBoundary>,
            )
        },
    )

    return (
        <>
            {registrations.length > 0 && (
                <Registrations registrations={registrations} />
            )}
            <RootHeadingLevel.Provider
                value={layout?.rootHeadingLevel ?? inheritedLevel}
            >
                {unwrapped ? (
                    <>
                        {rendered}
                        {children}
                    </>
                ) : (
                    (children || rendered.some(Boolean)) && (
                        <Root
                            {...withAttributes(attributes, {
                                className: [
                                    'fi-sc',
                                    actionsOnly && 'fi-ac',
                                    className,
                                ]
                                    .filter(Boolean)
                                    .join(' '),
                                'data-gap': layout?.gap,
                                'data-alignment': layout?.alignment,
                                'data-columns': layout?.columns && '',
                                style:
                                    layout?.columns &&
                                    gridStyle(layout, values),
                            })}
                        >
                            {submitFirst && extra}
                            {rendered}
                            {!submitFirst && extra}
                        </Root>
                    )
                )}
            </RootHeadingLevel.Provider>
        </>
    )
}

function Registrations({
    registrations,
}: Pick<ReturnType<typeof separateRegistrations>, 'registrations'>) {
    const scope = useContext(OperationScopeContext)
    const values = useFieldState()?.shownValues ?? noValues
    const isVisible = useSchemaVisibility()
    const resolveProps = useSchemaProps()
    return registrations.map(({ node, parents, render, anchor }) => {
        if (
            !isVisible(node) ||
            parents.some(
                (parent) =>
                    parent.hiddenWhen &&
                    evaluate(parent.hiddenWhen, values) === true,
            )
        )
            return null
        const disabled =
            scope.disabled ||
            parents.some((parent) =>
                parent.expressions?.disabled
                    ? evaluate(parent.expressions.disabled, values) === true
                    : 'disabled' in parent.props &&
                      parent.props.disabled === true,
            )
        let output: ReactNode
        try {
            output = render?.(resolveProps(node), {
                children: null,
                schema: [],
                key: node.key ?? '',
                slots: {},
                surfaces: node.surfaces,
            })
        } catch (error) {
            reportRenderError(error)
            return null
        }
        return (
            <OperationScopeContext.Provider
                key={node.key}
                value={disabled ? { ...scope, disabled } : scope}
            >
                <SurfaceOwner
                    componentKey={node.key ?? ''}
                    definitions={node.surfaces ?? noSurfaces}
                    anchor={anchor}
                >
                    <ErrorBoundary fallback={null} resetKey={node}>
                        {output}
                    </ErrorBoundary>
                </SurfaceOwner>
            </OperationScopeContext.Provider>
        )
    })
}

function SubjectSubscription({
    page,
    definition,
    component,
    channel,
    scope,
    available,
    interval,
    visible,
    setViews,
}: {
    page: SchemaComponent[]
    definition: SchemaComponent
    component: string
    channel: string
    scope: string
    available: boolean
    interval?: number
    visible: () => boolean
    setViews: Dispatch<SetStateAction<Map<string, SubjectView>>>
}) {
    const url = useContext(MethodsUrlContext)
    const method = useComponentTransport(
        component,
        !definition.hidden && !!definition.lazyLoaded,
    )
    const latest = useRef({ method, visible })
    latest.current = { method, visible }
    // Only rejoin if a newer snapshot kept this component available despite a refusal.
    const [refusal, setRefusal] = useState(0)

    useEffect(
        () => () => {
            setViews((views) => {
                const view = views.get(component)
                if (
                    view?.definition !== definition ||
                    view.node?.realtime?.scope !== scope
                )
                    return views
                const next = new Map(views)
                next.delete(component)
                return next
            })
        },
        [component, definition, scope, setViews],
    )

    useEffect(() => {
        if (!available) return
        return subscribeToSubject(
            url,
            component,
            { channel, scope },
            (node, sequence, changedAt) =>
                setViews((views) => {
                    if ((views.get(component)?.sequence ?? 0) > sequence)
                        return views
                    return new Map(views).set(component, {
                        node: refreshedView(node, component, changedAt),
                        sequence,
                        definition,
                    })
                }),
            setRefusal,
            (retry, sequence) =>
                markStale(setViews, component, definition, retry, sequence),
            !definition.hidden && !!definition.lazyLoaded,
            interval
                ? {
                      interval,
                      visible: () => latest.current.visible(),
                      read: (signal) =>
                          latest.current.method.call<SchemaComponent>(
                              'filament:refresh',
                              {},
                              signal,
                          ),
                  }
                : undefined,
            () => latest.current.visible(),
        )
    }, [
        page,
        definition,
        component,
        channel,
        scope,
        url,
        available,
        refusal,
        interval,
        setViews,
    ])
    return null
}

// Reads the component again when the page state it follows changes, such as applied filters.
function PageStateSubscription({
    definition,
    component,
    paths,
    hidden = false,
    setViews,
}: {
    definition: SchemaComponent
    component: string
    paths: string[]
    hidden?: boolean
    setViews: Dispatch<SetStateAction<Map<string, SubjectView>>>
}) {
    const url = useContext(MethodsUrlContext)!
    const errorNotifications = useContext(ErrorNotificationsContext)
    const method = useComponentTransport(
        component,
        !definition.hidden && !!definition.lazyLoaded,
    )
    const latest = useRef({ method, paths, hidden, errorNotifications })
    latest.current = { method, paths, hidden, errorNotifications }

    useEffect(() => {
        let controller: AbortController | undefined
        const unsubscribe = subscribeToPageState(url, async (changed) => {
            if (!latest.current.paths.some((path) => changed.has(path))) return
            controller?.abort()
            const current = (controller = new AbortController())
            const sequence = nextRefreshSequence()
            const started = performance.now()
            let node: SchemaComponent | null
            try {
                node = await latest.current.method.call<SchemaComponent>(
                    'filament:refresh',
                    {},
                    current.signal,
                )
            } catch (error) {
                if (current.signal.aborted) return
                if (!denied(error)) {
                    // Nothing shows a retry for a hidden component, so say the update failed.
                    if (latest.current.hidden)
                        notifyRequestFailure(
                            latest.current.errorNotifications,
                            error instanceof MethodError
                                ? error.status
                                : undefined,
                        )
                    else
                        markStale(
                            setViews,
                            component,
                            definition,
                            async () => notifyPageState(url, changed),
                            sequence,
                        )
                    return
                }
                node = null
            }
            if (current.signal.aborted) return
            const refreshed = refreshedView(node, component, started)
            setViews((views) => {
                if ((views.get(component)?.sequence ?? 0) > sequence)
                    return views
                return new Map(views).set(component, {
                    node: refreshed,
                    definition,
                    sequence,
                })
            })
        })
        return () => {
            unsubscribe()
            controller?.abort()
        }
    }, [url, definition, component, setViews])
    return null
}

function PollingSubscription({
    page,
    definition,
    component,
    interval,
    visible,
    setViews,
}: {
    page: SchemaComponent[]
    definition: SchemaComponent
    component: string
    interval: number
    visible: () => boolean
    setViews: Dispatch<SetStateAction<Map<string, SubjectView>>>
}) {
    const method = useComponentTransport(
        component,
        !definition.hidden && !!definition.lazyLoaded,
    )
    const form = useContext(FormContext)
    const latest = useRef({ method, form, visible })
    latest.current = { method, form, visible }

    useEffect(() => {
        const controller = new AbortController()
        async function refresh() {
            const sent = latest.current.form?.currentValues()
            const sequence = nextRefreshSequence()
            const started = performance.now()
            let node: SchemaComponent | null
            try {
                node = await latest.current.method.call<SchemaComponent>(
                    'filament:refresh',
                    {},
                    controller.signal,
                )
            } catch (error) {
                if (!denied(error)) {
                    if (
                        !controller.signal.aborted &&
                        latest.current.form?.currentValues() === sent
                    )
                        markStale(
                            setViews,
                            component,
                            definition,
                            retry,
                            sequence,
                        )
                    return
                }
                node = null
            }
            if (
                controller.signal.aborted ||
                latest.current.form?.currentValues() !== sent
            )
                return
            const current = refreshedView(node, component, started)
            setViews((views) => {
                if ((views.get(component)?.sequence ?? 0) > sequence)
                    return views
                return new Map(views).set(component, {
                    node: current,
                    definition,
                    sequence,
                })
            })
        }
        const retry = poll(
            interval,
            refresh,
            () => latest.current.visible(),
            controller.signal,
        )
        return () => controller.abort()
    }, [page, definition, component, interval, setViews])
    return null
}
