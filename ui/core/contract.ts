// The data that Filament backends send to the shared frontend as Inertia props.

/** The request language, reading direction and overrides for browser text. */
export interface Localization {
    locale: string
    direction: 'ltr' | 'rtl'
    translations: Record<string, string>
    pluralLocales?: Record<string, string>
}

export interface NotificationContentProps {
    title: TextContent
    body?: TextContent
    status?: 'success' | 'info' | 'warning' | 'danger'
    icon?: string
    iconColor?: Color
    color?: Color
    actions?: NotificationAction[]
}

/**
 * A button below a notification's content. It opens a URL, dispatches a
 * browser event or runs an action on a page. Neither carries code, and the
 * destination or the page checks access when the button is used.
 */
export interface NotificationAction extends ActionTriggerProps {
    name: string
    url?: string
    openUrlInNewTab?: boolean
    postToUrl?: boolean
    /** Runs the action with this local or full key on the page at `url`, on the same origin. */
    page?: { url: string; action: string }
    /** Dispatched on `window` as a `CustomEvent` with `data` as its `detail`. */
    dispatch?: { event: string; data?: Record<string, unknown> }
    /** Closes a popup, or removes a stored notification, after the button succeeds. */
    close?: boolean
    markAsRead?: boolean
    markAsUnread?: boolean
}

export interface Notification extends NotificationContentProps {
    id?: string
    persistent?: boolean
}

export interface NotificationSettings {
    duration?: number
    alignment?: 'start' | 'left' | 'center' | 'right' | 'end'
    verticalAlignment?: VerticalAlignment
}

export interface DatabaseNotificationsProps {
    scope: string
    unreadCount: number
}

export interface AgentContextChoice {
    key: string
    kind: 'page' | 'record' | 'draft' | 'selection' | 'table' | 'tool'
    field: string
    component?: string
    label: string
    editable?: true
    /** A tool that creates or updates records. */
    changes?: true
}

export type AgentTableChange = {
    kind: 'filter' | 'sort'
    field: string
    filter?: string
    value: string
}

export type AgentSuggestion = { component: string; label: string } & (
    | {
          kind: 'draft'
          choice: string
          field: string
          original: string | null
          value: string
      }
    | AgentTableChange
)

export interface AgentProps {
    scope: string
    source?: {
        key: string
        title: string
        choices: AgentContextChoice[]
        defaults?: string[]
        audience?: { key: string; names: string[] }
        tasks?: {
            actions: { key: string; label: string }[]
            audience?: { key: string; names: string[] }
            /** Tasks can't use the source's tools. */
            excludesTools?: true
        }
    }
}

export interface AgentTask {
    request: string
    requester: string
    status:
        | 'queued'
        | 'running'
        | 'waiting'
        | 'confirming'
        | 'review'
        | 'cancelling'
        | 'stopped'
        | 'completed'
        | 'failed'
    questions: { question: string; answer?: string; answeredBy?: string }[]
    assignee?: string
    canAnswer?: true
    assignees?: { key: string; name: string }[]
    confirmation?: {
        /** The action's label. */
        action: string
        target: string
        /** Each field's label and value. Non-string values are their exact JSON so large integers keep their precision. */
        input: { label: string; value: string }[]
        /** Whether the action is still offered. The requester can only decline or cancel when it isn't. */
        available: boolean
        /** Confirming stores the input as a proposal that someone else reviews and applies. */
        proposal?: true
    }
    /** Each action's label and the outcome of its request. */
    operations: { action: string; outcome: string }[]
    result?: string
}

export interface AgentConversationList {
    items: {
        id: string
        title: string
        preview: string
        shared: boolean
        updatedAt: string
        taskStatus?: AgentTask['status']
    }[]
    hasMore: boolean
}

export interface AgentView {
    name: string
    inputs: Record<string, string>
    result: boolean
}

export interface AgentConversation {
    id: string
    revision: number
    title: string
    origin: string
    audience?: string[]
    readOnly?: boolean
    task?: AgentTask
    edits?: string[]
    attached: (AgentContextChoice & { title: string })[]
    messages: {
        question?: string
        answer: string
        coverage: (Pick<AgentContextChoice, 'kind' | 'label' | 'component'> & {
            title: string
            ran?: boolean
        })[]
        suggestions?: AgentSuggestion[]
        views?: (AgentView | null)[]
    }[]
}

export interface DatabaseNotificationList {
    items: {
        id: string
        content: NotificationContentProps
        createdAt: string
        read: boolean
    }[]
    unreadCount: number
    hasMore: boolean
}

export interface GlobalSearchProps {
    keyBindings: string[]
    debounce: number
}

export interface GlobalSearchGroup {
    resource: string
    label: string
    results: {
        title: string
        url: string
        details: { label: string; value: string }[]
    }[]
}

/** The panel a page belongs to, sent as the `panel` prop. */
export interface Panel {
    id: string
    path: string
    brandName: string
    /** The logo's URL, shown instead of the brand name. */
    brandLogo?: string
    /** The logo's URL in dark mode. */
    darkModeBrandLogo?: string
    /** The favicon's URL, replacing the application's on the panel's pages. */
    favicon?: string
    notifications?: NotificationSettings
    databaseNotifications?: DatabaseNotificationsProps
    broadcastNotifications?: RealtimeSubscription
    /** The live lists whose changes refresh the navigation, joined by the signed-in viewer. */
    realtimeNavigationBadges?: RealtimeSubscription[]
    globalSearch?: GlobalSearchProps
    agent?: AgentProps
    /** Absent for guests or when the panel hides the menu. */
    userMenu?: UserMenuProps
    /** Absent without tenancy or when the panel hides the menu. */
    tenantMenu?: TenantMenuProps
    topNavigation?: boolean
    sidebarCollapsibleOnDesktop?: boolean
    sidebarFullyCollapsibleOnDesktop?: boolean
    /** Open dialogs that don't choose ask before navigation discards their edits. */
    unsavedChangesAlerts?: boolean
    /** Ungrouped pages first, then each group in the order of its first page. */
    navigation: NavigationGroup[]
}

/** The current tenant, switchable tenants and URL actions in the topbar. */
export interface TenantMenuProps {
    /** Plain-text name, optional image and the text above the name. */
    current: { name: string; avatarUrl?: string; label?: string }
    /** Other accessible tenants, empty when switching is off. */
    tenants: { name: string; avatarUrl?: string; url: string }[]
    /** Whether to filter `tenants` with a search field. */
    searchable: boolean
    /** Actions sorted before the tenant list. */
    before: SchemaComponent[]
    /** Action groups after the tenant list, divided from each other. */
    groups: SchemaComponent[][]
}

/** A panel's appearance, or `system` to follow the operating system. */
export type ThemeMode = 'light' | 'dark' | 'system'

/** The signed-in user's name, avatar and URL actions. */
export interface UserMenuProps {
    /** Plain-text name, shown with the avatar or its initials. */
    name: string
    avatarUrl?: string
    /** At the foot of the sidebar when it's shown, instead of the topbar. */
    position?: 'sidebar'
    /** Actions with a negative sort, such as the profile link, shown before the theme switcher. */
    before: SchemaComponent[]
    /** Present when people may choose the panel's appearance, starting from its default. */
    themeSwitcher?: { defaultThemeMode: ThemeMode }
    /** The other action groups, divided from each other. */
    groups: SchemaComponent[][]
}

/** Pages in the panel's navigation that share a group, or have none. */
export interface NavigationGroup {
    /** Stable identifier when it differs from the displayed label. */
    key?: string
    /** Absent for pages without a group. */
    label?: string
    icon?: string
    /** Labelled groups are collapsible by default. */
    collapsible?: boolean
    collapsed?: boolean
    items: NavigationItem[]
}

/** A link or a parent in the panel's navigation. */
export interface NavigationItem {
    label: string
    key?: string
    url?: string
    custom?: boolean
    openUrlInNewTab?: boolean
    /** The page's active icon when it's active, otherwise its icon. */
    icon?: string
    /** Only this item, not its children. */
    active: boolean
    badge?: string
    badgeColor?: Color
    badgeTooltip?: string
    extraAttributes?: ExtraAttributes
    childItems?: NavigationItem[]
}

/** Authorized metadata returned by an upload endpoint, never a storage path. */
export interface UploadFile {
    /** A temporary reference starting with `tmp:` or an application identifier. */
    reference: string
    /**
     * Bytes.
     * @asType integer
     * @minimum 0
     */
    size: number
    mimeType: string
    /** An optional display image, never used for opening or editing. */
    thumbnailUrl?: string
    previewUrl?: string
    /** Overrides the preview destination for Open, without changing the editor source. */
    openUrl?: string
    downloadUrl?: string
}

/** A signed PUT destination for one file or one multipart upload part. */
export interface UploadDestination {
    url: string
    headers: Record<string, string>
}

/** An opaque handle for one S3 multipart upload. */
export interface MultipartUploadTicket {
    ticket: string
}

/** Only the panel can exchange a whole-file upload ticket for a file. */
export interface UploadTicket extends UploadDestination {
    ticket: string
}

/**
 * A column count or numeric span.
 * @minimum 1
 * @asType integer
 */
export type ColumnCount = number

/**
 * Each value applies from its viewport or container breakpoint until the next supplied value.
 * @minProperties 1
 */
export type Responsive<Value> = Partial<
    Record<
        | 'default'
        | 'sm'
        | 'md'
        | 'lg'
        | 'xl'
        | '2xl'
        | '@3xs'
        | '@2xs'
        | '@xs'
        | '@sm'
        | '@md'
        | '@lg'
        | '@xl'
        | '@2xl'
        | '@3xl'
        | '@4xl'
        | '@5xl'
        | '@6xl'
        | '@7xl'
        | '!@sm'
        | '!@md'
        | '!@lg'
        | '!@xl'
        | '!@2xl',
        Value
    >
>

/** Expressions return breakpoint maps, applied in declaration order. */
export type GridSetting<Value> =
    Responsive<Value> | (Responsive<Value> | Expression)[]

/** @asType integer */
export type ColumnOrder = number

export interface GridPlacement {
    gridContainer?: boolean
    columnSpan?: GridSetting<ColumnCount | 'full'>
    columnStart?: GridSetting<ColumnCount>
    columnOrder?: GridSetting<ColumnOrder>
}

/**
 * The grid for a schema's immediate children.
 * @minProperties 1
 */
export interface SchemaLayout {
    columns?: GridSetting<ColumnCount>
    gap?: 'compact' | 'none'
    alignment?: 'start' | 'center' | 'end' | 'between'
    /** @asType integer */
    rootHeadingLevel?: number
}

export type ColumnSpan = Responsive<ColumnCount | 'full'>

/** The panel page being shown, sent as the `page` prop. */
export interface Page {
    title: string
    /** The schema fills the page without the panel's navigation and header. */
    simple?: boolean
    /** The page's forms ask before navigation discards their edits. */
    unsavedDataChangesAlert?: boolean
    heading: string
    headingSchema?: SchemaComponent[]
    headingLayout?: SchemaLayout
    subheading?: string
    subheadingSchema?: SchemaComponent[]
    subheadingLayout?: SchemaLayout
    breadcrumbs?: { label: TextContent; url?: string }[]
    /** Replaces the breadcrumbs, visible heading, subheading and header actions. */
    header?: SchemaComponent[]
    headerLayout?: SchemaLayout
    headerActions?: SchemaComponent[]
    headerActionsLayout?: SchemaLayout
    schema: SchemaComponent[]
    schemaLayout?: SchemaLayout
    footer?: SchemaComponent[]
    footerLayout?: SchemaLayout
    /** Links between related pages, such as a record's pages, with at least two entries. */
    subNavigation?: NavigationGroup[]
    /** Where wide screens show the sub-navigation. Absent means `start`. */
    subNavigationPosition?: SubNavigationPosition
    /**
     * The page's filters form. The browser sends its applied values with
     * every method request as `pageFilters`, and applies new values through
     * the `filament:pageFilters` component's `apply` and `reset` methods.
     */
    filters?: PageFiltersProps

    /**
     * The URL that runs a component's method from a POST whose JSON body holds
     * `component` (its absolute key, such as `settings.city`), `method`,
     * `arguments`, and the `state` of the form around it by state path, and
     * that responds with a {@link MethodResponse}. A component's own methods
     * only read, except writing methods such as a repeater's `add`, which
     * the form sends in turn with its own. A form's `afterStateUpdated` and
     * `submit` methods, and writing methods, send the user's changes: their
     * body also holds the state paths of the fields `updated` since the
     * server last saw them, in the order of their last change, and the `old`
     * value of each. The server runs the hooks of those that have any.
     * Every body also holds `pageTables`, the applied `tab`, `filters`,
     * `search` and `columnSearches` of each table in the page's own schema,
     * by its absolute key.
     * Uploads POST to this same URL with `X-Filament-Upload`, the component
     * key and current state. They don't submit changes or run update hooks.
     */
    methodsUrl: string
    /**
     * What to show when a request fails, by HTTP status code, with `''` for
     * any other status and for network failures. Absent in debug mode or
     * when the page turns error notifications off.
     */
    errorNotifications?: Record<string, ErrorNotification>
}

/** `top` shows tabs above the content; small screens always show a menu. */
export type SubNavigationPosition = 'start' | 'end' | 'top'

/**
 * A `hidden` failure shows nothing. A `disabled` one falls back to the
 * frontend's own handling: Inertia's error page for a visit, or the
 * component's own notification.
 */
export type ErrorNotification =
    { title: string; body?: string } | { hidden: true } | { disabled: true }

/** A server-defined schema with its own read-only component methods. */
export interface EmbeddedSchema {
    localization?: Localization
    schema: SchemaComponent[]
    schemaLayout?: SchemaLayout
    /** POST component reads to this same-origin path, including its query string. */
    methodsUrl: string
}

/**
 * A read that a view built in the browser POSTs as JSON to an approved data
 * source, such as `/admin/_data/projects`: one record by `key`, a page of a
 * list, a page of picker `options` or the labels of chosen `optionLabels`.
 * Unsupported or unoffered inputs return `422` with the invalid `parameter`.
 */
export type DataRequest =
    | DataRecordRequest
    | DataListRequest
    | DataOptionsRequest
    | DataOptionLabelsRequest

export interface DataRecordRequest {
    key: string
    /** Omit for every value the source offers the caller. */
    attributes?: string[]
}

export interface DataListRequest {
    /** A named list the source publishes, or its default list. */
    list?: string
    attributes?: string[]
    /** A filter's value, or its form's fields, as a table sends them. */
    filters?: Record<string, FormValue>
    search?: string
    columnSearches?: Record<string, string>
    sort?: string
    /** Only with `sort`. */
    direction?: 'asc' | 'desc'
    /** An empty string clears the list's default grouping. */
    grouping?: string
    /** Only with a nonempty `grouping`. */
    groupingDirection?: 'asc' | 'desc'
    /** A previous or next cursor returned by the same list. */
    cursor?: string
    /** @asType integer */
    page?: number
    /** @asType integer */
    perPage?: number
}

/** A page of choices, labelled by the record title. `null` search browses. */
export interface DataOptionsRequest {
    list?: string
    options: {
        search: string | null
        /** @asType integer */
        page: number
    }
}

export interface DataOptionLabelsRequest {
    list?: string
    /** Keys to label. Keys outside the list are left out. */
    optionLabels: string[]
}

export interface RecordGroup {
    id: string
    key: string | null
    title: string
    description?: string
}

export interface DataRecord {
    key: string
    attributes: Record<string, unknown>
    group?: RecordGroup
}

export interface DataRecordResponse {
    record: DataRecord
}

type Pagination =
    | {
          /** @asType integer */
          page: number
          /** @asType integer */
          total: number
      }
    | {
          /** @asType integer */
          page: number
          hasMore: boolean
      }
    | { previousCursor: string | null; nextCursor: string | null }

export type DataListResponse = Pagination & {
    records: DataRecord[]
    grouping?: string
    groupingDirection?: 'asc' | 'desc'
    /** @asType integer */
    perPage: number
}

export interface DataOptionsResponse {
    options: { value: string; label: string }[]
    hasMore: boolean
}

export interface DataOptionLabelsResponse {
    optionLabels: Record<string, string>
}

/**
 * Each built-in schema component `type` that Filament backends send,
 * and the `props` of the React component that renders it. Custom components
 * register their own with `registerComponents()`.
 */
export interface SchemaComponentProps {
    center: CenterProps
    group: GridProps
    grid: GridProps
    flex: FlexProps
    fieldset: FieldsetProps
    tabs: TabsProps
    tab: TabProps
    section: SectionProps
    chart: ChartProps
    'chart-plot': ChartPlotProps
    stat: StatProps
    wizard: WizardProps
    'wizard-step': WizardStepProps
    inbox: InboxProps
    'inbox-item': InboxItemProps
    'collaboration-center': CollaborationCenterProps
    agent: AgentProps
    'simple-header': SimpleHeaderProps
    'multi-factor-authentication': MultiFactorAuthenticationProps
    callout: CalloutProps
    'empty-state': EmptyStateProps
    /** A named child schema. Its key and state scope include the slot name. */
    slot: {
        /** @pattern ^[a-zA-Z][a-zA-Z0-9_-]*$ */
        slot: string
    }
    text: TextProps
    timeline: TimelineProps
    presence: { subscription?: RealtimeSubscription }
    icon: SchemaIconProps
    image: ImageProps
    button: ActionProps
    /** A footer position for an action or group rendered against a local form. */
    'footer-action': { form: string; action: string }
    'action-group': ActionGroupProps
    'text-entry': TextEntryProps
    'icon-entry': IconEntryProps
    'color-entry': ColorEntryProps
    'image-entry': ImageEntryProps
    'repeatable-entry': RepeatableEntryProps
    'repeatable-item': Record<string, never>
    'key-value-entry': KeyValueEntryProps
    table: TableProps
    'table-toolbar': FlexProps
    'table-heading': Record<string, never>
    'table-header-actions': Record<string, never>
    'table-toolbar-actions': Record<string, never>
    'table-selection-indicator': Record<string, never>
    'table-search': Record<string, never>
    'table-grouping': Record<string, never>
    'table-sorting': Record<string, never>
    'table-filters': TableFiltersProps
    'table-filter-indicators': Record<string, never>
    'table-column-manager': Record<string, never>
    'table-pagination': Record<string, never>
    'table-reorder-trigger': Record<string, never>
    'table-reordering-indicator': Record<string, never>
    'text-column': TextColumnProps
    'checkbox-column': CheckboxColumnProps
    'icon-column': IconColumnProps
    'color-column': ColorColumnProps
    'image-column': ImageColumnProps
    'select-column': SelectColumnProps
    'unordered-list': UnorderedListProps
    form: FormProps
    'text-input': TextInputFieldProps
    'date-time-picker': DateTimePickerFieldProps
    'date-range-picker': DateRangePickerFieldProps
    'color-picker': ColorPickerFieldProps
    textarea: TextareaFieldProps
    'tags-input': TagsInputFieldProps
    'rich-editor': RichEditorFieldProps
    hidden: FieldProps
    checkbox: CheckboxFieldProps
    toggle: ToggleFieldProps
    radio: RadioFieldProps
    'checkbox-list': CheckboxListFieldProps
    'toggle-buttons': ToggleButtonsFieldProps
    'file-upload': FileUploadFieldProps
    select: SelectFieldProps
    modalTableSelect: ModalTableSelectFieldProps
    'rule-builder': RuleBuilderProps
    'collection-item': CollectionItemProps
    repeater: RepeaterFieldProps
    'repeater-item': RepeaterItemProps
    builder: BuilderFieldProps
    'builder-item': BuilderItemProps
    'key-value': KeyValueFieldProps
    'key-value-input': KeyValueInputFieldProps
}

export interface RealtimeSubscription {
    channel: string
    scope: string
}

/** One target's outcome in a read-only `filament:refresh` batch. */
export interface RefreshResult {
    component: string
    /** @asType integer */
    status: number
    result: SchemaComponent | null
}

/**
 * Milliseconds between completed read-only refreshes.
 * @asType integer
 * @minimum 1
 * @maximum 2147483647
 */
export type PollingInterval = number

export interface LazyLoading {
    target: 'component' | 'schema'
    /** A deferred component's key when it contains dots and can't be inferred from the last segment. */
    relativeKey?: string
    placeholder?: string
    fields?: string[]
    /** Deferred collections whose type selectors belong to the draft. */
    typedCollections?: string[]
}

/**
 * One component of a schema: its `type`, which selects the React component
 * that renders it, that component's `props`, and any child components.
 */
export type BuiltInSchemaComponent = {
    [Type in keyof SchemaComponentProps]: {
        type: Type
        /**
         * The absolute key that addresses the component's methods and partial
         * renders: the keys of the keyed components around it and its own,
         * such as `settings.billing.city`. A field's own key is its name
         * unless it sets one.
         */
        key?: string
        hidden?: false
        realtime?: RealtimeSubscription
        pollingInterval?: PollingInterval
        /**
         * The page-state paths the component's data reads, such as
         * `pageFilters`, `chartFilters.orders::chart` or `pageTables.orders`.
         * The browser refreshes the component when one of them changes.
         */
        pageState?: string[]
        lazyLoaded?: LazyLoading
        /**
         * An expression that hides the component in the browser while it's
         * `true`, as the user changes the form. The server applies it too.
         */
        hiddenWhen?: Expression
        /** In an item template only, the absolute path of the collection being previewed. */
        itemsFrom?: string
        props: SchemaComponentProps[Type]
        /**
         * Expressions that work out props, by name, in the browser as the
         * user changes the form, replacing the values in `props`.
         */
        expressions?: Record<string, Expression>
        schema?: SchemaComponent[]
        surfaces?: Record<string, ModalSurfaceDefinition>
        schemaLayout?: SchemaLayout
        gridContainer?: boolean
        columnSpan?: GridPlacement['columnSpan']
        columnStart?: GridPlacement['columnStart']
        columnOrder?: GridPlacement['columnOrder']
        /** Whether this child grows in a flex layout. Defaults to true. */
        grow?: boolean
        /** A boolean expression controlling growth in the surrounding flex layout. */
        growWhen?: Expression
    }
}[keyof SchemaComponentProps]

/**
 * A component of a `type` that an app or a package registered with
 * `registerComponents()`, such as a custom field, whose `props` its renderer
 * types.
 */
export interface CustomSchemaComponent {
    type: string
    key?: string
    hidden?: false
    realtime?: RealtimeSubscription
    pollingInterval?: PollingInterval
    pageState?: string[]
    lazyLoaded?: LazyLoading
    hiddenWhen?: Expression
    itemsFrom?: string
    props: Record<string, unknown>
    expressions?: Record<string, Expression>
    schema?: SchemaComponent[]
    surfaces?: Record<string, ModalSurfaceDefinition>
    schemaLayout?: SchemaLayout
    gridContainer?: boolean
    columnSpan?: GridPlacement['columnSpan']
    columnStart?: GridPlacement['columnStart']
    columnOrder?: GridPlacement['columnOrder']
    grow?: boolean
    growWhen?: Expression
}

/**
 * A hidden component of any `type`. It keeps its place, so it shows again in
 * it, but sends no props or components, since nothing inside it renders.
 */
export interface HiddenSchemaComponent {
    type: string
    key?: string
    hidden: true
    props: Record<string, never>
    /** The page state that decides whether it's hidden, so the browser can show it again. */
    pageState?: string[]
}

/**
 * An expression that both the server and the browser evaluate against a form's
 * values, so a setting follows the user's changes without a request. Each is
 * one operation:
 *
 * - `state`: the value of the field at this state path, absolute in the form,
 *   or `null`.
 * - `entryState`: the first nonblank scalar from the source and default,
 *   or `null` if neither supplies one.
 * - `value`: a fixed value.
 * - `eq`: whether two values are the same JSON, without converting types,
 *   comparing numbers by value.
 * - `in`: whether the first value, or one of its items when it's a list,
 *   equals one of the items of the second.
 * - `gt` and `lt`: whether the first value is a number greater or less than
 *   the second, where text written as a decimal number, such as `"-1.5"`,
 *   counts as one. Anything else is neither.
 * - `filled`: whether the value isn't `null`, text of only whitespace, or an
 *   empty list or object.
 * - `not`, `all` and `any`: logic, where only `true` is true.
 * - `if`: the second operation's value while the first is `true`, otherwise
 *   the third's.
 * - `switch`: the value of the first case whose value the subject equals, as
 *   `eq` compares them, otherwise `otherwise`'s.
 */
export type Expression =
    | { state: string }
    | { entryState: [Expression, Expression] }
    | { value: FormValue }
    | { eq: [Expression, Expression] }
    | { in: [Expression, Expression] }
    | { gt: [Expression, Expression] }
    | { lt: [Expression, Expression] }
    | { filled: Expression }
    | { not: Expression }
    | { all: Expression[] }
    | { any: Expression[] }
    | { if: [Expression, Expression, Expression] }
    | {
          switch: Expression
          cases: [FormValue, Expression][]
          otherwise: Expression
      }

/**
 * A component of a page's schema: a built-in one, one an app registered, or a
 * hidden one.
 */
export type SchemaComponent =
    | BuiltInSchemaComponent
    | CustomSchemaComponent
    | HiddenSchemaComponent
    | LazySchemaComponent

/** The label a deferred entry shows around its loading state. */
export interface LazyLoadedEntry {
    label: string
    hiddenLabel: boolean
    inlineLabel: boolean
}

/**
 * A deferred component has no display props until its first read. Its
 * `filament:load` returns it as an ordinary component with the same key.
 */
export interface LazySchemaComponent extends CustomSchemaComponent {
    key: string
    props: Record<string, never>
    lazyLoaded: {
        target: 'component'
        relativeKey?: string
        placeholder?: string
        /** For an entry, the label it keeps while its state loads. */
        entry?: LazyLoadedEntry
        /**
         * The state paths of the fields in the component's deferred child
         * components, which the form submits and validates before they load.
         */
        fields?: string[]
        typedCollections?: string[]
        /**
         * The server's identifier of the explicit group the component loads
         * with. The mounted members of a group in the same schema load in one
         * `filament:load` on the first member, whose arguments are
         * `components`, the members' keys, and this `group`. It returns one
         * component for each key.
         */
        group?: string
    }
}

/** A successful action can open a sibling dialog with fresh opening arguments. */
export interface ActionReplacement {
    action: string
    arguments?: Record<string, unknown>
}

/** The application result is independent of form updates and action transitions. */
export interface MethodResponse<Result = unknown> {
    result: Result
    notifications?: Notification[]
    outcome?:
        | 'halt'
        | 'cancel'
        | 'failure'
        | 'partialSuccess'
        | 'unknown'
        | 'accepted'
    /** The reference for checking work accepted by the action. */
    requestId?: string
    /** The action's plain-text feedback for a failure, partial success or unknown outcome. */
    message?: string
    /** The redirect and repeat values resolved after a successful form submission. */
    actionSuccess?: {
        redirectUrl?: string
        preserve?: Record<string, unknown>
    }
    replacement?: ActionReplacement
    /** The feedback the action configures, for a notification button that ran it from another page. */
    feedback?: Pick<
        ActionProps,
        | 'successNotification'
        | 'successNotificationTitle'
        | 'successRedirectUrl'
        | 'failureNotification'
        | 'failureNotificationTitle'
        | 'failureRedirectUrl'
    >
    /** The values the hooks changed in the form. */
    state?: Record<string, FormValue>
    /** Extends the comparison for newly revealed paths or replaces it after a form refresh. */
    editBaseline?: string
    /**
     * Validation messages from a form submission or action, keyed by field
     * state path or form-relative group key. Unmatched keys appear only in
     * the form summary. A field can show a list of failed rules' messages.
     */
    errors?: Record<string, string | string[]>
    /** Replace errors only at these state paths, even when validation succeeded. */
    validatedPaths?: string[]
    /** Submitted field paths whose values and owned rows are now saved. */
    savedPaths?: string[]
    /** Validation messages that cannot be assigned to a specific field. */
    formErrors?: string[]
    /** Nothing was saved. Only supplied comparisons may be displayed. */
    conflict?: {
        fields: {
            path: string
            token: string
            saved?: FormValue
            draft?: FormValue
        }[]
        reason?: 'structure' | 'unavailable' | 'reload'
    }
    /** The write succeeded, but the form couldn't reload. Stop further writes. */
    savedWithoutReload?: true
    /**
     * From a form's `submit` that succeeded: its values and components as
     * they load again.
     */
    submitted?: {
        state: Record<string, FormValue>
        schema: SchemaComponent[]
        editBaseline?: string
        realtime?: RealtimeSubscription
    }
    /** The form's components, rendered again after the request changed fields. */
    schema?: SchemaComponent[]
    /** Replaces the form's layout on a full render or submission. `null` restores the defaults. */
    schemaLayout?: SchemaLayout | null
    /** The form's position in its parent grid. `null` restores automatic placement. */
    gridPlacement?: GridPlacement | null
    /** Only some of the form's components, rendered again, by key. */
    nodes?: Record<string, SchemaComponent>
    /** Replaces this form's own surface definitions on a processed write; omission means empty. */
    surfaces?: Record<string, ModalSurfaceDefinition>
}

/** A semantic HTML heading level. */
export type HeadingLevel = 'h1' | 'h2' | 'h3' | 'h4' | 'h5' | 'h6'

/** An unstyled group or grid. Its children use the shared schema layout. */
export interface GridProps {
    extraAttributes?: ExtraAttributes
}

/** A child schema centered in the available space. */
export interface CenterProps {
    maxWidth?: Width | null
    extraAttributes?: ExtraAttributes
}

/** Ordinary schema children stacked below a breakpoint and side by side above it. */
export interface FlexProps {
    from: 'default' | 'sm' | 'md' | 'lg' | 'xl' | '2xl'
    alignment: Alignment
    verticalAlignment: VerticalAlignment
    extraAttributes?: ExtraAttributes
}

/** A semantic group of related schema components, named by its legend. */
export interface FieldsetProps {
    label: TextContent | null
    /** Draws a border around the group. Defaults to true. */
    contained?: boolean
    /** Visually hides the legend while keeping its accessible name. */
    hiddenLabel?: boolean
    /** Marks the legend as required without changing child validation. */
    markedAsRequired?: boolean
    extraAttributes?: ExtraAttributes
}

/** A group of keyed panels, with one visible at a time. */
export interface TabsProps {
    label: TextContent | null
    hiddenLabel?: boolean
    /** One-based initial position. Defaults to the first available tab. */
    activeTab?: number
    tabQueryStringKey?: string | null
    tabQueryStringHistory?: boolean
    persistTab?: boolean
    vertical?: boolean
    contained?: boolean
    /** When false, a menu holds the tabs that don't fit. */
    scrollable?: boolean
    activateTabOnFocus?: boolean
    extraAttributes?: ExtraAttributes
}

export interface TabBadgeProps {
    badge?: string | number | null
    badgeColor?: Color | null
    badgeIcon?: string | null
    badgeIconPosition?: 'before' | 'after' | null
    badgeTooltip?: string | null
}

export interface TabProps extends TabBadgeProps {
    label: TextContent | null
    /** Relative key when it contains dots and can't be inferred from the last segment. */
    tabKey?: string
    extraPanelAttributes?: ExtraAttributes
    hiddenLabel?: boolean
    icon?: string | null
    iconPosition?: 'before' | 'after' | null
    /** Read the badge using `getBadge` when the group comes into view. */
    lazyLoadedBadge?: boolean
    extraAttributes?: ExtraAttributes
}

/** A centered heading with the panel's logo and a child schema for the subheading. */
export interface SimpleHeaderProps {
    heading: string
    /** Shows the panel's logo above the heading. */
    logo: boolean
    extraAttributes?: ExtraAttributes
}

/** An ordered sequence of steps, with previousAction, nextAction, cancelAction and submitAction slots. */
export interface WizardProps {
    label?: string | null
    /** One-based position among the visible steps. Defaults to 1. */
    startStep?: number
    skippable?: boolean
    stepQueryStringKey?: string | null
    contained?: boolean
    hiddenHeader?: boolean
    /** The enclosing form or dialog supplies the cancel and submit actions. */
    usesFormActions?: boolean
    extraAttributes?: ExtraAttributes
}

export interface WizardStepProps {
    label: string
    hiddenLabel?: boolean
    description?: string | null
    icon?: string | null
    completedIcon?: string | null
    extraAttributes?: ExtraAttributes
}

export interface MultiFactorAuthenticationProps {
    mode: 'profile' | 'setup' | 'challenge'
    providers: { id: 'app' | 'email'; enabled: boolean; canDisable?: boolean }[]
    recoverable: boolean
    regenerableRecoveryCodes: boolean
    revealablePasswords: boolean
}

/** Returned only by `authenticate`, never in page props. */
export interface MultiFactorAuthenticationResult {
    redirectUrl?: string
    secret?: string
    qrCode?: string
    recoveryCodes?: string[]
}

/** Shared disclosure configuration for mounted, presentation-only collapsing. */
export interface DisclosureProps {
    /** Enables a disclosure control. Defaults to false. */
    collapsible?: boolean
    /** Initial collapsed state, used until a user choice or stored preference exists. Defaults to false. */
    collapsed?: boolean
    /** Remembers the user's choice in the browser, under the component's absolute key. Defaults to false. */
    persistCollapsed?: boolean
}

/** The `props` of a `section` component. Its named positions are the `afterHeader`, `footer`, `beforeLabel`, `afterLabel`, `aboveContent` and `belowContent` slots. */
export interface SectionProps extends DisclosureProps {
    extraAttributes?: ExtraAttributes
    heading: string | null
    description: string | null
    /** A label above the section, between the `beforeLabel` and `afterLabel` slots. */
    label?: string | null
    /** The semantic heading element, independent of its appearance. Defaults to `h2`. */
    headingLevel?: HeadingLevel
    icon?: string | null
    iconColor?: Color | null
    /** Defaults to `lg`. */
    iconSize?: 'sm' | 'md' | 'lg' | null
    /** Places the header beside the content when the section is at least `64rem` wide. Defaults to false. */
    aside?: boolean
    /** Places the content before the header when it is aside. Defaults to false. */
    contentBefore?: boolean
    /** Uses less padding. Defaults to false. */
    compact?: boolean
    /** Uses a less contrasting background. Defaults to false. */
    secondary?: boolean
    /** Divides the content's components from each other. Defaults to false. */
    divided?: boolean
    /** Draws the section as a card. Defaults to true. */
    contained?: boolean
}

/** A `callout` can put actions and other components in its `footer` and `controls` slots. */
export interface CalloutProps {
    extraAttributes?: ExtraAttributes
    heading: TextContent | null
    description: TextContent | null
    /** Defaults to `h2`. */
    headingLevel?: HeadingLevel
    /** Sets the default colors and, for danger, info, success and warning, the icon. */
    status?: string | null
    /** Omit to use the status color. Set to null for a neutral background. */
    color?: Color | null
    icon?: string | null
    iconColor?: Color | null
    /** Defaults to `lg`. */
    iconSize?: 'sm' | 'md' | 'lg' | null
}

export interface ChartProps {
    heading: TextContent | null
    description: TextContent | null
    collapsible: boolean
    extraAttributes?: ExtraAttributes
    /**
     * One choice list that filters the data, applied as the user chooses.
     * The browser sends the chosen value and the applied `filtersForm`
     * values with every method request as `chartFilters`, by the chart's
     * key, and validates them through the chart's `applyFilters` method.
     */
    filter?: {
        options: { value: string; label: string }[]
        value: string | null
    }
    /** Custom filter fields, in a dropdown beside the heading. */
    filtersForm?: FiltersFormProps & {
        triggerAction: NonNullable<FiltersFormProps['triggerAction']>
    }
}

export interface ChartDataProps {
    chartType:
        | 'line'
        | 'bar'
        | 'pie'
        | 'doughnut'
        | 'scatter'
        | 'bubble'
        | 'radar'
        | 'polarArea'
    data: Record<string, FormValue>
    options: Record<string, FormValue> | null
    color: Color
    maxHeight: string | null
    chartAssistiveContent: TextContent | null
    placeholder?: string
}

export type ChartPlotProps = ChartDataProps | { emptyStateHeading: string }

/** A labelled value with an optional description and trend. */
export interface StatProps {
    extraAttributes?: ExtraAttributes
    label: TextContent
    /** Null when the value is blank, so the placeholder shows instead. Zero is a value. */
    value: TextContent | null
    /** Localize already rounded, ungrouped decimal `value` text in the browser. */
    numberLocale?: string
    /** ISO 4217 code for a localized monetary amount. */
    currency?: string
    /** Shown before the value, and only with a value. */
    prefix: string | null
    /** Shown after the value, and only with a value. */
    suffix: string | null
    placeholder: TextContent
    icon?: string | null
    /** The developer's description, or a translated summary of the trend. */
    description: TextContent | null
    descriptionIcon: string | null
    descriptionIconPosition: 'before' | 'after'
    /** The developer's description color, or else the stat's color. */
    descriptionColor: Color | null
    /** The trend's points in order, with labels when the developer keyed them. */
    chart: { values: (number | null)[]; labels: string[] | null } | null
    /** The developer's chart color, or else the stat's color. */
    chartColor: Color | null
    url: string | null
    openUrlInNewTab: boolean
}

/** An `empty-state` can put actions and other components in its `footer` slot. */
export interface EmptyStateProps {
    extraAttributes?: ExtraAttributes
    heading: TextContent
    description: TextContent | null
    /** Defaults to `h2`. */
    headingLevel?: HeadingLevel
    icon?: string | null
    /** Defaults to `primary`. */
    iconColor?: Color | null
    /** Defaults to `lg`. */
    iconSize?: 'sm' | 'md' | 'lg' | null
    /** Places the icon beside the text. Defaults to false. */
    compact?: boolean
    /** Draws the empty state as a card. Defaults to true. */
    contained?: boolean
}

/**
 * A semantic, Tailwind or custom stylesheet color name.
 * @pattern ^[a-z][a-z0-9-]*$
 */
export type Color = string

/** Position along the line in the current reading direction. */
export type Alignment =
    'start' | 'left' | 'center' | 'end' | 'right' | 'justify' | 'between'

/** Where items sit vertically, such as a table column's cells or a flex row's children. */
export type VerticalAlignment = 'start' | 'center' | 'end'

/** A text's font size. */
export type TextSize = 'xs' | 'sm' | 'md' | 'lg' | 'xl'

/** A text's font weight. */
export type FontWeight =
    | 'thin'
    | 'extralight'
    | 'light'
    | 'normal'
    | 'medium'
    | 'semibold'
    | 'bold'
    | 'extrabold'
    | 'black'

/** Prepared props, with expressions evaluated against the enclosing form. */
export interface PreparedProps<Props> {
    props: Props
    expressions?: Record<string, Expression>
}

/** The presentation and default footer labels of a modal. */
export interface ModalProps {
    slideOver?: boolean
    width?: Width | null
    alignment?: Alignment
    slideOverPosition?: 'start' | 'end'
    stickyHeader?: boolean
    stickyFooter?: boolean
    closeButton?: boolean
    closeByClickingAway?: boolean
    closeByEscaping?: boolean
    autofocus?: boolean
    icon?: string | null
    eyebrow?: string | null
    heading: string
    description: string | null
    submitActionLabel: string
    cancelActionLabel: string
}

/** Separately mounted content. Explicit forms own any editable state. */
export interface SurfaceContent {
    /** Server-resolved heading at the time the modal opens. */
    heading?: string
    /** Submit label resolved with the opening arguments. */
    submitActionLabel?: string
    schema: SchemaComponent[]
    schemaLayout?: SchemaLayout
    /** Opening-time browser-value overlays, by exact local form key and field state path. */
    fill?: Record<string, Record<string, Expression>>
}

/** Application results and successful UI completion have separate meanings. */
export interface SurfaceResponse extends MethodResponse<unknown> {
    completion?: { close: boolean }
}

export interface ModalSurfaceDefinition extends PreparedProps<ModalProps> {
    key: string
    applyForm: string | null
    /** Ask before closing or navigation discards edits. Absent follows the panel, for navigation only. */
    unsavedChangesAlert?: boolean
    /** The opening button has an operation to run on agreement. */
    action?: boolean
    defaultFooter?: boolean
    closeAfterSubmit?: boolean
    content?: SurfaceContent
}

/** A maximum width on Tailwind's scale. */
export type Width =
    | '3xs'
    | '2xs'
    | 'xs'
    | 'sm'
    | 'md'
    | 'lg'
    | 'xl'
    | '2xl'
    | '3xl'
    | '4xl'
    | '5xl'
    | '6xl'
    | '7xl'
    | 'none'
    | 'full'
    | 'min'
    | 'max'
    | 'fit'
    | 'prose'
    | 'container'
    | 'screen-sm'
    | 'screen-md'
    | 'screen-lg'
    | 'screen-xl'
    | 'screen-2xl'
    | 'screen'

/** How an action or an action group is drawn. Inside a group's dropdown, actions are always dropdown items. */
export type TriggerKind =
    'button' | 'link' | 'iconButton' | 'badge' | 'dropdownItem'

export interface ActionTriggerProps {
    label: string
    extraAttributes?: ExtraAttributes
    trigger?: TriggerKind
    icon?: string | null
    color?: Color | null
    disabled?: boolean
    size?: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
    outlined?: boolean
    hiddenLabel?: boolean
    iconPosition?: 'before' | 'after'
    iconSize?: 'sm' | 'md' | 'lg'
    labeledFrom?: 'sm' | 'md' | 'lg' | 'xl' | '2xl'
    tooltip?: string | null
    badge?: string | number | null
    badgeColor?: Color | null
}

export type DropdownPlacement =
    | `${'top' | 'right' | 'bottom' | 'left'}${'' | '-start' | '-end'}`
    /** The side with more room when the menu opens. */
    | 'auto'

export interface ActionGroupProps extends ActionTriggerProps {
    buttonGroup?: boolean
    /** False puts the actions in the parent menu as a divided section. */
    dropdown?: boolean
    dropdownPlacement?: DropdownPlacement | null
    dropdownWidth?: Width | null
    /** A single CSS length. */
    dropdownMaxHeight?: string | null
    extraDropdownAttributes?: ExtraAttributes
}

/** A schema button, styled independently of whether it navigates or runs a method. */
export interface ActionProps extends ActionTriggerProps {
    /** Uses the enclosing resource table's selected records. */
    bulk?: true
    /** Check the saved outcome if a write loses its response. */
    retryable?: true
    /** Register the action without rendering a control, for a dialog opened from a URL or a notification button. */
    hiddenTrigger?: true
    arguments?: Record<string, unknown>
    keyBindings?: string[]
    openUrlInNewTab?: boolean
    postToUrl?: boolean
    /** Reset to the opening state on success, retaining these paths. Forms that already had an `editBaseline` keep the server's refill instead. */
    resetFormAfterSubmit?: string[]
    /** Allow opening this dialog via the action query parameter. */
    openFromUrl?: boolean
    successNotification?: Notification | null
    failureNotification?: Notification | null
    successNotificationTitle?: string | null
    failureNotificationTitle?: string | null
    successRedirectUrl?: string | null
    failureRedirectUrl?: string | null
    /** Local key for dialogs and actions whose own key contains a dot. */
    actionName?: string
    modalLabel?: 'submit' | 'cancel'
    cancelParentActions?: true | string
    cancelParentActionsOnClose?: true | string
    url?: string | null
    action?: {
        component?: string
        method: string
        arguments?: Record<string, unknown>
        writing: boolean
        /** Wait for pending uploads before saving part of the enclosing form. */
        savesFormComponent?: boolean
        /** Only present while the configured control retains its default operation. */
        repeaterOperation?:
            | 'add'
            | 'addBetween'
            | 'moveUp'
            | 'moveDown'
            | 'reorder'
            | 'delete'
            | 'clone'
            | 'collapse'
            | 'expand'
            | 'collapseAll'
            | 'expandAll'
            | 'selectAll'
            | 'deselectAll'
    } | null
    surface?: string | null
    /** Only simple operations may skip their confirmation. Input schemas always open. */
    requiresConfirmation?: boolean
    /** Validate the enclosing draft before opening as well as on execution. */
    validateParentForm?: boolean
    /** A local form key, or true for the enclosing form, primary form or opening operation, in that order. */
    submit?: string | true | null
    /** Refresh the local form on its own or after the action succeeds. True selects the enclosing or primary form. */
    refreshForm?: { form: string | true; only?: string[] }
    close?: boolean
}

export type IconSize = 'xs' | 'sm' | 'md' | 'lg' | 'xl' | '2xl'

/** The `props` of an `icon` component. */
export interface SchemaIconProps {
    extraAttributes?: ExtraAttributes
    icon?: string | null
    color: Color
    size?: IconSize | null
    tooltip?: string | null
}

/** Ordinary text, or explicit HTML with its plain-text equivalent. */
export type TextContent = string | { html: string; plain: string }

/** The `props` of a `text` component. */
export interface TextProps {
    extraAttributes?: ExtraAttributes
    content: TextContent
    color: Color
    size: TextSize | null
    weight: FontWeight | null
    badge: boolean
    fontFamily?: 'sans' | 'serif' | 'mono' | null
    /** An icon inside the badge. Plain text shows no icon, as in Classic. */
    icon?: string | null
    iconPosition?: 'before' | 'after' | null
    iconSize?: 'sm' | 'md' | 'lg' | null
    tooltip?: string | null
    /** Sent with the message when copying is configured. */
    copyable?: boolean
    copyMessage?: string | null
}

/** A standalone image, independent of record or form state. */
export interface ImageProps {
    extraAttributes?: ExtraAttributes
    url: string
    /** Meaningful alternative text, or empty text for a decorative image. */
    alt: string
    imageWidth: number | string | null
    imageHeight: number | string | null
    alignment: Alignment
    tooltip: string | null
    circular: boolean
}

/** The label and empty state shared by scalar and collection entries. */
export interface EntryLabelProps extends HintProps {
    label: string
    placeholder: string | null
    hiddenLabel: boolean
    inlineLabel: boolean
    helperText?: string | null
    /** HTML attributes for the entry's displayed value. */
    extraAttributes?: ExtraAttributes
    /** HTML attributes for the entry wrapper around the label and content. */
    extraEntryWrapperAttributes?: ExtraAttributes
}

/** A labelled read-only value. Entries have no field name or form state. */
export interface EntryProps extends EntryLabelProps {
    /** Includes any default. Only null displays the placeholder. */
    state: string | number | boolean | null
    alignment: Alignment
    tooltip: string | null
    /** Replaces `tooltip` while the entry displays its placeholder. */
    emptyTooltip?: string | null
    url: string | null
    openUrlInNewTab: boolean
}

/** One status. An explicit icon or color takes precedence over the boolean defaults. */
export interface IconEntryItem {
    state: EntryProps['state']
    tooltip: string | null
    url: string | null
    icon?: string | null
    color?: Color | null
    size?: IconSize | null
    boolean?: boolean
    trueIcon?: string | false | null
    falseIcon?: string | false | null
    trueColor?: Color | null
    falseColor?: Color | null
}

/** A single status, or a list of independently styled statuses with a null state. */
export interface IconEntryProps extends EntryProps, IconEntryItem {
    items?: IconEntryItem[]
    wrap?: boolean
    listWithLineBreaks?: boolean
}

/** The original value is plain text. Only a checked color paints the swatch. */
export interface ColorEntryItem {
    state: EntryProps['state']
    tooltip: string | null
    copyable?: boolean
    copyableState?: string
    copyMessage?: string
}

/** One swatch, or a palette with independent tooltips and copy settings. */
export interface ColorEntryProps extends EntryProps, ColorEntryItem {
    items?: ColorEntryItem[]
    wrap?: boolean
}

/** One image the server resolved, with its own link and tooltip. */
export interface ImageEntryItem {
    /** The image source, which may be a short-lived signed URL. */
    src: string
    /** Meaningful alternative text, or empty text for a decorative image. */
    alt: string
    tooltip: string | null
    url: string | null
    extraImgAttributes?: ExtraAttributes
}

/**
 * Images the server resolved, sent with a `null` state. Without `items`, the
 * entry displays its placeholder.
 */
export interface ImageEntryProps extends EntryProps {
    items: ImageEntryItem[]
    imageWidth: number | string | null
    imageHeight: number | string | null
    circular: boolean
    square: boolean
    stacked: boolean
    wrap: boolean
    /**
     * The number of images the limit hides, shown after the images.
     * @minimum 1
     */
    limitedRemainingCount?: number
    limitedRemainingTextTooltip?: string | null
}

/**
 * A labelled read-only text value or list of values. Without `items`, the
 * browser displays `state` itself, so it can follow a state expression.
 */
export interface TextEntryProps extends EntryProps {
    /**
     * Values formatted on the server, sent with a `null` state. Without them,
     * the browser displays `state`. A single value's empty color, icon, link
     * and tooltip fall back to the entry's own.
     */
    items?: TextEntryItem[]
    color?: Color
    icon?: string
    iconColor?: Color
    /** Defaults to `before`. */
    iconPosition?: 'before' | 'after'
    badge?: boolean
    size?: TextSize
    weight?: FontWeight
    fontFamily?: 'sans' | 'serif' | 'mono'
    /** @minimum 1 */
    lineClamp?: number
    /** Defaults to `true`. */
    wrap?: boolean
    /** Sanitizes the text and renders it as HTML. */
    html?: boolean
    /** Preserves supported editor formatting in server-rendered content. */
    richContent?: boolean
    /** Converts the text from Markdown before sanitizing it. Comes with `html`. */
    markdown?: boolean
    prose?: boolean
    copyable?: boolean
    /** Sent while copying can be on. */
    copyMessage?: string
    /** Puts each item on its own line even when bullets are off. */
    listWithLineBreaks?: boolean
    bulleted?: boolean
    /**
     * Shows only this many items until the user expands the list.
     * @minimum 1
     */
    limitList?: number
    /**
     * How many items the server left out of an already shortened list.
     * @minimum 1
     */
    moreListItemsCount?: number
}

/** One displayed value of a `text-entry`, with its own decorations. */
export interface TextEntryItem {
    prefix: string | null
    text: TextContent
    /** Localize already rounded, ungrouped decimal text in the browser. */
    numberLocale?: string
    /** ISO 4217 code for a localized monetary amount. */
    currency?: string
    suffix: string | null
    /** Copied instead of the displayed plain text and affixes. */
    copyableState: string | null
    color: Color | null
    icon: string | null
    iconColor: Color | null
    url: string | null
    tooltip: string | null
}

/** A collection of keyed `repeatable-item` schemas, without the underlying records. */
export interface RepeatableEntryProps extends EntryLabelProps {
    contained: boolean
    /** One heading per immediate component in the item schema, including hidden cells. */
    table: TableColumn[] | null
}

/**
 * A labelled table of named values, sent with a `null` state. An empty `rows`
 * displays the placeholder.
 */
export interface KeyValueEntryProps extends EntryProps {
    keyLabel: string
    valueLabel: string
    /** In the server's order. Nested values arrive as JSON text. */
    rows: KeyValueRow[]
}

/** One named value, in the order the server sends it. */
export interface KeyValueRow {
    key: string
    value: string | number | boolean | null
}

export interface TableColumn {
    label: string
    /** Marks the heading without changing field validation. */
    required?: boolean
    hiddenHeaderLabel: boolean
    wrapHeader: boolean
    alignment: Alignment
    verticalAlignment: VerticalAlignment
    width: string | null
}

export interface BulkActionResult {
    bulkResults: {
        key: string
        status: 'completed' | 'rejected' | 'failed' | 'unattempted' | 'unknown'
    }[]
    deselectRecordsAfterCompletion: boolean
    /** Summarizes an incomplete run, such as which records the user lacked permission to delete. */
    message?: string
}

/** A filters form whose applied values the server validates and passes to data callbacks. */
export interface FiltersFormProps {
    schema: SchemaComponent[]
    /** The applied values, as the browser sends them. */
    applied: Record<string, FormValue>
    /** Defaults that don't pass validation, shown in the form but not applied. */
    drafts?: Record<string, FormValue>
    /** Apply changes when the user chooses Apply, not as they edit. */
    deferred?: boolean
    columns?: Responsive<ColumnCount>
    triggerAction?: PreparedProps<ActionTriggerProps> & {
        modal?: PreparedProps<ModalProps>
    }
}

export interface PageFiltersProps extends FiltersFormProps {
    /** Opens the filters from a header button. Inline above the content by default. */
    layout?: 'dropdown' | 'modal'
    columns: Responsive<ColumnCount>
}

export interface TableFiltersProps {
    /** Omit to display the filters not named in another placement. */
    names?: string[]
    layout?: 'dropdown' | 'modal'
    columns?: Responsive<ColumnCount>
    triggerAction?: TableProps['filtersTriggerAction']
}

export interface TableColumnVisibility {
    visibleFrom?: FlexProps['from']
    hiddenFrom?: FlexProps['from']
}

/**
 * A cell's own click target. `url` resolves through `openRecord` with the column's name, and `action`
 * renders in the row's action tree. `clickDisabled` cells trigger nothing, not even the row.
 */
export type TableCellTarget =
    | { url: true; openUrlInNewTab?: true }
    | { action: SchemaComponent }
    | { clickDisabled: true }

/** Layout leaves refer to the same named columns used for sorting and editing. */
export type TableLayout = TableColumnVisibility & {
    grow?: boolean
    columnSpan?: ColumnSpan
} & (
        | { name: string }
        | ({
              children: TableLayout[]
              extraAttributes?: ExtraAttributes
              /** Presence marks the row's disclosure, including an initially open one. */
              collapsed?: boolean
          } & (
              | { type: 'split'; from?: FlexProps['from'] }
              | { type: 'stack'; space?: number | string; alignment?: string }
              | { type: 'grid'; columns?: Responsive<ColumnCount> }
              | { type: 'panel' }
          ))
    )

/** One summary value under a column. `state` is formatted text or sanitized HTML; `range` is one or two formatted endpoints. */
export interface TableSummaryValue {
    label?: string
    /** Keep the label for assistive technology but hide it visually. */
    labelHidden?: true
    state?: TextContent | null
    /** Sanitizes a string `state` and renders it as HTML. */
    html?: true
    /** Converts a string `state` from Markdown before sanitizing it. Comes with `html`. */
    markdown?: true
    range?: string[]
    /** Localize already rounded, ungrouped decimal text in `state` or each `range` endpoint in the browser. */
    numberLocale?: string
    /** ISO 4217 code for a localized monetary amount. */
    currency?: string
    /** Text before each localized number. Comes with `numberLocale`. */
    prefix?: string
    /** Text after each localized number. Comes with `numberLocale`. */
    suffix?: string
}

export interface TableSummary {
    heading: string
    /** Summary values keyed by column name, in display order. A column without summaries has no entry. */
    columns: Record<string, TableSummaryValue[]>
}

/** One page of a `table`, also returned by its `getRecords` method. Its `getRecord` method returns one row by `key`, from any page of the filtered list when `linked` is true. */
export type TableProps = Pagination & {
    extraAttributes?: ExtraAttributes
    heading?: TextContent
    description?: TextContent
    headingLevel?: HeadingLevel
    headerActionsPosition?: 'adaptive' | 'bottom'
    reorderRecordsTriggerAction?: SchemaComponent
    /** Request the position order instead of applying the chosen sort. */
    reordering?: true
    /** Identifies the displayed window for `reorderTable` alongside `movedKey` and the zero-based `toIndex`. */
    reorderToken?: string
    activeTab?: string
    tabs?: {
        key: string
        label: string
        icon?: string | null
        iconPosition?: 'before' | 'after'
        extraAttributes?: ExtraAttributes
        /** `getTabBadges` returns the requested counts as display text keyed by tab. */
        hasBadge?: boolean
    }[]
    columnManager?: {
        /** A group's columns are adjacent, in the group's order. */
        columns: {
            name: string
            label: string
            toggleable: boolean
            visible: boolean
            /**
             * The column's index in `columnGroups`.
             * @asType integer
             */
            group?: number
        }[]
        reorderable: boolean
        reordered: boolean
        deferred: boolean
        persists: boolean
    }
    hasColumnsLayout?: true
    stackedOnMobile?: true
    /** Stripe every other table row, restarting in each group. */
    striped?: true
    columns: (TableColumnVisibility & {
        name: string
        label: string
        sortable: boolean
        individuallySearchable?: boolean
        /** Applies to the heading and every cell. Omitted for `start`. */
        alignment?: Alignment
        /** Applies to every cell. Omitted for `center`. */
        verticalAlignment?: VerticalAlignment
        /** A CSS length for the heading. */
        width?: string
        /** Takes the table's spare width. Never sent with `width`. */
        grow?: true
        wrapHeader?: true
        headerTooltip?: string
        /**
         * The column's index in `columnGroups`. A group's shown columns are adjacent.
         * @asType integer
         */
        group?: number
    })[]
    /** Headings shared by adjacent columns, referenced by `columns[].group` and `columnManager.columns[].group`. */
    columnGroups?: {
        label: string
        /** Omitted for `start`. */
        alignment?: Alignment
        wrapHeader?: true
    }[]
    searchable?: boolean
    searchPlaceholder?: string
    /** @asType integer */
    searchDebounce?: number
    searchOnBlur?: boolean
    search?: string
    columnSearches?: Record<string, string>
    /** Each record keeps its exact key and one cell per column, in column order. */
    records: {
        key: string
        cells: SchemaComponent[]
        group?: RecordGroup
        layout?: TableLayout[]
        /** Per-record bounds replace both of the ordinary column's defaults. */
        columnVisibility?: Record<string, TableColumnVisibility>
        selectable?: boolean
        selected?: true
        recordActions?: SchemaComponent[]
        /** The resource View page is available for this record. */
        hasRecordUrl?: true
        /** The absolute key of the action activated by the row. */
        recordAction?: string
        /** What clicking a shown cell does instead of the row's URL or action, by column name. */
        cellTargets?: Record<string, TableCellTarget>
        /** A named color that tints the row. */
        color?: Color
        /** Classes and HTML attributes for the row element. The row's own attributes win, except classes, which join. */
        extraAttributes?: ExtraAttributes
        /** Visually hidden text that describes the row to assistive technology. */
        description?: string
    }[]
    maxSelectableRecords?: number
    selectsCurrentPageOnly?: true
    /** Present only in a picker. Includes chosen options on other pages, in selection order. */
    selectedOptions?: SelectOption[]
    /** Only present for a nonempty selection. The token identifies the server's snapshot. */
    recordSelection?: {
        token: string
        count: number
        all: boolean
        excluded: number
    }
    recordActionsPosition?:
        | 'before_cells'
        | 'before_columns'
        | 'after_columns'
        | 'after_cells'
        | 'after_content'
    recordActionsAlignment?: Alignment
    recordActionsColumnLabel?: TextContent
    filters: SchemaComponent[]
    filtersLayout?:
        | 'dropdown'
        | 'modal'
        | 'above_content'
        | 'above_content_collapsible'
        | 'below_content'
        | 'before_content'
        | 'before_content_collapsible'
        | 'after_content'
        | 'after_content_collapsible'
        | 'hidden'
    filtersFormColumns?: Responsive<ColumnCount>
    filtersTriggerAction?: PreparedProps<ActionTriggerProps> & {
        modal?: PreparedProps<ModalProps>
    }
    deferredFilters?: boolean
    hiddenFilterIndicators?: boolean
    filterForms?: Record<string, SchemaComponent[]>
    filterDrafts?: Record<string, FormValue>
    appliedFilters?: Record<string, FormValue>
    filterIndicatorCounts?: Record<string, number>
    filterIndicators?: {
        filter: string
        label: string
        removable: boolean
        removeField: string | null
        color: string | null
    }[]
    groups?: { id: string; label: string }[]
    /** The applied grouping ID, or an empty string for no grouping. */
    grouping?: string
    groupingDirection?: 'asc' | 'desc'
    collapsible?: true
    collapsedGroupsByDefault?: true
    titlePrefixedWithLabel?: false
    groupingSettingsHidden?: true
    groupingDirectionSettingHidden?: true
    groupingSettingsInDropdownOnDesktop?: true
    groupRecordsTriggerAction?: ActionTriggerProps
    /** The page row comes first, then all records. Either may be absent. */
    summaries?: { page?: TableSummary; all?: TableSummary }
    /** One per group on the page that ends on it (or every group on the page with `summariesInHeader`). Match a group by `id` and `key` against `records[].group`, never by title. */
    groupSummaries?: (TableSummary & { id: string; key: string | null })[]
    summariesInHeader?: true
    /** Grouped table that shows only each group's summary row, with `heading` as the group title, and no records. `records` is empty; don't show the empty state while `groupSummaries` has entries. Pagination counts groups. */
    groupsOnly?: true
    /** Additional sort choices that have no matching column. */
    sorts?: { name: string; label: string }[]
    /** The requested column or named sort, or `null` to use the server's default order. */
    sort: string | null
    direction: 'asc' | 'desc'
    /** The position used to reload the current cursor page. */
    cursor?: string
    perPage: number
    /** An empty list disables pagination. */
    paginationPageOptions: number[]
    /** On an empty `getRecords` response, the slot rendered against the current form state. */
    emptyState?: SchemaComponent[]
    /** Header, footer and action slots refreshed with the records. */
    layoutSlots?: SchemaComponent[]
    hasRecordUrl: boolean
}

export interface EditableColumnProps {
    disabled: boolean
    tooltip?: string
    extraAttributes?: ExtraAttributes
    extraInputAttributes?: ExtraAttributes
}

export interface CheckboxColumnProps extends EditableColumnProps {
    state: boolean
}

/**
 * A single select that saves its row when changed. Remote options come from the
 * table's `searchTableColumnOptions` method for the row, as a select field's
 * `search` or `optionsPage` method would return them.
 */
export interface SelectColumnProps
    extends
        EditableColumnProps,
        Pick<
            SelectFieldProps,
            | 'placeholder'
            | 'native'
            | 'loadingPlaceholder'
            | 'searchable'
            | 'searchesServer'
            | 'searchesPages'
            | 'options'
            | 'optionLabels'
            | 'searchDebounce'
            | 'optionsLimit'
            | 'searchLabels'
            | 'searchValues'
            | 'wrapOptionLabels'
            | 'selectablePlaceholder'
            | 'noOptionsMessage'
            | 'noSearchResultsMessage'
            | 'searchPrompt'
            | 'searchingMessage'
        > {
    state: string | null
}

/**
 * A cell's value, or with a `null` state, its list of `items`. Text settings
 * are sent only when they differ from their defaults.
 */
export interface TextColumnProps extends TextColumnItem {
    items?: TextColumnItem[]
    /** Shown while the cell has no value. */
    placeholder?: string
    /** Defaults to `before`. */
    iconPosition?: 'before' | 'after'
    badge?: boolean
    size?: TextSize
    weight?: FontWeight
    fontFamily?: 'sans' | 'serif' | 'mono'
    /** @minimum 1 */
    lineClamp?: number
    /** Defaults to `false`. */
    wrap?: boolean
    /** Sanitizes the text and renders it as HTML. */
    html?: boolean
    /** Converts the text from Markdown before sanitizing it. Comes with `html`. */
    markdown?: boolean
    copyable?: boolean
    /** Sent while copying is on. */
    copyMessage?: string
    /** Puts each item on its own line even when bullets are off. */
    listWithLineBreaks?: boolean
    bulleted?: boolean
    /**
     * Shows only this many items until the user expands the list.
     * @minimum 1
     */
    limitList?: number
    /**
     * How many items the server left out of an already shortened list.
     * @minimum 1
     */
    moreListItemsCount?: number
    /** Smaller text above the value. */
    descriptionAbove?: TextContent
    /** Smaller text below the value. */
    descriptionBelow?: TextContent
}

/** A cell's color, or with a `null` state, its list of `items`. */
export interface ColorColumnProps extends ColorColumnItem {
    items?: ColorColumnItem[]
    /** Shown while the cell has no value. */
    placeholder?: string
    /** Shown over the placeholder. */
    emptyTooltip?: string
    /** Lets the swatches wrap onto more lines. Defaults to `false`. */
    wrap?: boolean
}

/**
 * One swatch of a `color-column`. The value is plain text, which the browser
 * paints only when it is a literal CSS color.
 */
export interface ColorColumnItem {
    state: string | null
    tooltip?: string
    copyable?: boolean
    /** Sent while copying is on. */
    copyMessage?: string
    /** Copied instead of the value. */
    copyableState?: string
}

/**
 * One displayed value of a `text-column`. A plain value arrives as it is;
 * a formatted one arrives as its text.
 */
export interface TextColumnItem {
    state: TextContent | number | boolean | null
    prefix?: string
    suffix?: string
    /** Localize already rounded, ungrouped decimal text in the browser. */
    numberLocale?: string
    /** ISO 4217 code for a localized monetary amount. */
    currency?: string
    /** Copied instead of the displayed plain text and affixes. */
    copyableState?: string
    color?: Color
    icon?: string
    iconColor?: Color
    tooltip?: string
}

/**
 * A cell's icons, one for each value it displays. Without items, the cell
 * shows its `placeholder` when it has no value, and nothing when every icon is hidden.
 */
export interface IconColumnProps {
    items: IconColumnItem[]
    /** Shown while the cell has no value. */
    placeholder?: string
    /** Defaults to `false`. */
    wrap?: boolean
    listWithLineBreaks?: boolean
}

/**
 * One icon. A boolean item's `state` is its truth, and the browser supplies
 * the check or cross, `success` or `danger` color and "Yes" or "No" it leaves
 * out. Other items send their text, which names the icon unless it has a tooltip.
 */
export interface IconColumnItem {
    state: string | number | boolean
    boolean?: boolean
    icon?: string
    color?: Color
    size?: IconSize
    tooltip?: string
}

/**
 * Images the server resolved for one cell. With no items, the cell displays
 * its placeholder, or only the count of images a limit hides.
 */
export interface ImageColumnProps {
    items: ImageColumnItem[]
    /** Shown while the cell has no image. */
    placeholder?: string
    /** Shown over the placeholder. */
    emptyTooltip?: string
    imageWidth?: number | string
    /** Defaults to `2.5rem`, or `2rem` when stacked. */
    imageHeight?: number | string
    circular?: boolean
    square?: boolean
    stacked?: boolean
    /** Defaults to `false`. */
    wrap?: boolean
    /**
     * The number of images the limit hides, shown after the images.
     * @minimum 1
     */
    limitedRemainingCount?: number
    limitedRemainingTextTooltip?: string
}

export interface ImageColumnItem {
    /** The image source, which may be a short-lived signed URL. */
    src: string
    /** Meaningful alternative text, or empty text for a decorative image. */
    alt: string
    tooltip?: string
    extraImgAttributes?: ExtraAttributes
}

export interface InboxProps {
    extraAttributes?: ExtraAttributes
}

export interface InboxItemProps {
    title: string
    assignee: {
        type: 'person' | 'group'
        id: string
        label: string
        mine: boolean
    } | null
    extraAttributes?: ExtraAttributes
}

/** The first page of Joined, or the page returned by `getDiscussions`. */
export interface CollaborationCenterProps {
    extraAttributes?: ExtraAttributes
    counts: {
        joined: number
        following: number
        unread: number
        mentions: number
    }
    items: {
        title: string
        /** The original timeline URL, including the message fragment when available. */
        url: string
        /** A plain-text excerpt, or `null` for a discussion without messages. */
        preview: string | null
        occurredAt: string | null
        read: boolean
    }[]
}

/** The `props` of an `unordered-list`. Each component in its `schema` is one item. */
export interface UnorderedListProps {
    extraAttributes?: ExtraAttributes
    /** The bullet size, independent of the content of each item. */
    size: TextSize | null
}

/** The `props` of a `form` component. Its fields are in its `schema`. */
export interface FormProps {
    extraAttributes?: ExtraAttributes
    /** Each field's initial value, by state path, such as `address.city`. */
    state: Record<string, FormValue>
    /** Opaque proof of the state loaded for editing. Sent on queued writes and draft refreshes. */
    editBaseline?: string
    /** The values `editBaseline` holds, when the form opens with a different draft in `state`. */
    baselineState?: Record<string, FormValue>
    /** The form owns its subscription so a refresh cannot replace the editor. */
    realtime?: RealtimeSubscription
    /** Refresh the surrounding page after saving or refreshing this record. */
    refreshPage?: true
    submitActionLabel: string | null
    /** The popup after a successful submission, with the success status unless it sets one. Absent means none. */
    successNotification?: Notification
    /** The popup when validation fails or a failure has no reason, with the danger status unless it sets one. */
    failureNotification?: Notification
    /** Send named controls only on submit, with the encoded form key in `X-Filament-Form`. */
    submitDirectly?: true
    /** Send a fresh `arguments.requestId` for each intentional submission. */
    requiresRequestId?: true
    /** Start the next draft after a resetting submission from the returned `submitted` values, not the opening ones. */
    usesFreshDefaults?: true
    /** Absent when structural edits need a server render. */
    localItems?: LocalItems
}

/** Local collection operations and reusable rows. Never part of submitted state. */
export interface LocalItems {
    /** Maximum number of items across the form, including nested items. */
    limit: number
    /** Absolute collection paths, with `__fi__` in place of each enclosing item key. */
    fields: Record<
        string,
        {
            limit: number
            /** Most the browser can do: create from defaults, copy a row,
             * move/remove existing rows, reorder only, or just count them toward the limit. */
            mode: 'create' | 'copy' | 'existing' | 'reorder' | 'server'
            /** How many empty items a new surrounding item starts this collection with. */
            defaultItems?: number
        }
    >
    /** Hidden nodes retain the corresponding live subtree without templating it. */
    schema?: SchemaComponent[]
    state?: Record<string, FormValue>
}

/**
 * A field's value: any JSON value, such as text, a select's chosen value or
 * values, a repeater's item keys in order, a custom field's number, or
 * nothing.
 */
export type FormValue =
    | string
    | number
    | boolean
    | null
    | FormValue[]
    | { [key: string]: FormValue }

export interface TimelineEntry {
    id: string
    /** UTC ISO 8601 timestamp with six fractional digits. */
    occurredAt: string
    data: Record<string, FormValue>
}

export interface TimelineSourcePage {
    key: string
    type: string
    /** Source-specific props. `realtime` refreshes the source after a change, through its `authorizeRealtime` method. */
    props: Record<string, FormValue> & { realtime?: RealtimeSubscription }
    entries: TimelineEntry[]
    nextCursor: string | null
}

export interface TimelineProps {
    sources: TimelineSourcePage[]
    disabled?: boolean
}

/**
 * An approval request's `data` in an `approvals` or `history` timeline source.
 * The `filament:approval-requested` notification refreshes the `approvals` source.
 */
export interface ApprovalTimelineEntryData {
    /** The label of the action that needs approval. */
    action: string
    /** For recovery requests, the original entry's ID in the same `history` source. */
    recoveryOf?: string
    /** `null` when the requester no longer exists. */
    requester: string | null
    /** An agent made the request on the requester's behalf. */
    agent?: true
    status: 'pending' | 'approved' | 'rejected' | 'changesRequested'
    /** A newer request replaced this one, which keeps its decision but no longer authorizes the action. */
    superseded: boolean
    /** Only the inputs this viewer may read. Empty when the reviewer applies changes. */
    input: { name: string; label: string; value: FormValue }[]
    /** Present when the reviewer applies changes, even if no fields are visible. */
    fields?: {
        name: string
        label: string
        original: FormValue
        suggested: FormValue
        /** The value the reviewer applied. A `null` value means the field was cleared. */
        reviewed?: FormValue
        current: FormValue
    }[]
    /** Changes to fields the viewer can't read. */
    hiddenFields?: number
    /** `null` before a decision, or when the reviewer no longer exists. */
    reviewer: string | null
    decidedAt: string | null
    explanation: string | null
    /** How the approved run ended, or `null` before it runs. */
    outcome:
        | 'unknown'
        | 'accepted'
        | 'success'
        | 'partialSuccess'
        | 'failure'
        | 'halt'
        | 'cancel'
        | null
    /** Reject or request changes, or approve if the requester runs the action. */
    canDecide: boolean
    /** Approve and apply changes in the `applyApproval` surface or the recovery dialog. */
    canApply?: boolean
    /** Run the approved request after confirmation, using `recover` for recovery requests. */
    canRun: boolean
    /** The action's confirmation, when the requester can run it. */
    confirmation?: Pick<
        ModalProps,
        'heading' | 'description' | 'submitActionLabel' | 'cancelActionLabel'
    > & { color?: string | null }
}

/** The retained values a viewer may restore, checked again on confirmation. */
export interface HistoryRecoveryPreview {
    token: string
    /** Omitted for a direct restore. */
    approval?: 'request' | 'run' | 'apply'
    fields: {
        name: string
        label: string
        current: FormValue
        previous: FormValue
        conflict: boolean
    }[]
}

/** The `props` that every field sends, whatever its type. */
/** A hint beside a field's or entry's label, sent only when set. Its actions render in the `hintActions` slot. */
export interface HintProps {
    hint?: string | null
    /** A Heroicon name, or a custom icon's name. */
    hintIcon?: string | null
    hintIconTooltip?: string | null
    /** The color of the hint and its icon. */
    hintColor?: Color
}

export interface FieldProps extends HintProps {
    name: string
    /** Untrusted selector at `<name>.<item>.{itemIdentity}`. `type` is reserved for repeatable block types. */
    itemIdentity?: string
    label: string
    helperText: string | null
    required: boolean
    disabled: boolean
    /**
     * How a live field sends its changes at once, through its form's
     * `afterStateUpdated` method, which runs the pending hooks and renders the
     * form again; `null` for a field that isn't live. `debounce` is in
     * milliseconds, and `null` leaves it to the field.
     */
    live: { onBlur: boolean; debounce: LiveDebounce | null } | null
    /**
     * HTML attributes for the field's input element, by attribute name, sent
     * only when there are some. `true` adds an attribute without a value. The
     * field's own attributes win, except `class` and `aria-describedby`, which join, and event
     * handler attributes are ignored.
     */
    extraInputAttributes?: ExtraAttributes
    /** HTML attributes for the field's outer element, such as a text input's input wrapper. */
    extraAttributes?: ExtraAttributes
    /** HTML attributes for the field wrapper around the label and content. */
    extraFieldWrapperAttributes?: ExtraAttributes
    /** Whether the label shows the required mark; follows `required` when absent. */
    markedAsRequired?: boolean
    /** Hides the label visually, keeping it for screen readers. */
    hiddenLabel?: boolean
    /** Shows the label beside the content instead of above it. */
    inlineLabel?: boolean
    /** Focuses the field's control when the page loads. */
    autofocus?: boolean
    /** Renders the field's validation messages as HTML, which the browser sanitizes. */
    allowHtmlValidationMessages?: boolean
}

/**
 * HTML attributes by name, sent only when there are some. `true` adds an
 * attribute without a value. A component's own attributes win, except
 * `class`, which joins them, and event handler attributes are ignored.
 */
export interface ExtraAttributes {
    [name: string]: string | true
}

/**
 * Milliseconds. A configured delay of zero is sent as `null`.
 * @minimum 1
 * @asType integer
 */
export type LiveDebounce = number

/**
 * @minimum 1
 * @asType integer
 */
export type TextInputLength = number

/**
 * @exclusiveMinimum 0
 */
export type TextInputStep = number

/**
 * S3 multipart part size in kilobytes, only for direct uploads.
 * @minimum 5120
 * @maximum 5242880
 * @asType integer
 */
export type UploadChunkSize = number

/**
 * A file size in kilobytes.
 * @minimum 1
 * @asType integer
 */
export type UploadFileSize = number

/** The `props` of a `file-upload` component. Only references and optional display names enter form state. */
export interface FileUploadFieldProps extends FieldProps {
    /** Absolute key of the page action that accepts uploads without the modal's form state. */
    uploadTarget?: string
    /** Downloadable CSV text, including its byte order mark. */
    exampleCsv?: string
    direct: boolean
    acceptedFileTypes: string[]
    mimeTypeMap: Record<string, string>
    /** Without a minimum, any nonempty file passes. */
    minSize: UploadFileSize | null
    maxSize: UploadFileSize
    chunkSize: UploadChunkSize | null
    fetchFileInformation: boolean
    multiple: boolean
    minFiles: number
    maxFiles: number
    maxParallelUploads: number
    withFileNames: boolean
    reorderable: boolean
    deletable: boolean
    pasteable: boolean
    previewable: boolean
    openable: boolean
    downloadable: boolean
    /** Lists files in rows by default. */
    panelLayout: 'grid' | null
    /** Shows one file as a compact circle. */
    avatar: boolean
    placeholder: string | null
    uploadingMessage: string | null
    uploadFailedMessage: string | null
    /** The browser processes images only when this is set. */
    image: FileUploadImage | null
}

/** Image transforms run before transfer. Ratios are width divided by height. */
export interface FileUploadImage {
    imageEditor: boolean
    /** Masks the editor's crop as a circle, cropping 1:1. */
    circleCropper: boolean
    /** Lets the editor convert a local SVG to PNG before uploading. */
    editableSvgs: boolean
    /** Applies EXIF orientation before cropping or resizing. */
    orientImagesFromExif: boolean
    /** The ratio the browser crops to or prompts for, and the editor's first ratio. */
    imageAspectRatio: number | null
    automaticallyCropImagesToAspectRatio: boolean
    automaticallyOpenImageEditorForAspectRatio: boolean
    /** Ratios the editor offers; `null` offers a free crop. */
    imageEditorAspectRatioOptions: (number | null)[]
    automaticallyResizeImagesMode: 'contain' | 'cover' | 'force'
    automaticallyResizeImagesToWidth: number | null
    automaticallyResizeImagesToHeight: number | null
    automaticallyUpscaleImagesWhenResizing: boolean
    imageEditorEmptyFillColor: string | null
}

/** Text and icons shown before and after a field's input. */
export interface AffixProps {
    /** Text before the input, which isn't part of the value. */
    prefix: string | null
    /** Text after the input, which isn't part of the value. */
    suffix: string | null
    /** An icon name before the input. */
    prefixIcon: string | null
    /** An icon name after the input. */
    suffixIcon: string | null
    /** The prefix icon's color, `gray` by default. */
    prefixIconColor: Color
    /** The suffix icon's color, `gray` by default. */
    suffixIconColor: Color
    /** Shows the prefix inside the input, without a divider. */
    inlinePrefix: boolean
    /** Shows the suffix inside the input, without a divider. */
    inlineSuffix: boolean
}

interface PickerProps extends FieldProps, AffixProps {
    placeholder: string | null
    readOnly: boolean
    date: boolean
    time: boolean
    seconds: boolean
    minDate: string | null
    maxDate: string | null
}

/** The `props` of a `date-range-picker`. Both endpoints and day limits are inclusive. */
export interface DateRangePickerFieldProps extends CustomPickerProps {
    displayValue: { start: string; end: string } | null
    minDays: number | null
    maxDays: number | null
    presets: DateRangePreset[]
}

/** A shortcut relative to the browser's current date or a labeled pair of ISO dates. */
export type DateRangePreset =
    | 'today'
    | 'yesterday'
    | 'weekToDate'
    | 'pastSevenDays'
    | 'pastThirtyDays'
    | 'monthToDate'
    | 'previousMonth'
    | 'yearToDate'
    | { label: string; start: string; end: string }

interface CustomPickerProps extends PickerProps {
    native: false
    locale: string
    displayText: string | null
    firstDayOfWeek: number
    disabledDates: string[]
    defaultFocusedDate: string | null
    closeOnDateSelection: boolean
    hoursStep: number
    minutesStep: number
    secondsStep: number
    loadingPlaceholder: string | null
    extraTriggerAttributes?: ExtraAttributes
}

/** The `props` of a `date-time-picker`, including date-only and time-only fields. */
export type DateTimePickerFieldProps =
    | (PickerProps & {
          native: true
          datalist: string[]
          step: number | string | null
      })
    | (CustomPickerProps & { displayValue: string | null })

/** A color users can choose in a color picker, saved exactly as written. */
export interface ColorPickerPreset {
    color: string
    /** The name shown on hover and read by screen readers. */
    label: string
}

/**
 * The `props` of a `color-picker` component. Its state is the color as text,
 * written in `format`, or `null`. The server doesn't check the format unless
 * the application adds a rule.
 */
export interface ColorPickerFieldProps extends FieldProps, AffixProps {
    format: 'hex' | 'hsl' | 'rgb' | 'rgba'
    placeholder: string | null
    readOnly: boolean
    hasStateCleanup?: boolean
    presetColors: ColorPickerPreset[]
    /** Whether the panel can pick a color from the screen, in browsers that support it. */
    eyeDropper: boolean
    copyable: boolean
    copyMessage: string
    /** Trusted HTML shown while the picker loads. */
    loadingPlaceholder: string | null
}

export interface ToolbarButtonGroup {
    label: string
    buttons: string[]
    icon?: string
    textualButtons?: boolean
    extraAttributes?: ExtraAttributes
}

export interface RichEditorTool {
    name: string
    label: string
    icon?: string
    iconAlias?: string
    action?: string
    activeKey?: string
    activeOptions?: Record<string, unknown>
    toggle?: boolean
    disabledWhenNotActive?: boolean
    activeStyling?: boolean
    hiddenLabel?: boolean
    extraAttributes?: ExtraAttributes
}

/** The `props` of a `rich-editor` component. */
export interface RichEditorFieldProps extends FieldProps {
    placeholder: string | null
    loadingPlaceholder: string
    linkProtocols: string[]
    minHeight: string | null
    maxHeight: string | null
    stickyToolbar: boolean
    stickyPanels?: boolean
    activePanel?: string | null
    customBlocks?: {
        label: string
        blocks: {
            id: string
            label: string
            icon: string | null
            action?: string
            confirmationOnly?: boolean
        }[]
    }[]
    customBlocksGrid?: boolean
    searchableCustomBlocks?: boolean
    minimalCustomBlockControls?: boolean
    mergeTags?: { id: string; label: string }[]
    noMergeTagSearchResultsMessage?: TextContent
    mentions?: {
        triggerCharacter: string
        items: { id: string; label: string }[]
        isSearchable: boolean
        hasDynamicLabels?: boolean
        extraAttributes?: ExtraAttributes
        noOptionsMessage: string
        noSearchResultsMessage: string
        searchPrompt: string
        searchingMessage: string
    }[]
    toolbarButtons: (string | ToolbarButtonGroup)[][]
    floatingToolbars: {
        node: string
        buttons: (string | ToolbarButtonGroup)[]
    }[]
    textColors: Record<string, { color: string; darkColor: string }>
    fileAttachments?: {
        enabled: boolean
        resizableImages: boolean
        uploadingFileMessage: string
        previews?: Record<string, string>
        acceptedFileTypes: string[]
        minSize: number | null
        maxSize: number
        direct: boolean
        chunkSize: UploadChunkSize | null
    }
    tools?: RichEditorTool[]
    extensions?: string[]
}

/** The `props` of a `textarea` component. */
export interface TextareaFieldProps extends FieldProps {
    placeholder: string | null
    /** Let the server clean up the raw text before applying length limits. */
    hasStateCleanup?: boolean
    maxLength: TextInputLength | null
    minLength: TextInputLength | null
    autocomplete: string | null
    readOnly: boolean
    /** Initial rows, or the minimum while autosizing. Defaults to two. */
    rows: number | null
    cols: number | null
    autosize: boolean
    grammarlyDisabled: boolean
}

/** The `props` of a `tags-input` component, whose value is a list of tags. */
export interface TagsInputFieldProps extends FieldProps, AffixProps {
    placeholder: string | null
    readOnly: boolean
    /** Tags to suggest while typing. Tags already added aren't suggested. */
    suggestions: string[]
    /** `KeyboardEvent.key` names that finish a tag besides Enter, such as `,` or `Tab`. */
    splitKeys: string[]
    /** Text shown before each tag, which isn't part of the value. */
    tagPrefix: string | null
    /** Text shown after each tag, which isn't part of the value. */
    tagSuffix: string | null
    color: Color
    reorderable: boolean
    /** Trusted HTML shown while the tags input loads, instead of its tags and placeholder. */
    loadingPlaceholder: string | null
}

/** The `props` of a `text-input` component. */
export interface TextInputFieldProps extends FieldProps, AffixProps {
    /**
     * What the input holds. `numeric` and `integer` hold a number, or `null`
     * while empty, instead of text, and step by `step` within `minValue` and
     * `maxValue`.
     */
    type: 'email' | 'integer' | 'numeric' | 'password' | 'tel' | 'text' | 'url'
    placeholder: string | null
    /** Let the server clean up the raw text before applying length limits. */
    hasStateCleanup?: boolean
    /**
     * Formats the text as the user types, or `null` for none. A `numeric` or
     * `integer` input with a mask holds text, which the server converts.
     */
    mask: TextInputMask | null
    /** The most Unicode code points the input takes, or `null` for no limit. */
    maxLength: TextInputLength | null
    /** The fewest Unicode code points the input needs, or `null` for no minimum. */
    minLength: TextInputLength | null
    /** The `inputmode` attribute, such as `decimal`, or `null` for the type's own keyboard. */
    inputMode: string | null
    /** The `autocomplete` attribute, such as `off` or `email`, or `null` to leave it to the browser. */
    autocomplete: string | null
    /** The `autocapitalize` attribute, such as `off` or `words`, or `null` to leave it to the browser. */
    autocapitalize: string | null
    /** Whether the user can focus and copy the value but not change it. It's still submitted. */
    readOnly: boolean
    /**
     * Values the browser suggests as the user types, through a `<datalist>`.
     * The user can still enter any other value, and the server doesn't
     * validate against them. Empty for none.
     */
    datalist: string[]
    /**
     * Whether a `password` input has a button that reveals and hides what the
     * user types, which a disabled field disables.
     */
    revealable: boolean
    /** Enables copying the displayed text, excluding affixes; concealed passwords cannot be copied. */
    copyable?: boolean
    /** The text shown and announced after copying, `Copied` unless the developer sets another. */
    copyMessage?: string
    /** The lowest number a `numeric` or `integer` input accepts, or `null` for none. */
    minValue: number | null
    /** The highest number a `numeric` or `integer` input accepts, or `null` for none. */
    maxValue: number | null
    /**
     * How far a `numeric` or `integer` input steps, counted from `minValue`,
     * or from 0 without one. Its value must land on a step. `null` for none:
     * an `integer` input then steps by 1, and a `numeric` input takes any
     * decimal and has no step buttons.
     */
    step: TextInputStep | null
}

/**
 * A pattern such as `(999) 999-9999`, where `9` takes a digit, `a` a letter
 * and `*` either, and other characters are added as the user reaches them.
 * Or a dynamic mask the frontend registers by `name`, which works out the
 * pattern from what the user has typed and receives `arguments`, such as the
 * built-in `money` mask's `decimalSeparator`, `thousandsSeparator` and
 * `precision`.
 */
export type TextInputMask =
    string | { name: string; arguments?: Record<string, unknown> }

/** The `props` of a `checkbox` component. Its state is `true` or `false`. */
export interface CheckboxFieldProps extends FieldProps {
    /** Shows the label beside the box instead of above it. `inlineLabel` takes precedence. */
    inline: boolean
}

/** The `props` of a `toggle` component, an on/off switch. Its state is `true` or `false`. */
export interface ToggleFieldProps extends FieldProps {
    /** Shows the label beside the switch instead of above it. `inlineLabel` takes precedence. */
    inline: boolean
    /** An icon name shown in the switch while it's on. */
    onIcon: string | null
    /** An icon name shown in the switch while it's off. */
    offIcon: string | null
    /** The switch's color while it's on, `primary` by default. */
    onColor: Color
    /** The switch's color while it's off. `null`, the default, draws a light neutral track. */
    offColor: Color | null
}

/** The `props` of a `radio` component. Its state is one option value or `null`. */
export interface RadioFieldProps extends FieldProps {
    options: SelectOption[]
    /** Supporting text keyed by option value. */
    descriptions: Record<string, TextContent>
    inline: boolean
    cards: boolean
    columns?: Responsive<ColumnCount>
    gridDirection?: 'column' | 'row'
}

/**
 * The `props` of a `checkbox-list` component. Its state is a list of option
 * values, or `null` while a relationship has more options than it can list.
 */
export interface CheckboxListFieldProps extends FieldProps {
    options: SelectOption[]
    /** Supporting text keyed by option value. */
    descriptions: Record<string, TextContent>
    columns?: Responsive<ColumnCount>
    gridDirection?: 'column' | 'row'
    /** Whether a search input filters the options by label and description, ignoring case and accents. */
    searchable: boolean
    /** The search input's placeholder and accessible name. `null` keeps the English text, as for the message below. */
    searchPrompt: string | null
    /** Shown when no option matches the search. */
    noSearchResultsMessage: string | null
    /** Whether buttons check or uncheck every enabled option the search shows. */
    bulkToggleable: boolean
    /** The fewest values the field accepts, or `null` for no minimum. The server checks the count on submit. */
    minItems: SelectItemCount | null
    /**
     * The most values the field accepts, or `null` for no maximum. At the
     * maximum, unchecked options can't be checked. The server checks the count on submit.
     */
    maxItems: SelectItemCount | null
}

/**
 * The `props` of a `toggle-buttons` component. Its state is one option value
 * or `null`, or a list of values when `multiple`.
 */
export interface ToggleButtonsFieldProps extends FieldProps {
    options: SelectOption[]
    /** Button colors keyed by option value. Options without one use `primary`. */
    colors: Record<string, Color>
    /** Icon names or aliases keyed by option value. */
    icons: Record<string, string>
    /** Tooltips keyed by option value. A disabled option with a tooltip stays focusable to show it. */
    tooltips: Record<string, string>
    multiple: boolean
    /** Shows the buttons in a row instead of `columns`. */
    inline: boolean
    /** Joins the buttons into one segmented row. */
    grouped: boolean
    /** Stretches the buttons across the field's width. */
    fullWidth: boolean
    /** Shows only icons, keeping each label as the button's accessible name. */
    hiddenButtonLabels: boolean
    size: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
    columns?: Responsive<ColumnCount>
    gridDirection?: 'column' | 'row'
}

/** One option of a select, radio group, checkbox list or toggle buttons. */
export interface SelectOption {
    value: string
    label: TextContent
    description?: TextContent
    disabled?: boolean
}

/** Options shown together under a label. Groups don't nest. */
export interface SelectOptionGroup {
    label: string
    options: SelectOption[]
}

/** The `modalTableSelect` field reads a table on open and rechecks its selection on confirmation. */
export interface ModalTableSelectFieldProps extends FieldProps {
    multiple: boolean
    placeholder: string | null
    optionLabels: Record<string, TextContent>
    badge: boolean
    badgeColor: Color | null
    selectAction?: ActionTriggerProps
    modal?: ModalProps
}

/** The `props` of a `select` component. */
export interface SelectFieldProps extends FieldProps, AffixProps {
    placeholder: string | null
    /** Use the browser's single select when the options don't require the enhanced control. */
    native: boolean
    /** Text in place of the chosen option or placeholder while the enhanced control loads. */
    loadingPlaceholder: string | null
    /** Retain the query when leaving the list to create or edit an option. */
    managesOptions?: boolean
    multiple: boolean
    /** Whether the user can filter the options by typing. */
    searchable: boolean
    /** Whether a server method supplies options instead of local filtering. */
    searchesServer: boolean
    /** Whether `optionsPage` loads options on open and on search, with null for browsing. */
    searchesPages?: boolean
    /** The full local list, or the initial options shown while a server search is empty. */
    options: (SelectOption | SelectOptionGroup)[]
    /** Labels of chosen values, using the ID itself for unresolved remote choices. */
    optionLabels: Record<string, TextContent>
    /** How long typing must pause before a server search runs. */
    searchDebounce: SelectSearchDebounce
    /**
     * The most matching options the list shows while the user can filter
     * it, per page for paginated searches. Chosen values keep their labels.
     */
    optionsLimit: SelectOptionsLimit
    /** Whether filtering `options` matches their labels, ignoring case and accents. */
    searchLabels: boolean
    /** Whether filtering `options` matches their values, ignoring case and accents. */
    searchValues: boolean
    /** Whether long option labels wrap onto more lines instead of being truncated. */
    wrapOptionLabels: boolean
    /**
     * The fewest values a multiple select accepts, or `null` for no minimum.
     * The server checks the count on submit; a single select ignores it.
     */
    minItems: SelectItemCount | null
    /**
     * The most values a multiple select accepts, or `null` for no maximum.
     * At the maximum, the options not chosen can't be chosen. The server
     * checks the count on submit; a single select ignores it.
     */
    maxItems: SelectItemCount | null
    /** Shown in the list at `maxItems`, in which `:count` is the maximum. */
    maxItemsMessage: string | null
    /**
     * Whether a single select has a button that returns it to nothing
     * chosen. Clearing a required select still fails on submit.
     */
    selectablePlaceholder: boolean
    /** Shown when the select has no options. `null` keeps the English text, as for each message and label below. */
    noOptionsMessage: string | null
    /** Shown when no option matches the search. */
    noSearchResultsMessage: string | null
    /** Shown before the user types when there are no initial options. */
    searchPrompt: string | null
    /** Shown while a server search loads. */
    searchingMessage: string | null
}

/**
 * Milliseconds.
 * @minimum 0
 * @asType integer
 */
export type SelectSearchDebounce = number

/**
 * @minimum 1
 * @asType integer
 */
export type SelectOptionsLimit = number

/**
 * @minimum 1
 * @asType integer
 */
export type SelectItemCount = number

/** A table filter holding a nested group of rules, or `null` when inactive. */
export interface RuleBuilderProps extends FieldProps {
    /** Counts individual rules across all groups. */
    maxRules: number
    /** The outer group has depth one. */
    maxNestingDepth: number
    constraints: {
        name: string
        label: string
        group: string | null
        icon: string | null
        operators: {
            name: string
            label: string
            inverseLabel: string
            schema: SchemaComponent[]
            defaults: Record<string, FormValue>
        }[]
    }[]
}

/**
 * The `props` of a `repeater` component. Its value is its item keys in order,
 * and its `schema` holds a `repeater-item` for each, whose fields' state paths
 * follow the repeater's and the item's key, such as `members.k3f9.name`. Its
 * writing methods change the items: `add` with `{}`, or `{ after }` to add an
 * item right after another, `delete` and `clone` with `{ item }`, and
 * `reorder` with `{ items }`, which holds every key once. The server checks
 * button permissions when handling these methods. Non-live repeaters can
 * apply equivalent edits locally when the form supplies `localItems`.
 */
export interface RepeaterFieldProps extends FieldProps {
    /** An empty string uses “Add to” and the current expression-driven field label. */
    addActionLabel: string
    /** Whether the user can add items. */
    addable: boolean
    /** Whether items can be cloned, unless an item's own `cloneable` says otherwise. */
    cloneable: boolean
    /** Whether the user can reorder the items. */
    reorderable: boolean
    /** Whether the user can drag items to reorder them, with hidden move buttons for keyboard users. */
    reorderableWithDragAndDrop: boolean
    /** Whether each item shows move up and move down buttons. */
    reorderableWithButtons: boolean
    /** Whether the user can add an item between two others, with `add` and `{ after }`. */
    addBetween: boolean
    /** The label of the buttons that add an item between two others. */
    addBetweenActionLabel: string
    /** Where the add button sits under the items. */
    addActionAlignment: Alignment
    /** The fewest and most items the form accepts. The add and clone buttons hide at the maximum. */
    minItems: number | null
    maxItems: number | null
    /** Whether the user can collapse and expand items, which stays in the browser. */
    collapsible: boolean
    /** Whether items start collapsed. */
    collapsed: boolean
    /** Whether each item's header shows its position. */
    itemNumbers: boolean
    /** Whether items have a header for their label and actions. */
    itemHeaders: boolean
    /** Whether a long item label is cut short on one line. */
    truncateItemLabel: boolean
    /** Text shown between items, or null for none. */
    labelBetweenItems: string | null
    /** Whether a table repeater uses less padding. */
    compact: boolean
    /** Columns of items at each breakpoint, when the items sit in a grid. */
    grid?: Record<string, number>
    /** Whether each item holds one field, shown beside its actions where space allows, without its label. */
    simple: boolean
    /** One heading per immediate component in the item schema, excluding the actions. */
    table?: TableColumn[]
}

/** A collection of typed blocks. The picker supplies `block` to the add action. */
export interface BuilderFieldProps extends RepeaterFieldProps {
    /** Only the blocks the user can currently add, in picker order. */
    blocks: {
        name: string
        label: string
        icon: string | null
        group: string | null
    }[]
    blockLabels: boolean
    blockPreviews: boolean
    interactiveBlockPreviews: boolean
    searchable: boolean
    searchPrompt: string
    noSearchResultsMessage: string
    blockPickerColumns: Record<string, number>
    blockPickerWidth: string | null
}

/**
 * The `props` of a `key-value` component, which edits named values in a table.
 * As with a repeater, its value is its row keys in order, its `schema` holds a
 * `repeater-item` for each row, and `add`, `delete` and `reorder` change the
 * rows. Each row holds a `text-input` at `key` and a `key-value-input` at `value`.
 */
export interface KeyValueFieldProps extends FieldProps {
    /** The columns' headings, which also name each row's inputs. */
    keyLabel: string
    valueLabel: string
    addActionLabel: string
    deleteActionLabel: string
    reorderActionLabel: string
    /** Whether the user can add rows. */
    addable: boolean
    /** Whether the user can reorder the rows. */
    reorderable: boolean
}

/**
 * The `props` of a `key-value-input` component, the value of one `key-value`
 * row. An untouched number, boolean or `null` keeps its type, and typing
 * replaces it with text.
 */
export interface KeyValueInputFieldProps extends FieldProps {
    placeholder: string | null
    /** Whether the user can focus and copy the value but not change it. It's still submitted. */
    readOnly: boolean
}

export interface CollectionItemProps {
    [key: string]: unknown
    /** @pattern ^[a-zA-Z0-9_-]{1,64}$ */
    item: string
}

/**
 * The `props` of a `repeater-item` component: its key in its repeater, and
 * whether the user can delete it, allowed when left out, whether the user
 * can clone it, which follows the repeater's `cloneable` when left out, and
 * its label. Copies start without record selectors.
 */
export interface RepeaterItemProps extends CollectionItemProps {
    deletable?: boolean
    cloneable?: boolean
    /** The item's label from `itemLabel()`, or null when it has none. */
    label?: string | null
}

/** A keyed block with a `type` selector and fields under `<name>.<item>.data`. */
export interface BuilderItemProps extends RepeaterItemProps {
    icon: string | null
    /** A registered component name, or null to render the fields inline. */
    preview: string | null
    /** An invisible block retains its data and its key in the collection. */
    visible: boolean
}

/** Settings and viewer state for a discussion, including one with no messages. */
export type DiscussionProps = {
    scope: string
    /** Identifies the agent available for this participant and discussion. */
    agent?: string
    readOnly: boolean
    replyable: boolean
    resolvable: boolean
    mentionable: boolean
    following: boolean
    resolved: boolean
}

/** A message after checking the current audience for names and mentions. */
export type DiscussionMessage = {
    author: string | null
    agent?: true
    body: string
    replyTo: string | null
    mentions: string[]
    read: boolean
}
