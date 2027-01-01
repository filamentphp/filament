package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

// Record contains a key and the attributes allowed for this read.
type Record struct {
	Key            any            `json:"key"`
	Attributes     map[string]any `json:"attributes"`
	ReadIdentifier string         `json:"readIdentifier,omitempty"`
	Group          *RecordGroup   `json:"group,omitempty"`
}

// ResourceReader lets a panel look up resources for different model types by slug.
type ResourceReader interface {
	ActionSource
	AuthorizeViewAny(ctx context.Context) error
	CanViewAny(ctx context.Context) (bool, error)
	AuthorizeCreate(ctx context.Context) error
	HasPage(name string) bool
	URL() *ResourceURL
	Find(ctx context.Context, key any, only ...string) (*Record, error)
	Paginate(ctx context.Context, options ...ListOptions) (*RecordPage, error)
	resourceAPI() API
	apiReader() ResourceReader
	validateAPIAttributes(ctx *Context, only []string) error
	resourceDataSource() DataSource
	recordTitleAttribute() string
	prepareGlobalSearch(context.Context) (*globalSearchResource, error)
	readData(ctx context.Context, source DataSource, request dataRequest) (any, error)
	apiActions() actionRegistry
	checkReadIdentifiers(location) []error
	checkFilters(location) []error
	embeddedTable() *Table
	tabBadges(ctx *Context, table *Table) (map[string]string, error)
	hasList(name string) bool
	hasDefaultList() bool
	backingSource() *DataSource
	hasDeclaredAttributes() bool
	resourceLabels() (singular, plural string)
	apiWritableProperties(ctx *Context, api API, create bool) (map[string]any, error)
	openAPIOperation(ctx context.Context, api API, endpoint apiRoute, path string) (map[string]any, error)
	openAPIRecordProperties(ctx context.Context, api API) (map[string]any, error)
	hasReadIdentifier() bool
	inspectionFacts(*inspectionRun, *inspectionPlacements) map[string]any
	inspectPolicy(run *inspectionRun, ability resourceAbility) map[string]any
	registeredActions() actionRegistry
	paginate(ctx context.Context, read listRead, options ...ListOptions) (*RecordPage, *resolvedList, error)
	resourceSlug() string
	actionRecordSource
	actionRelationship(string) *parentRelationship
	parentForActions() *parentRelationship
	resourcePages() ([]*Page, error)
	resolvePageRecord(*Context) (any, error)
	authorizeRecordPage(*Context) error
	recordSubNavigation(ctx *Context, current *Page) ([]*navigationItem, error)
	navigationIcon() string
	recordPageKey(*Context, string) (string, error)
	registerPanel(*Panel)
	verifiedTenant(context.Context) (*identifiedTenant, error)
	parentRegistration() *ParentResourceRegistration
	verifiedParent(context.Context) (any, error)
	parentPivotValues(ctx context.Context, recordKeys []any) (map[string]map[string]any, error)
	lookupParent(ctx context.Context, request routeLookup, param string, key any) (any, error)
	parentRecordTitle(ctx context.Context, record any) (string, error)
	breadcrumbLabel() string
	checkParent(*Panel) error
	canViewAnyWithoutParent(context.Context) (bool, error)
	resourcePanels() []*Panel
	tenantScopedModel() reflect.Type
	participantChecks() (reflect.Type, map[string]*participantAuthorization)
	listOwner(*Panel) (reflect.Type, db.Field, error)
	sourceBacked() bool
}

// Resource scopes reads and action lookups to the current caller.
type Resource[T any] struct {
	actionRegistry
	source              *DataSource
	actionDefinitions   []RegisteredAction
	parent              *ParentResourceRegistration
	slug                string
	panels              []*Panel
	pages               map[string]*Page
	relations           []Relation
	modelLabel          string
	pluralModelLabel    string
	breadcrumb          string
	titleCaseModelLabel bool
	navigation          pageNavigation
	subNavigation       []any
	subNavigationUsing  func(*Context, *T) ([]any, error)
	errorNotifications  errorNotifications
	protectsEditors     bool
	agent               agentRegistration
	isScopedToTenant    bool
	ownership           string
	key                 db.Field
	keyType             reflect.Type
	modifiers           []func(context.Context, *model.Builder[T]) *model.Builder[T]
	form                *Schema
	infolist            *Schema
	authorizeCreate     func(context.Context) error
	authorizeReorder    func(context.Context) error
	authorizeResource   func(context.Context) error
	authorizeRecord     func(context.Context, *T) error
	authorizeEdit       func(context.Context, *T) error
	authorizeDelete     func(context.Context, *T) error
	authorizeReplicate  func(context.Context, *T) error
	participants        map[string]*participantAuthorization
	version             func(context.Context, *T) (string, error)
	attributes          func(context.Context) ([]ResourceAttribute, error)
	attributesUsing     bool
	attributesAreCases  bool
	relationships       func(context.Context) ([]Relationship, error)
	relationshipsUsing  bool
	table               *Table
	list                *RecordList
	lists               map[string]*RecordList
	api                 API
	titleAttribute      string
	dataSource          DataSource
	globalSearch        resourceGlobalSearch
}

// NewResource starts with an unscoped query and a default list, returning keys only.
func NewResource[T any]() *Resource[T] {
	key, keyType := modelKey[T]()
	resource := newResource[T](str.Plural(str.Kebab(reflect.TypeFor[T]().Name())))
	resource.key, resource.keyType = key, keyType

	return resource
}

func newResource[T any](slug string) *Resource[T] {
	return &Resource[T]{
		slug:                slug,
		titleCaseModelLabel: true,
		navigation:          pageNavigation{navigationSort: -1},
		isScopedToTenant:    true,
		list:                NewRecordList(),
		api:                 *NewAPI().Enabled(false),
		dataSource:          *NewDataSource().Enabled(false),
		globalSearch:        resourceGlobalSearch{limit: 50, split: true},
	}
}

// Slug replaces the plural, kebab-case model name used by [Panel.Resource].
func (r *Resource[T]) Slug(slug string) *Resource[T] {
	if len(r.panels) > 0 {
		panic("filament: set the resource slug before registering it on a panel")
	}
	r.slug = slug

	return r
}

// WithoutSlug restores the slug inferred from the model name.
func (r *Resource[T]) WithoutSlug() *Resource[T] {
	if r.source != nil {
		return r.Slug(r.source.name)
	}

	return r.Slug(str.Plural(str.Kebab(reflect.TypeFor[T]().Name())))
}

// ScopeToTenant sets whether this resource belongs to the tenant. Pass false for shared records.
func (r *Resource[T]) ScopeToTenant(condition bool) *Resource[T] {
	r.isScopedToTenant = condition

	return r
}

// TenantOwnershipRelationshipName overrides the model's ownership relationship for this resource.
func (r *Resource[T]) TenantOwnershipRelationshipName(name string) *Resource[T] {
	r.ownership = db.ColumnName(name)

	return r
}

// WithoutTenantOwnershipRelationshipName restores the model's ownership relationship.
func (r *Resource[T]) WithoutTenantOwnershipRelationshipName() *Resource[T] {
	return r.TenantOwnershipRelationshipName("")
}

// ModifyQueryUsing adds a restriction to every lookup and list. Use the
// verified caller in ctx, not filter values, to determine access.
func (r *Resource[T]) ModifyQueryUsing(modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *Resource[T] {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	r.modifiers = append(r.modifiers, modify)

	return r
}

// AuthorizeResourceUsing replaces the check before each lookup and list.
func (r *Resource[T]) AuthorizeResourceUsing(authorize func(ctx context.Context) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeResourceUsing takes a callback, not nil")
	}
	r.authorizeResource = authorize

	return r
}

// AuthorizeRecordUsing checks lookups and source rows. Scope model lists with ModifyQueryUsing.
func (r *Resource[T]) AuthorizeRecordUsing(authorize func(ctx context.Context, record *T) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeRecordUsing takes a callback, not nil")
	}
	r.authorizeRecord = authorize

	return r
}

// AuthorizeViewAny returns the resource check's original denial or failure.
func (r *Resource[T]) AuthorizeViewAny(ctx context.Context) error {
	if _, err := r.verifiedTenant(ctx); err != nil {
		return err
	}
	// A nested resource needs an accessible parent before anything else about it.
	if _, err := r.verifiedParent(ctx); err != nil {
		return err
	}
	if r.authorizeResource == nil {
		return nil
	}

	return r.authorizeResource(ctx)
}

// CanViewAny reports whether the caller may access the resource.
func (r *Resource[T]) CanViewAny(ctx context.Context) (bool, error) {
	return resourceAllowed(r.AuthorizeViewAny(ctx))
}

// The API document describes a nested resource's routes without naming a parent.
func (r *Resource[T]) canViewAnyWithoutParent(ctx context.Context) (bool, error) {
	if _, err := r.verifiedTenant(ctx); err != nil {
		return false, err
	}
	if r.authorizeResource == nil {
		return true, nil
	}

	return resourceAllowed(r.authorizeResource(ctx))
}

// AuthorizeView checks a loaded record independently of the resource check and query.
func (r *Resource[T]) AuthorizeView(ctx context.Context, record *T) error {
	if r.authorizeRecord == nil {
		return nil
	}

	return r.authorizeRecord(ctx, record)
}

// CanView reports whether a loaded record passes the record check.
func (r *Resource[T]) CanView(ctx context.Context, record *T) (bool, error) {
	return resourceAllowed(r.AuthorizeView(ctx, record))
}

// AuthorizeEditUsing replaces the update policy, independently of read access.
func (r *Resource[T]) AuthorizeEditUsing(authorize func(context.Context, *T) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeEditUsing takes a callback, not nil")
	}
	r.authorizeEdit = authorize

	return r
}

// AuthorizeEdit returns the update policy's original denial or failure for a loaded record.
func (r *Resource[T]) AuthorizeEdit(ctx context.Context, record *T) error {
	if r.source != nil && !r.source.supports(abilityEdit) {
		return auth.Allow(false)
	}
	if r.authorizeEdit == nil {
		return nil
	}

	return r.authorizeEdit(ctx, record)
}

// CanEdit reports whether a loaded record passes the update policy.
func (r *Resource[T]) CanEdit(ctx context.Context, record *T) (bool, error) {
	return resourceAllowed(r.AuthorizeEdit(ctx, record))
}

// AuthorizeDeleteUsing replaces the delete policy, independently of read access.
func (r *Resource[T]) AuthorizeDeleteUsing(authorize func(context.Context, *T) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeDeleteUsing takes a callback, not nil")
	}
	r.authorizeDelete = authorize

	return r
}

// AuthorizeDelete returns the policy's original denial or failure for a loaded record.
func (r *Resource[T]) AuthorizeDelete(ctx context.Context, record *T) error {
	if r.source != nil && !r.source.supports(abilityDelete) {
		return auth.Allow(false)
	}
	if r.authorizeDelete == nil {
		return nil
	}

	return r.authorizeDelete(ctx, record)
}

// CanDelete reports whether a loaded record passes the delete policy.
func (r *Resource[T]) CanDelete(ctx context.Context, record *T) (bool, error) {
	return resourceAllowed(r.AuthorizeDelete(ctx, record))
}

// Attributes declares the cases, attributes or groups available for reads and API writes.
// An empty declaration allows keys alone on reads and no submitted attributes on writes.
func (r *Resource[T]) Attributes[V []HasAttribute | []ResourceAttribute | func(context.Context) ([]ResourceAttribute, error)](attributes V) *Resource[T] {
	_, r.attributesAreCases = any(attributes).([]HasAttribute)
	switch value := any(attributes).(type) {
	case []HasAttribute:
		r.attributes, r.attributesUsing = resourceSetting[[]ResourceAttribute](attributesFromCases(value)), false
	case []ResourceAttribute:
		r.attributes, r.attributesUsing = resourceSetting[[]ResourceAttribute](slices.Clone(value)), false
	case func(context.Context) ([]ResourceAttribute, error):
		if value == nil {
			panic("filament: Attributes takes a callback, not nil")
		}
		r.attributes, r.attributesUsing = value, true
	}

	return r
}

// WithoutAttributes restores table defaults for direct reads and removes
// the declaration required to register API reads, creation and updates.
func (r *Resource[T]) WithoutAttributes() *Resource[T] {
	if r.source != nil && r.source.attributes != nil {
		return r.Attributes(r.source.attributes)
	}
	r.attributes, r.attributesUsing, r.attributesAreCases = nil, false, false

	return r
}

// Table supplies defaults for direct and table reads, never the API.
func (r *Resource[T]) Table(table *Table) *Resource[T] {
	table.validateResourceDefinition()
	r.table = table

	return r
}

// GetTable returns a copy of [Resource.Table] that displays the default list.
// See [Resource.GetTableForList].
func (r *Resource[T]) GetTable() *Table {
	return r.GetTableForList("")
}

func (r *Resource[T]) embeddedTable() *Table {
	if r.list == nil || r.table == nil || len(r.table.columns) == 0 || r.source != nil && !r.source.supportsLists() {
		return nil
	}

	return r.GetTable()
}

// GetTableForList returns a copy of [Resource.Table] that displays a named
// list, with the list's settings as its defaults. Its default key is the slug
// followed by a colon and the list name, such as "projects:open", or the slug
// alone for the default list. Its query reads the list's records through the
// resource registered with this slug on the request's panel, so that panel's
// restrictions and tenancy apply. The read fails if that resource is for
// another model.
func (r *Resource[T]) GetTableForList(name string) *Table {
	definition := r.listDefinition(name)
	if definition == nil {
		panic("filament: unknown resource list")
	}
	table := NewTable()
	if r.table != nil {
		table = r.table.clone()
	}
	if !table.keySet {
		key := r.slug
		if name != "" {
			key += ":" + name
		}
		table.ComponentBase.Key(key)
	}
	table.pluralModelLabel = r.pluralLabel()
	table.actionSource = func(*Context) actionRecordSource { return r }
	if r.source == nil {
		table.defaults = *definition
		// The registered resource's conditions apply in the query instead.
		table.defaults.conditions = nil
	}
	slug := r.slug
	table.list = &tableList{slug: slug, name: name, paginationMode: definition.paginationMode}
	table.checkFilters = checkFilterModels[T]
	table.reorderPolicy = func(ctx *Context) error {
		resource, err := registeredResource[T](ctx, slug)
		if err != nil {
			return err
		}

		return resource.AuthorizeReorder(ctx)
	}

	table.resource = func(ctx *Context) (ResourceReader, error) {
		resource, err := registeredResource[T](ctx, slug)
		if err != nil {
			return nil, err
		}
		if resource.source != r.source {
			return nil, errors.New("filament: the table belongs to a different data source")
		}

		return resource, resource.AuthorizeViewAny(ctx)
	}
	table.query = func(ctx *Context, read listRead, request ListOptions) (*RecordPage, *resolvedList, error) {
		registered, err := table.resource(ctx)
		if err != nil {
			return nil, nil, err
		}
		resource := registered.(*Resource[T])
		listName := read.table.listName(read.tab)
		if resource.source != nil {
			request.List = listName
			if read.key != "" {
				request.Page, request.Cursor = 1, ""
			}

			return resource.sourcePage(ctx, read, request)
		}
		list := resource.listDefinition(listName)
		if list == nil {
			return nil, nil, errors.New("filament: unknown resource list")
		}

		if read.tab != nil {
			selected := *read.table
			selected.defaults = *selected.defaults.withDefaults(list)
			selected.defaults.conditions = nil
			read.table = &selected
		}

		return tablePage(ctx, nil, resource, list, resource.tableOnly(listName, list), read, request)
	}

	return table
}

func (r *Resource[T]) tableOnly(name string, list *RecordList) []string {
	if r.list != nil && r.list.only != nil || r.lists[name] != nil && r.lists[name].only != nil {
		return list.only
	}

	return nil
}

func (r *RecordList) modifiersForTab(tab *ListTab) []any {
	if tab != nil && tab.modify != nil {
		return append(slices.Clip(r.modifiers), tab.modify)
	}

	return r.modifiers
}

func (r *Resource[T]) tableQuery(ctx context.Context, list *RecordList, tab *ListTab, mode PaginationMode) (*model.Builder[T], error) {
	query, err := r.query(ctx, nil, list.modifiersForTab(tab), mode)
	if err != nil {
		return nil, err
	}

	return applyListConditions(ctx, query, list.conditions)
}

func (r *Resource[T]) tabBadges(ctx *Context, table *Table) (map[string]string, error) {
	if r.source != nil {
		return nil, errors.New("filament: list tab badges require a model-backed resource table")
	}
	badges := map[string]string{}
	for _, tab := range table.tabs {
		enabled, err := tab.hasBadge.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if !enabled {
			continue
		}
		list := r.listDefinition(tab.list)
		if list == nil {
			return nil, errors.New("filament: unknown resource list")
		}
		query, err := r.tableQuery(ctx, list, tab, PaginationModeDefault)
		if err != nil {
			return nil, err
		}
		count, err := table.tabCount(ctx, query, &resolvedList{mode: PaginationModeDefault}, r.key.Column)
		if err != nil {
			return nil, err
		}
		badges[tab.key] = strconv.Itoa(count)
	}

	return badges, nil
}

func registeredResource[T any](ctx *Context, slug string) (*Resource[T], error) {
	registered, err := memoOf(ctx).panel.Resource(slug)
	if err != nil {
		return nil, err
	}
	resource, ok := registered.(*Resource[T])
	if !ok {
		return nil, fmt.Errorf("filament: the panel's %q resource isn't for the %s model this table belongs to", slug, reflect.TypeFor[T]())
	}

	return resource, nil
}

// List replaces the default list that named lists inherit from.
func (r *Resource[T]) List(list *RecordList) *Resource[T] {
	if list == nil {
		panic("filament: use WithoutList to remove the default list")
	}
	r.list = list

	return r
}

// WithoutList removes the default list and its settings, keeping named lists.
func (r *Resource[T]) WithoutList() *Resource[T] {
	r.list = nil

	return r
}

// Lists replaces all named lists, leaving the default list unchanged.
func (r *Resource[T]) Lists(lists map[string]*RecordList) *Resource[T] {
	for name, list := range lists {
		if name == "" || list == nil {
			panic("filament: each named list needs a non-empty name and a record list")
		}
	}
	r.lists = maps.Clone(lists)

	return r
}

// Find looks up a model by primary key, independently of any list. Pass column
// names to narrow the readable attributes. An absent, out-of-scope or denied
// record returns nil without an error.
func (r *Resource[T]) Find(ctx context.Context, key any, only ...string) (*Record, error) {
	if r.source != nil {
		record, err := r.findSourceRecord(ctx, key, true)
		if err != nil || record == nil {
			return nil, err
		}

		return r.projectSourceRecord(ctx, record, only)
	}
	record, err := r.findViewableRecord(ctx, key)
	if err != nil || record == nil {
		return nil, err
	}

	fields, _, err := r.fields(ctx, only, nil)
	if err != nil {
		return nil, err
	}
	result, err := projectModel(ctx, *record, r.key, fields)
	if err != nil {
		return nil, err
	}
	result.ReadIdentifier, err = r.readIdentifier(ctx, record)
	if err != nil {
		return nil, err
	}

	return &result, nil
}

func (r *Resource[T]) findViewableRecord(ctx context.Context, key any) (*T, error) {
	return r.viewableRecord(ctx, key, false)
}

func (r *Resource[T]) viewableRecord(ctx context.Context, key any, lock bool) (*T, error) {
	if allowed, err := r.CanViewAny(ctx); err != nil || !allowed {
		return nil, err
	}

	record, err := r.findModel(ctx, key, lock)
	if _, missing := errors.AsType[*db.NotFoundError](err); missing {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	if allowed, err := r.CanView(ctx, &record); err != nil || !allowed {
		return nil, err
	}

	return &record, nil
}

// Paginate loads the requested page using the list's pagination mode.
func (r *Resource[T]) Paginate(ctx context.Context, options ...ListOptions) (*RecordPage, error) {
	page, _, err := r.paginate(ctx, listRead{}, options...)

	return page, err
}

// Summarize calculates summaries of every record a list matches, such as for
// a widget, keyed by ID. The options choose the list, filters and searches.
func (r *Resource[T]) Summarize(ctx context.Context, ids []string, options ...ListOptions) (map[string]any, error) {
	if r.source != nil {
		return nil, errSourceSummaries
	}
	if err := r.AuthorizeViewAny(ctx); err != nil {
		return nil, err
	}
	selection, err := r.resolveList(ctx, listRead{summarize: true}, options...)
	if err != nil {
		return nil, err
	}
	query, err := r.query(ctx, nil, selection.definition.modifiers, selection.mode)
	if err != nil {
		return nil, err
	}
	if query, err = selection.pageQuery(ctx, query, r.key.Column); err != nil {
		return nil, err
	}
	selection.summaries = &summaryPlan{}
	if selection.summaries.entries, err = selection.summaryEntries(ctx, nil, ids, nil); err != nil {
		return nil, err
	}
	for _, id := range ids {
		if !slices.ContainsFunc(selection.summaries.entries, func(entry summaryEntry) bool { return entry.id == id }) {
			return nil, InvalidSelection("summaries")
		}
	}
	summaries, err := bindSummaries(ctx, selection, query)
	if err != nil || summaries == nil {
		return map[string]any{}, err
	}

	return summaries.all(ctx, ids)
}

func (r *Resource[T]) paginate(ctx context.Context, read listRead, options ...ListOptions) (*RecordPage, *resolvedList, error) {
	if err := r.AuthorizeViewAny(ctx); err != nil {
		return nil, nil, err
	}
	if r.source != nil {
		return r.sourcePage(ctx, read, options...)
	}

	selection, err := r.resolveList(ctx, read, options...)
	if err != nil {
		return nil, nil, err
	}

	query, err := r.query(ctx, nil, selection.definition.modifiers, selection.mode)
	if err != nil {
		return nil, nil, err
	}

	return paginateModels(ctx, query, r.key, selection, selection.fields, r)
}

func paginateModels[T any](ctx context.Context, query *model.Builder[T], key db.Field, selection *resolvedList, output map[string]resourceField, resource *Resource[T]) (*RecordPage, *resolvedList, error) {
	query, err := selection.pageQuery(ctx, query, key.Column)
	if err != nil {
		return nil, nil, err
	}
	summaries, err := bindSummaries(ctx, selection, query)
	if err != nil {
		return nil, nil, err
	}
	if summaries != nil && summaries.groupsOnly {
		page, err := summaries.groupsOnlyPage(ctx, selection, func(records []any) ([]Record, error) {
			models, err := query.Reorder().WhereIn(key.Column, records).Get(ctx)
			if err != nil {
				return nil, err
			}

			return projectModels(ctx, models, key, selection, output, resource)
		})

		return page, selection, err
	}

	var page *RecordPage
	if selection.mode != PaginationModeDefault {
		page, err = uncountedModels(ctx, query, key, selection, output, resource)
	} else {
		page, err = countedModels(ctx, query, key, selection, output, resource)
	}
	if err != nil {
		return nil, nil, err
	}

	return page, selection, summaries.finish(ctx, selection, page)
}

func countedModels[T any](ctx context.Context, query *model.Builder[T], key db.Field, selection *resolvedList, output map[string]resourceField, resource *Resource[T]) (*RecordPage, error) {
	pageNumber := pagination.Page{Number: selection.options.Page, Size: selection.options.PerPage}
	fields := selection.groupInputs(output)
	var err error
	var results *pagination.Paginator[T]
	if resource != nil && resource.version == nil && !checksRecords(fields) {
		results, err = query.Select(readColumns(key.Column, fields)...).Paginate[T](ctx, pageNumber)
	} else {
		// Preserve application eager loads, connections and complete version
		// inputs, and give attribute checks the whole record.
		results, err = query.Paginate(ctx, pageNumber)
	}
	if err != nil {
		return nil, err
	}

	page := results.Map(func(record T) Record {
		if err != nil {
			return Record{}
		}
		var item Record
		item, err = selection.projectRow(ctx, record, key, fields, resource)
		if resource != nil && err == nil {
			item.ReadIdentifier, err = resource.readIdentifier(ctx, &record)
		}

		return item
	})
	if err != nil {
		return nil, err
	}
	if selection.grouping != nil {
		if err := loadRelated(ctx, results.Items(), page.Items(), fields); err != nil {
			return nil, err
		}
		if err := selection.describeGroups(ctx, page.Items(), output); err != nil {
			return nil, err
		}
	}

	return countedPage(page, selection), nil
}

func (r *Resource[T]) resolveList(ctx context.Context, read listRead, options ...ListOptions) (*resolvedList, error) {
	var request ListOptions
	if len(options) == 1 {
		request = options[0]
	}
	if r.source != nil && len(options) <= 1 {
		return r.resolveSourceList(ctx, read, request)
	}
	definition := r.listDefinition(request.List)
	if len(options) > 1 || definition == nil {
		return nil, errors.New("filament: unknown resource list")
	}
	declared, named := r.list, r.lists[request.List]
	definition, read, err := definition.withOverride(ctx, read, declared, named)
	if err != nil {
		return nil, err
	}

	var fields, summaryFields map[string]resourceField
	var denied map[string]bool
	if read.offered != nil {
		fields = maps.Clone(read.offered)
		// A data source ignores the selection a list infers from the table.
		if declared != nil && declared.only != nil || named != nil && named.only != nil {
			maps.DeleteFunc(fields, func(name string, _ resourceField) bool { return !slices.Contains(definition.only, name) })
		}
		denied, err = deniedWithoutRecord(ctx, fields)
	} else {
		// Excluded display aliases need not be model columns. Keep the source
		// default sort long enough to validate it, resolving its callback once.
		only := read.only
		if only != nil && definition.sort != nil {
			column, err := definition.sort(ctx)
			if err != nil {
				return nil, err
			}
			resolved := *definition
			resolved.sort = resourceSetting[string](column)
			definition = &resolved
			only = append(slices.Clone(only), column)
		}
		read.declared = map[string]bool{}
		definitions, attributeErr := r.attributeDefinitions(ctx, read.declared)
		if attributeErr != nil {
			return nil, attributeErr
		}
		projection := intersectAllowed(definition.only, only)
		fields, denied, err = r.readFields(ctx, projection, definitions)
		if err == nil && (read.fromAPI || read.summarize) {
			// Dotted names never reach records, but a summary may total a readable to-one value.
			var names []string
			for _, summary := range definition.summarizers {
				if strings.Contains(summary.attribute, ".") && !slices.Contains(names, summary.attribute) {
					names = append(names, summary.attribute)
				}
			}
			// Check them as group inputs are checked, against a table's own columns.
			switch {
			case len(names) == 0:
			case r.table != nil:
				summaryFields, err = r.groupingFields(ctx, names, r.tableOnly(request.List, definition), definitions, r.table)
			default:
				summaryFields, err = r.groupingFields(ctx, names, projection, definitions, nil)
			}
		}
		read.groupFields = func(names []string) (map[string]resourceField, error) {
			if r.table != nil {
				return r.groupingFields(ctx, names, r.tableOnly(request.List, definition), definitions, r.table)
			}
			// Reuse the decisions for fields already considered for this projection.
			extra := slices.DeleteFunc(names, func(name string) bool {
				return r.attributes != nil && !strings.Contains(name, ".")
			})
			inputs, err := r.groupingFields(ctx, extra, definition.only, definitions, nil)
			if err != nil {
				return nil, err
			}
			maps.Copy(inputs, fields)

			return inputs, nil
		}
	}
	if err != nil {
		return nil, err
	}
	if r.table != nil && declared != nil {
		read.sortColumns = r.table.columns
	}
	read.denied = denied
	read.checkModel = checkFilterModels[T]
	read.modelColumn = persistenceColumn[T]

	selection, err := definition.resolve(ctx, request, fields, read)
	if err == nil {
		selection.summaryFields = summaryFields
	}
	if err == nil && read.summaries != nil {
		var ids []string
		for _, scope := range summaryScopes {
			ids = append(ids, read.summaries[scope]...)
		}
		selection.summaries = &summaryPlan{request: read.summaries}
		selection.summaries.entries, err = selection.summaryEntries(ctx, nil, ids, nil)
	}
	if err == nil && selection.mode == PaginationModeCursor {
		channel := "resource"
		if read.fromAPI {
			channel = "api"
		} else if read.offered != nil {
			channel = "data"
		}
		selection.source = []string{channel, r.slug}
	}

	return selection, err
}

// Named lists inherit the default list, which inherits the table's settings.
func (r *Resource[T]) listDefinition(name string) *RecordList {
	definition := r.list
	if r.source != nil {
		if !r.source.supportsLists() {
			return nil
		}
		if definition != nil {
			definition = definition.withDefaults(cmp.Or(r.source.list, NewRecordList()))
		} else if name != "" {
			definition = r.source.list
		}
	} else if definition != nil && r.table != nil {
		r.table.validateResourceDefinition()
		defaults := r.table.defaults
		if r.table.columns != nil {
			defaults.only = make([]string, 0, len(r.table.columns))
			for attribute := range r.table.bindings {
				defaults.only = append(defaults.only, attribute.name)
			}
		}
		definition = definition.withDefaults(&defaults)
	}
	if name == "" {
		return definition
	}
	named := r.lists[name]
	if named != nil && definition != nil {
		named = named.withDefaults(definition)
	}

	return named
}

// Filters a callback returns are checked when the list resolves instead.
func (r *Resource[T]) checkFilters(at location) []error {
	lists := []*RecordList{r.list}
	if r.table != nil {
		lists = append(lists, &r.table.defaults)
	}
	for _, name := range slices.Sorted(maps.Keys(r.lists)) {
		lists = append(lists, r.lists[name])
	}
	var problems []error
	for _, list := range lists {
		if list == nil {
			continue
		}
		if err := checkFilterModels[T](list.filters); err != nil {
			problems = append(problems, at.problem(strings.TrimPrefix(err.Error(), "filament: ")))
		}
	}

	return problems
}

func (r *Resource[T]) resourceSlug() string { return r.slug }

// A data source without a default list has no lists, as in its API.
func (r *Resource[T]) hasDefaultList() bool {
	return r.list != nil && (r.source == nil || r.source.supportsLists())
}

func (r *Resource[T]) backingSource() *DataSource { return r.source }

func (r *Resource[T]) hasDeclaredAttributes() bool { return r.attributes != nil }

func (r *Resource[T]) resourceLabels() (string, string) { return r.singularLabel(), r.pluralLabel() }

func (r *Resource[T]) resourceModel() reflect.Type { return reflect.TypeFor[T]() }

func (r *Resource[T]) resourcePanels() []*Panel { return r.panels }

func (r *Resource[T]) registerPanel(panel *Panel) { r.panels = append(r.panels, panel) }

func (r *Resource[T]) sourceBacked() bool { return r.source != nil }

func (r *Resource[T]) listOwner(panel *Panel) (reflect.Type, db.Field, error) {
	if r.source != nil {
		return nil, db.Field{}, errors.New("filament: use Poll or an explicit subject key for a data source")
	}
	record := reflect.TypeFor[T]()
	if !panel.HasTenancy() || !r.isScopedToTenant {
		return record, db.Field{}, nil
	}
	if record == panel.tenancy.model {
		return record, r.key, nil
	}
	ownership, err := ownershipFor[T](&identifiedTenant{panel: panel}, r.ownership)
	if err != nil {
		return nil, db.Field{}, err
	}
	if ownership.kind != "belongs_to" || (ownership.options["owner_key"] != "" && ownership.options["owner_key"] != panel.tenancy.keyColumn) {
		return nil, db.Field{}, errors.New("filament: automatic list updates require a direct tenant relationship to its primary key; use an explicit subject key instead")
	}
	field, err := persistenceColumn[T](cmp.Or(ownership.options["foreign_key"], ownership.name+"_id"))

	return record, field, err
}

func (r *Resource[T]) tenantScopedModel() reflect.Type {
	if !r.isScopedToTenant || r.source != nil {
		return nil
	}

	return reflect.TypeFor[T]()
}

func resourceSetting[T any](setting any) func(context.Context) (T, error) {
	if fixed, ok := setting.(T); ok {
		return func(context.Context) (T, error) { return fixed, nil }
	}
	callback := setting.(func(context.Context) (T, error))
	if callback == nil {
		panic("filament: expected a resource setting, not nil")
	}

	return callback
}

func resourceAllowed(err error) (bool, error) {
	if _, denied := errors.AsType[*auth.Denial](err); denied {
		return false, nil
	}

	return err == nil, err
}

// Shared record actions use the same tenant boundary without running read policies.
func (r *Resource[T]) verifiedTenant(ctx context.Context) (*identifiedTenant, error) {
	if r.source != nil && (len(r.modifiers) != 0 || r.relationships != nil || r.ownership != "" || r.globalSearch.enabled) {
		return nil, errors.New("filament: model query modifiers, relationships and global search cannot be applied to a data source")
	}
	if !r.isScopedToTenant || !slices.ContainsFunc(r.panels, (*Panel).HasTenancy) {
		return nil, nil
	}
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok && slices.Contains(r.panels, tenant.panel) {
		return tenant, nil
	}
	// A shared instance can also be registered on a panel without tenancy.
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo != nil && memo.panel != nil && !memo.panel.HasTenancy() && slices.Contains(r.panels, memo.panel) {
		return nil, nil
	}

	return nil, web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament-panels::resources/validation.tenant_required"))
}

func (r *Resource[T]) findModel(ctx context.Context, key any, lock bool) (T, error) {
	return r.recordsForActions().findModel(ctx, key, lock)
}

func (r *modelRecords[T]) findModel(ctx context.Context, key any, lock bool) (T, error) {
	var zero T
	value := reflect.ValueOf(key)
	if !keys.IsScalar(value.Kind()) && reflect.TypeOf(key) != r.keyType {
		return zero, errors.New("filament: expected a model key, integer or string")
	}
	// MySQL and MariaDB would otherwise compare a string key like "003" numerically with 3.
	if r.keyType.Kind() == reflect.String && value.Kind() != reflect.String {
		key = keys.String(value)
	}

	// Find parses string inputs into the native key type. A scope can't compare
	// the original text when a custom key may normalize it first.
	lookup := key
	if _, text := key.(string); text && r.keyType != reflect.TypeFor[string]() {
		lookup = nil
	}

	query, err := r.query(ctx, lookup)
	if err != nil {
		return zero, err
	}

	return r.findInQuery(ctx, query, key, lock)
}

func (r *Resource[T]) findInQuery(ctx context.Context, query *model.Builder[T], key any, lock bool) (T, error) {
	return r.recordsForActions().findInQuery(ctx, query, key, lock)
}

func (r *modelRecords[T]) findInQuery(ctx context.Context, query *model.Builder[T], key any, lock bool) (T, error) {
	if lock {
		// SQLite ignores FOR UPDATE. Reserve the writer before reading in a deferred transaction.
		if db.From(ctx).Dialect() == db.SQLite {
			if _, err := query.WhereRaw("0 = 1").Update(ctx, db.Values{r.key.Column: nil}); err != nil {
				var zero T

				return zero, err
			}
		}
		query = query.LockForUpdate()
	}

	return query.Find(ctx, key)
}

func (r *Resource[T]) tenantOwnership(ctx context.Context) (*tenantOwnership[T], error) {
	tenant, err := r.verifiedTenant(ctx)
	if err != nil || tenant == nil {
		return nil, err
	}

	return ownershipFor[T](tenant, r.ownership)
}

func (r *Resource[T]) query(ctx context.Context, lookup any, listModifiers []any, mode PaginationMode) (*model.Builder[T], error) {
	ownership, err := r.tenantOwnership(ctx)
	if err != nil {
		return nil, err
	}
	query := ownership.newQuery()
	parent, err := r.parentScope(ctx)
	if err != nil {
		return nil, err
	}
	if parent != nil {
		// Compare keys so the relationship's own constraints can't combine with the requested record's conditions.
		query = restrictQuery(query, parent, r.key.Column, mode)
	}
	for _, modify := range r.modifiers {
		scope := modify(ctx, ownership.newQuery())
		// Keep a single lookup from materializing every key in the scope on SQLite.
		if lookup != nil {
			scope = scope.WhereEq(r.key.Column, lookup)
		}
		query = restrictQuery(query, scope.Reorder().Select(r.key.Column), r.key.Column, mode)
	}
	for _, modifier := range listModifiers {
		modify, ok := modifier.(func(context.Context, *model.Builder[T]) *model.Builder[T])
		if !ok {
			return nil, errors.New("filament: list query must use the resource model")
		}
		query = restrictQuery(query, modify(ctx, ownership.newQuery()).Reorder().Select(r.key.Column), r.key.Column, mode)
	}

	return query, nil
}

// Intersect keys so a replacement builder, a raw OR or a join cannot
// discard earlier restrictions or repeat a record in the result.
func restrictQuery[T any](query *model.Builder[T], keys *db.Query, key string, mode PaginationMode) *model.Builder[T] {
	if mode == PaginationModeDefault {
		return query.WhereIn(key, keys)
	}

	return query.WhereExists(correlatedKeys[T](keys, key))
}

func correlatedKeys[T any](keys *db.Query, key string) *db.Query {
	alias := "filament_scope"
	table := modelTable[T]()
	if separator := strings.LastIndex(table, "."); separator >= 0 {
		table = table[separator+1:]
	}
	if strings.EqualFold(table, alias) {
		alias += "_keys"
	}

	// tenantquery:allow db.TableSub: Seek into the scoped keys without materializing the entire set before the page limit.
	return db.TableSub(keys, alias).WhereColumn(alias+"."+key, "=", modelTable[T]()+"."+key).SelectRaw("1")
}

func modelKey[T any]() (db.Field, reflect.Type) {
	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		panic(err)
	}

	return db.Field{Column: keyColumn[T](key), Index: key.Index}, key.Type
}

type resourceField struct {
	db.Field
	attribute  *Attribute
	order      int
	columnType reflect.Type
	related    *relatedRead
	// key marks the model's key, which gets no inferred query builder constraint.
	key bool
}

func nilResourceDefinition(definition any) bool {
	value := reflect.ValueOf(definition)

	return !value.IsValid() || value.Kind() == reflect.Pointer && value.IsNil()
}

func (r *Resource[T]) fields(ctx context.Context, only []string, declared map[string]bool) (map[string]resourceField, map[string]bool, error) {
	definitions, err := r.attributeDefinitions(ctx, declared)
	if err != nil {
		return nil, nil, err
	}

	return r.readFields(ctx, only, definitions)
}

func (r *Resource[T]) readFields(ctx context.Context, only []string, definitions attributeDefinitions) (map[string]resourceField, map[string]bool, error) {
	attributes, err := definitions.readable(ctx, only)
	if err != nil {
		return nil, nil, err
	}

	// Dotted names authorize display, never record or API reads.
	attributes, denied, err := viewableWithoutRecord(ctx, slices.DeleteFunc(attributes, func(attribute *Attribute) bool {
		return strings.Contains(attribute.name, ".")
	}))
	if err != nil {
		return nil, nil, err
	}
	fields, err := r.modelFields(ctx, attributes)

	return fields, denied, err
}

func (r *Resource[T]) readableAttributes(ctx context.Context, only []string) ([]*Attribute, error) {
	return r.selectAttributes(ctx, only, nil)
}

func (r *Resource[T]) selectAttributes(ctx context.Context, only []string, declared map[string]bool) ([]*Attribute, error) {
	definitions, err := r.attributeDefinitions(ctx, declared)
	if err != nil {
		return nil, err
	}

	return definitions.readable(ctx, only)
}

func (r *Resource[T]) attributeDefinitions(ctx context.Context, declared map[string]bool) (attributeDefinitions, error) {
	if r == nil {
		return nil, nil
	}
	var attributes []ResourceAttribute
	if r.attributes != nil {
		var err error
		attributes, err = r.attributes(ctx)
		if err != nil {
			return nil, err
		}
	} else if r.table != nil {
		attributes = r.table.boundAttributes()
	}

	return r.source.resolveAttributes(ctx, attributes, declared, true)
}

func readableDefinitions(ctx context.Context, attributes []ResourceAttribute, only []string, declared map[string]bool) ([]*Attribute, error) {
	definitions, err := resolveAttributeGroups(ctx, attributes, declared, true)
	if err != nil {
		return nil, err
	}

	return definitions.readable(ctx, only)
}

type attributeDefinitions []*Attribute

// Tables check bindings before they know which cells need additional attributes.
// Resolve the groups once for both checks.
func resolveAttributeGroups(ctx context.Context, attributes []ResourceAttribute, declared map[string]bool, read bool) (attributeDefinitions, error) {
	var definitions attributeDefinitions
	if declared == nil {
		declared = map[string]bool{}
	}
	for _, definition := range attributes {
		if nilResourceDefinition(definition) {
			return nil, errors.New("filament: expected a resource attribute or group")
		}
		members, allowed, err := definition.members(ctx, read)
		if err != nil {
			return nil, err
		}
		for _, attribute := range members {
			if attribute == nil || attribute.name == "" || declared[attribute.name] {
				return nil, errors.New("filament: resource attributes need unique, non-empty names")
			}
			declared[attribute.name] = true
			if allowed {
				definitions = append(definitions, attribute)
			}
		}
	}

	return definitions, nil
}

func (d attributeDefinitions) readable(ctx context.Context, only []string) ([]*Attribute, error) {
	var readableAttributes []*Attribute
	for _, attribute := range d {
		if only != nil && !slices.Contains(only, attribute.name) {
			continue
		}
		readable, err := isReadable(ctx, attribute.readable, attribute.readableUsing)
		if err != nil {
			return nil, err
		}
		if readable {
			readableAttributes = append(readableAttributes, attribute)
		}
	}

	return readableAttributes, nil
}

// deniedWithoutRecord removes the fields whose attributes the caller may not
// view without a record, as [viewableWithoutRecord] does, and returns their names.
func deniedWithoutRecord(ctx context.Context, fields map[string]resourceField) (map[string]bool, error) {
	attributes := make([]*Attribute, 0, len(fields))
	for _, field := range fields {
		if field.attribute != nil {
			attributes = append(attributes, field.attribute)
		}
	}
	_, denied, err := viewableWithoutRecord(ctx, attributes)
	maps.DeleteFunc(fields, func(name string, _ resourceField) bool { return denied[name] })

	return denied, err
}

// viewableWithoutRecord leaves out the attributes the caller may not view
// without a record, which a list or document may not use at all, and also
// returns their names.
func viewableWithoutRecord(ctx context.Context, attributes []*Attribute) ([]*Attribute, map[string]bool, error) {
	denied := map[string]bool{}
	viewable := make([]*Attribute, 0, len(attributes))
	for _, attribute := range attributes {
		allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, nil))
		if err != nil {
			return nil, nil, err
		}
		if !allowed {
			denied[attribute.name] = true
		} else {
			viewable = append(viewable, attribute)
		}
	}

	return viewable, denied, nil
}

// A display summary never authorizes a stored column with the same name.
func (r *Resource[T]) hasTableAggregate(name string) bool {
	return r != nil && r.table != nil && slices.ContainsFunc(r.table.columns, func(candidate Column) bool {
		settings := candidate.columnBase()

		return settings.name == name && settings.aggregate != nil
	})
}

func (r *Resource[T]) modelFields(ctx context.Context, attributes []*Attribute) (map[string]resourceField, error) {
	return r.modelFieldsForTable(ctx, attributes, nil)
}

func (r *Resource[T]) modelFieldsForTable(ctx context.Context, attributes []*Attribute, table *Table) (map[string]resourceField, error) {
	if r != nil && r.source != nil {
		return sourceFields(attributes), nil
	}
	fields := map[string]resourceField{}
	key, _ := modelKey[T]()
	var reads relatedReads
	for _, attribute := range attributes {
		column := attribute.name
		if r.hasTableAggregate(column) {
			continue
		}
		if strings.Contains(column, ".") {
			if reads == nil {
				var err error
				reads, err = r.tableRelatedReads(ctx, table)
				if err != nil {
					return nil, err
				}
			}
			if field := reads.field(column, attribute); field.related != nil {
				field.order = len(fields)
				fields[column] = field
			}

			continue
		}
		field, err := persistenceColumn[T](column)
		if err != nil {
			return nil, err
		}
		if columnType := visibleColumnType(reflect.TypeFor[T](), field); columnType != nil {
			fields[column] = resourceField{Field: field, attribute: attribute, order: len(fields), columnType: columnType, key: slices.Equal(field.Index, key.Index)}
		}
	}

	return fields, nil
}

func visibleColumnType(modelType reflect.Type, field db.Field) reflect.Type {
	for _, index := range field.Index {
		if modelType.Kind() == reflect.Pointer {
			modelType = modelType.Elem()
		}
		part := modelType.Field(index)
		if part.Tag.Get("json") == "-" {
			return nil
		}
		modelType = part.Type
	}

	return modelType
}

// projectModel leaves out each attribute whose view decision refuses record.
func projectModel[T any](ctx context.Context, record T, key db.Field, fields map[string]resourceField) (Record, error) {
	value := reflect.ValueOf(&record).Elem()
	attributes := make(map[string]any, len(fields))
	for column, field := range fields {
		if field.related != nil {
			continue
		}
		if field.attribute.checksView() {
			allowed, err := resourceAllowed(field.attribute.ViewAuthorization(ctx, &record))
			if err != nil {
				return Record{}, err
			}
			if !allowed {
				continue
			}
		}
		attributes[column] = field.Value(value).Interface()
	}

	return Record{Key: key.Value(value).Interface(), Attributes: attributes}, nil
}

// checksRecords reports whether an attribute's view decision needs each
// whole record, so reads load every column.
func checksRecords(fields map[string]resourceField) bool {
	for _, field := range fields {
		if field.attribute.checksView() {
			return true
		}
	}

	return false
}
