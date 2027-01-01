package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"math"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// ListOptions requests a page of a list. Zero values use the default list,
// its default order and page size, and page one.
type ListOptions struct {
	List           string
	Filters        map[string]any
	Search         *string
	ColumnSearches map[string]string
	// Records callbacks also receive the resolved terms and global columns.
	SearchWords       []string
	ColumnSearchWords map[string][]string
	SearchColumns     []string
	Sort              string
	Direction         string
	// Grouping is nil for the list default and points to "" to clear it.
	// Records callbacks receive nil when the resolved list is ungrouped.
	Grouping          *string
	GroupingDirection string
	Page              int
	PerPage           int
	Cursor            string
	// PaginationMode tells Records which paginator to return. The list sets it, never the caller.
	PaginationMode PaginationMode
	// The table sets these flags for Records callbacks, never the caller.
	IsReordering bool
	IsPaginated  bool
}

// RecordList defines a paginated list within the resource's scope.
type RecordList struct {
	conditions       []listCondition
	modifiers        []any
	only             []string
	filters          []ListFilter
	filterOptions    map[string]context.Context
	inheritedFilters *RecordList
	restrictFilters  bool
	amend            func(context.Context, []ListFilter) ([]ListFilter, error)
	searchable       []string
	individual       []string
	splitSearchTerms func(context.Context) (bool, error)
	searchUsing      any
	sorts            []string
	sortQueries      []listSort
	sort             func(context.Context) (string, error)
	direction        func(context.Context) (db.Direction, error)
	groups           func(context.Context, []*Group) ([]*Group, error)
	dynamicGroups    bool
	inheritedGroups  *RecordList
	restrictGroups   bool
	defaultGroup     func(context.Context) (*Group, error)
	groupDirection   func(context.Context) (db.Direction, error)
	sizes            func(context.Context) ([]int, error)
	defaultSize      func(context.Context) (int, error)
	paginationMode   func(context.Context) (PaginationMode, error)
	summarizers      []listSummary
	pageSummary      func(context.Context) (bool, error)
	allTableSummary  func(context.Context) (bool, error)
	summarySource    *RecordList
}

type listCondition struct {
	column string
	value  any
}

type relationshipCondition struct {
	query any
	value any
}

// ternaryCondition is a ternary filter's choice: its custom query, or a
// comparison of column with true or false.
type ternaryCondition struct {
	column      string
	nullable    bool
	value       bool
	query, base any
}

type listSort struct {
	name  string
	query any
}

// NewRecordList starts a list that inherits the resource's defaults.
func NewRecordList() *RecordList { return &RecordList{} }

// Only narrows the readable attributes to these columns, or none for keys only.
func (r *RecordList) Only(columns ...string) *RecordList {
	r.only = append([]string{}, columns...)

	return r
}

// WithoutOnly restores the inherited selection of readable attributes.
func (r *RecordList) WithoutOnly() *RecordList {
	r.only = nil

	return r
}

// Where adds an equality condition independent of caller-supplied filters.
// Pass a scalar or a callback that returns one for each call to Paginate.
func (r *RecordList) Where[V cmp.Ordered | ~bool |
	func(context.Context) (bool, error) | func(context.Context) (string, error) |
	func(context.Context) (int, error) | func(context.Context) (int8, error) |
	func(context.Context) (int16, error) | func(context.Context) (int32, error) | func(context.Context) (int64, error) |
	func(context.Context) (uint, error) | func(context.Context) (uint8, error) |
	func(context.Context) (uint16, error) | func(context.Context) (uint32, error) | func(context.Context) (uint64, error) |
	func(context.Context) (float32, error) | func(context.Context) (float64, error)](column string, value V) *RecordList {
	if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func && callback.IsNil() {
		panic("filament: Where takes a callback, not nil")
	}
	r.conditions = append(r.conditions, listCondition{column, value})

	return r
}

// ModifyQueryUsing adds a restriction to this list using the resource's model.
func (r *RecordList) ModifyQueryUsing[T any](modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *RecordList {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	r.modifiers = append(r.modifiers, modify)

	return r
}

// Filters replaces the permitted filters. A callback receives copies of the
// inherited filters and returns the filters for this caller.
func (r *RecordList) Filters[V []ListFilter | func(ctx context.Context, filters []ListFilter) ([]ListFilter, error)](filters V) *RecordList {
	switch value := any(filters).(type) {
	case []ListFilter:
		r.filters = append([]ListFilter{}, value...)
		r.amend = nil
	case func(context.Context, []ListFilter) ([]ListFilter, error):
		if value == nil {
			panic("filament: Filters takes a callback, not nil")
		}
		r.filters, r.amend = nil, value
	}

	return r
}

// Searchable replaces the attributes marked searchable. Pass no names to disable global search.
func (r *RecordList) Searchable(attributes ...string) *RecordList {
	r.searchable = append([]string{}, attributes...)

	return r
}

// WithoutSearchable restores the inherited global search, otherwise the marked attributes.
func (r *RecordList) WithoutSearchable() *RecordList {
	r.searchable = nil

	return r
}

// IndividuallySearchable allows a separate search of each named attribute.
func (r *RecordList) IndividuallySearchable(attributes ...string) *RecordList {
	r.individual = append([]string{}, attributes...)

	return r
}

// WithoutIndividuallySearchable restores the inherited individual searches, otherwise none.
func (r *RecordList) WithoutIndividuallySearchable() *RecordList {
	r.individual = nil

	return r
}

// SplitSearchTerms matches words and double-quoted phrases separately by default.
func (r *RecordList) SplitSearchTerms[V bool | func(context.Context) (bool, error)](condition V) *RecordList {
	r.splitSearchTerms = resourceSetting[bool](condition)

	return r
}

// SearchUsing replaces global matching with a condition on the entire search.
func (r *RecordList) SearchUsing[T any](query searchQuery[T]) *RecordList {
	if query == nil {
		panic("filament: SearchUsing takes a callback, not nil")
	}
	r.searchUsing = query

	return r
}

// WithoutSearchUsing restores the inherited global search query, otherwise built-in matching.
func (r *RecordList) WithoutSearchUsing() *RecordList {
	r.searchUsing = nil

	return r
}

// Sort adds an order handled by a custom records provider.
func (r *RecordList) Sort(name string) *RecordList {
	return r.setSort(name, nil)
}

// SortQuery adds a named order for the filtered models.
func (r *RecordList) SortQuery[T any](name string, query func(ctx context.Context, query *model.Builder[T], direction db.Direction) *model.Builder[T]) *RecordList {
	if query == nil {
		panic("filament: SortQuery takes a callback, not nil")
	}

	return r.setSort(name, query)
}

// Sorts limits caller-selected sorts to these attributes and named orders.
func (r *RecordList) Sorts(columns ...string) *RecordList {
	r.sorts = append([]string{}, columns...)

	return r
}

// WithoutSorts restores the inherited choice of sortable attributes.
func (r *RecordList) WithoutSorts() *RecordList {
	r.sorts = nil

	return r
}

// DefaultSort uses a readable column or named order when no sort is requested.
func (r *RecordList) DefaultSort[V string | func(context.Context) (string, error)](column V) *RecordList {
	r.sort, r.direction = resourceSetting[string](column), nil

	return r
}

// DefaultSortDirection sets the direction of the default order to db.Asc or db.Desc.
func (r *RecordList) DefaultSortDirection[V db.Direction | func(context.Context) (db.Direction, error)](direction V) *RecordList {
	if fixed, ok := any(direction).(db.Direction); ok && fixed != db.Asc && fixed != db.Desc {
		panic("filament: invalid default sort direction")
	}
	r.direction = resourceSetting[db.Direction](direction)

	return r
}

// WithoutDefaultSort restores ascending primary key order when no sort is requested.
func (r *RecordList) WithoutDefaultSort() *RecordList {
	return r.DefaultSort("")
}

// Paginated replaces the permitted page sizes with a fixed set.
func (r *RecordList) Paginated(sizes ...int) *RecordList {
	return r.PaginationPageOptions(sizes)
}

// PaginationPageOptions sets the permitted page sizes, fixed or resolved per caller.
func (r *RecordList) PaginationPageOptions[V []int | func(context.Context) ([]int, error)](sizes V) *RecordList {
	if fixed, ok := any(sizes).([]int); ok {
		if err := validatePageSizes(fixed); err != nil {
			panic(err)
		}
		r.sizes = resourceSetting[[]int](slices.Clone(fixed))
	} else {
		r.sizes = resourceSetting[[]int](sizes)
	}

	return r
}

// WithoutPaginationPageOptions restores the inherited page sizes.
func (r *RecordList) WithoutPaginationPageOptions() *RecordList {
	r.sizes = nil

	return r
}

// DefaultPaginationPageOption selects one of the permitted sizes when PerPage is omitted.
func (r *RecordList) DefaultPaginationPageOption[V int | func(context.Context) (int, error)](size V) *RecordList {
	r.defaultSize = resourceSetting[int](size)

	return r
}

// WithoutDefaultPaginationPageOption restores the inherited default, otherwise
// 10 when permitted or the first size.
func (r *RecordList) WithoutDefaultPaginationPageOption() *RecordList {
	r.defaultSize = nil

	return r
}

// PaginationMode selects counted, simple or cursor pagination for each read.
func (r *RecordList) PaginationMode[V PaginationMode | func(context.Context) (PaginationMode, error)](mode V) *RecordList {
	r.paginationMode = resourceSetting[PaginationMode](mode)

	return r
}

// WithoutPaginationMode restores the inherited mode, otherwise counted pagination.
func (r *RecordList) WithoutPaginationMode() *RecordList {
	r.paginationMode = nil

	return r
}

func (r *RecordList) setSort(name string, query any) *RecordList {
	trimmed := strings.TrimSpace(name)
	if _, err := strconv.ParseFloat(trimmed, 64); trimmed == "" || err == nil || strings.Contains(name, ".") {
		panic("filament: expected a sort name")
	}
	r.sortQueries = slices.Clone(r.sortQueries)
	for index, sort := range r.sortQueries {
		if sort.name == name {
			r.sortQueries[index].query = query

			return r
		}
	}
	r.sortQueries = append(r.sortQueries, listSort{name, query})

	return r
}

func (r RecordList) withDefaults(defaults *RecordList) *RecordList {
	r.conditions = slices.Concat(defaults.conditions, r.conditions)
	r.modifiers = slices.Concat(defaults.modifiers, r.modifiers)
	r.sortQueries = slices.Concat(r.sortQueries, defaults.sortQueries)
	if r.only == nil {
		r.only = defaults.only
	}
	if r.searchable == nil {
		r.searchable = defaults.searchable
	}
	if r.individual == nil {
		r.individual = defaults.individual
	}
	if r.splitSearchTerms == nil {
		r.splitSearchTerms = defaults.splitSearchTerms
	}
	if r.searchUsing == nil {
		r.searchUsing = defaults.searchUsing
	}
	if r.sorts == nil {
		r.sorts = defaults.sorts
	}
	if r.sort == nil && r.direction == nil {
		r.sort, r.direction = defaults.sort, defaults.direction
	}
	if r.groups == nil {
		r.groups, r.inheritedGroups, r.dynamicGroups = defaults.groups, defaults.inheritedGroups, defaults.dynamicGroups
	} else if r.dynamicGroups {
		r.inheritedGroups = defaults
	}
	if r.defaultGroup == nil && r.groupDirection == nil {
		r.defaultGroup, r.groupDirection = defaults.defaultGroup, defaults.groupDirection
	}
	if r.sizes == nil {
		r.sizes = defaults.sizes
	}
	if r.defaultSize == nil {
		r.defaultSize = defaults.defaultSize
	}
	if r.paginationMode == nil {
		r.paginationMode = defaults.paginationMode
	}
	r.inheritSummaries(defaults)
	if r.filters == nil {
		if r.amend == nil {
			r.filters, r.amend, r.inheritedFilters = defaults.filters, defaults.amend, defaults.inheritedFilters
		} else {
			r.inheritedFilters = defaults
		}
	}

	return &r
}

// Only settings declared on the resource or named list are ceilings. Table
// defaults can be replaced without evaluating the settings they supplied.
func (r *RecordList) narrowedBy(override *RecordList, declarations ...*RecordList) *RecordList {
	var explicitSizes, explicitFilters bool
	for _, list := range declarations {
		if list != nil {
			explicitSizes = explicitSizes || list.sizes != nil
			explicitFilters = explicitFilters || list.filters != nil || list.amend != nil
		}
	}

	list := override.withDefaults(r)
	list.restrictGroups = true
	list.groups, list.inheritedGroups = override.groups, r
	// Resolve the source default once, before intersecting the route's choices.
	list.defaultGroup = override.defaultGroup
	// Keep the original columns until the default sort has been validated.
	list.only = r.only
	list.sorts = intersectAllowed(override.sorts, r.sorts)
	// Narrow the resolved global targets after checking each marked attribute.
	list.searchable = r.searchable
	list.individual = intersectAllowed(override.individual, append([]string{}, r.individual...))
	list.pageSummary, list.allTableSummary, list.summarySource = override.pageSummary, override.allTableSummary, r
	if explicitSizes && override.sizes != nil {
		list.sizes = func(ctx context.Context) ([]int, error) {
			sizes, err := override.sizes(ctx)
			if err != nil {
				return nil, err
			}
			if err := validatePageSizes(sizes); err != nil {
				return nil, err
			}
			allowed, err := r.sizes(ctx)
			if err != nil {
				return nil, err
			}
			if err := validatePageSizes(allowed); err != nil {
				return nil, err
			}

			return intersectAllowed(sizes, allowed), nil
		}
	}
	if explicitFilters && (override.filters != nil || override.amend != nil) {
		list.inheritedFilters = r
		list.restrictFilters = true
	}

	return list
}

// withOverride applies the settings an API or data source supplies for one read.
func (r *RecordList) withOverride(ctx context.Context, read listRead, declarations ...*RecordList) (*RecordList, listRead, error) {
	if read.override == nil {
		return r, read, nil
	}
	list := NewRecordList()
	override, err := read.override(ctx, list)
	if err != nil {
		return nil, read, err
	}
	override = cmp.Or(override, list)
	if len(override.sortQueries) > 0 {
		return nil, read, errors.New("filament: define named sorts on the source list and use Sorts to limit them")
	}
	if len(override.summarizers) > 0 {
		return nil, read, errors.New("filament: define summaries on the source list and use Only to limit them")
	}
	read.only = intersectAllowed(read.only, override.only)
	read.searchable = override.searchable

	return r.narrowedBy(override, declarations...), read, nil
}

// A nil selection is unrestricted; an empty selection permits nothing.
func intersectAllowed[T comparable](selection, allowed []T) []T {
	if selection == nil {
		return allowed
	}
	if allowed == nil {
		return selection
	}

	permitted := make(map[T]bool, len(allowed))
	for _, value := range allowed {
		permitted[value] = true
	}

	return slices.DeleteFunc(slices.Clone(selection), func(value T) bool { return !permitted[value] })
}

func cloneListFilters(filters []ListFilter) ([]ListFilter, error) {
	copies := make([]ListFilter, len(filters))
	for index, filter := range filters {
		if nilResourceDefinition(filter) {
			return nil, errors.New("filament: expected a list filter")
		}
		copies[index] = filter.Clone()
		if nilResourceDefinition(copies[index]) || reflect.TypeOf(copies[index]) != reflect.TypeOf(filter) {
			return nil, errors.New("filament: inherited filters must implement Clone to return a non-nil copy of the same concrete type")
		}
	}

	return copies, nil
}

func (r *RecordList) resolvedFilters(ctx context.Context) ([]ListFilter, error) {
	var inherited []ListFilter
	var err error
	if r.inheritedFilters != nil {
		inherited, err = r.inheritedFilters.resolvedFilters(ctx)
		if err != nil {
			return nil, err
		}
	}
	filters := r.filters
	if r.amend != nil {
		copies, err := cloneListFilters(inherited)
		if err != nil {
			return nil, err
		}
		filters, err = r.amend(ctx, copies)
		if err != nil {
			return nil, err
		}
	}
	seen := map[string]bool{}
	for _, filter := range filters {
		if nilResourceDefinition(filter) || filter.Name() == "" || seen[filter.Name()] {
			return nil, errors.New("filament: list filters need unique, non-empty names")
		}
		seen[filter.Name()] = true
	}
	if !r.restrictFilters {
		return filters, nil
	}

	allowed := map[string]ListFilter{}
	for _, filter := range inherited {
		allowed[filter.Name()] = filter
	}
	var selected []ListFilter
	for _, filter := range filters {
		original := allowed[filter.Name()]
		if original != nil && original.Column() == filter.Column() {
			_, sourceCondition := original.(namedFilter)
			_, condition := filter.(namedFilter)
			_, sourceBuilder := original.(*QueryBuilder)
			_, builder := filter.(*QueryBuilder)
			sourceTernary, isSourceTernary := ternaryOf(original)
			ternary, isTernary := ternaryOf(filter)
			switch {
			case isSourceTernary != isTernary:
			// A named condition keeps the resource list's definition, as a Filter does.
			case isTernary && (sourceTernary.NeedsModelQuery() || ternary.NeedsModelQuery()):
				selected = append(selected, original)
			case isTernary && sourceTernary.Nullable != ternary.Nullable:
			case sourceCondition && condition && sourceBuilder == builder:
				selected = append(selected, original)
			case !sourceCondition && !condition:
				selected = append(selected, restrictedFilter{original, filter})
			}
		}
	}

	return selected, nil
}

func validatePageSizes(sizes []int) error {
	if len(sizes) == 0 || slices.Min(sizes) < 1 {
		return errors.New("filament: a list needs one or more positive page sizes")
	}

	return nil
}

// Opening a row still enforces the mounted table's sorts, but doesn't need
// controls for choices the caller didn't request.
type listRead struct {
	only          []string
	override      listOverride
	searchable    []string
	searchFields  map[string]bool
	related       map[string]*relatedValue
	table         *Table
	arguments     *tableArguments
	reorderOption *tableReordering
	reordering    *tableReordering
	tab           *ListTab
	sortColumns   []Column
	hiddenColumns map[string]bool
	controls      bool
	controlsOnly  bool // Resolve the filters, sorts and their forms without reading records.
	bulkActions   bool
	summarize     bool // Calculate summaries: tables only when rendering.
	withSubjects  bool
	// key limits a model query to the row a dialog link opens, on any page.
	key           string
	unpaginated   bool
	describe      bool
	fromAPI       bool
	sourceList    bool
	optionRead    bool
	activeFilters map[string]listCondition
	resetFilters  map[string]bool
	// An excluded attribute must not become a standalone sort of the same name.
	declared map[string]bool
	// denied names the attributes the caller may not view without a record.
	denied map[string]bool
	// checkModel rejects filters whose queries use another model.
	checkModel  func([]ListFilter) error
	modelColumn func(string) (db.Field, error)
	groupFields func([]string) (map[string]resourceField, error)
	// A data source offers its attribute cases instead of the resource's attributes.
	offered map[string]resourceField
	// summaries holds the IDs an API read requests for each scope.
	summaries map[string][]string
}

// No resolved settings live on the shared declarations.
type resolvedList struct {
	definition         *RecordList
	tab                *ListTab
	canReorder         bool
	reordering         *tableReordering
	tableRecords       tableRecords
	pickerTable        *Table
	activeFilters      map[string]listCondition
	fields             map[string]resourceField
	columns            *columnManager
	hiddenColumns      map[string]bool
	inputs             map[string][]string
	actionSubjects     map[string]func(*Context) (*Context, error)
	editor             *tableEditor
	standaloneQuery    bool
	scopeQueryKeys     bool
	explicitConnection bool
	filters            []ListFilter
	options            ListOptions
	search             listSearch
	sizes              []int
	conditions         []listCondition
	relationships      []relationshipCondition // Relationship select filters match records with their own queries.
	ternaries          []ternaryCondition
	controls           []Component
	active             []activeFilter
	appliedFilters     map[string]any
	filterDrafts       map[string]any
	filterForms        map[string][]wireNode
	indicators         []map[string]any
	sortable           map[string]bool
	namedSorts         []string
	sortQuery          any
	groups             []*Group
	grouping           *Group
	groupField         resourceField
	fixedGrouping      bool
	mode               PaginationMode
	source             any
	links              *db.Query
	linkKeys           []string
	position           cursorPosition
	cursorColumn       string
	cursorScope        string
	previousCursor     *string
	nextCursor         *string
	hasMore            bool
	summaries          *summaryPlan
	summaryProps       map[string]any
	apiSummaries       map[string]any
	groupsOnly         bool
	summarizesGroups   bool                     // Whether any offered group can be summarized.
	summaryFields      map[string]resourceField // Related summary inputs, which records don't show.
}

func (r *RecordList) resolve(ctx context.Context, request ListOptions, fields map[string]resourceField, read listRead) (*resolvedList, error) {
	selection := &resolvedList{definition: r, tab: read.tab, canReorder: read.reorderOption != nil, reordering: read.reordering, fields: fields, options: request, sortable: map[string]bool{}}
	if err := r.resolvePage(ctx, selection, read.optionRead); err != nil {
		return nil, err
	}
	if err := r.resolveOrder(ctx, selection, read); err != nil {
		return nil, err
	}
	if !read.optionRead && read.reordering == nil {
		if err := r.resolveGrouping(ctx, selection, read); err != nil {
			return nil, err
		}
	}
	if read.table != nil && read.table.picker != nil {
		selection.pickerTable = read.table
	}
	if read.bulkActions || read.unpaginated || selection.pickerTable != nil {
		selection.activeFilters = map[string]listCondition{}
		read.activeFilters = selection.activeFilters
		read.describe = true
	}
	if err := r.resolveFilters(ctx, selection, read); err != nil {
		return nil, err
	}
	if err := selection.resolveSearch(ctx, read); err != nil {
		return nil, err
	}
	if reorder := read.reordering; reorder != nil {
		selection.options.IsReordering = true
		selection.options.Sort, selection.options.Direction = reorder.column, reorder.direction.String()
		selection.sortQuery = nil
		if !reorder.paginated {
			selection.sizes = []int{}
		}
	}

	return selection, nil
}

func (r *RecordList) resolvePage(ctx context.Context, selection *resolvedList, optionRead bool) error {
	sizes := []int{5, 10, 25, 50}
	var err error
	if optionRead {
		selection.mode = PaginationModeSimple
	} else if r.paginationMode != nil {
		selection.mode, err = r.paginationMode(ctx)
		if err != nil {
			return err
		}
	}
	if selection.mode != PaginationModeDefault && selection.mode != PaginationModeSimple && selection.mode != PaginationModeCursor {
		return errors.New("filament: invalid pagination mode")
	}
	if reorder := selection.reordering; reorder != nil {
		if !reorder.paginated {
			if selection.options.Page > 1 {
				return InvalidSelection("page")
			}
			selection.mode = PaginationModeDefault
		} else if selection.mode == PaginationModeCursor {
			selection.mode = PaginationModeSimple
		}
	}
	if selection.mode != PaginationModeCursor && selection.options.Cursor != "" {
		return InvalidSelection("cursor")
	}
	if r.sizes != nil {
		sizes, err = r.sizes(ctx)
		if err != nil {
			return err
		}
		if err := validatePageSizes(sizes); err != nil {
			return err
		}
	}

	defaultSize := 10
	if r.defaultSize != nil {
		defaultSize, err = r.defaultSize(ctx)
		if err != nil {
			return err
		}
		if !slices.Contains(sizes, defaultSize) {
			return errors.New("filament: the default page size must be one of the permitted page sizes")
		}
	} else if !slices.Contains(sizes, defaultSize) {
		defaultSize = sizes[0]
	}
	selection.sizes = sizes
	options := &selection.options
	options.Page, options.PerPage = cmp.Or(options.Page, 1), cmp.Or(options.PerPage, defaultSize)
	// Reject requests that Laravel's paginator would silently clamp.
	if !slices.Contains(sizes, options.PerPage) {
		return InvalidSelection("perPage")
	}
	if options.Page < 1 || options.Page > math.MaxUint32 || options.Page > math.MaxInt/options.PerPage {
		return InvalidSelection("page")
	}
	if selection.mode == PaginationModeCursor && options.Page != 1 {
		return InvalidSelection("page")
	}

	return nil
}

func (s *resolvedList) filterContext(ctx context.Context, filter ListFilter) context.Context {
	if s.definition != nil && s.definition.filterOptions[filter.Name()] != nil {
		return s.definition.filterOptions[filter.Name()]
	}
	field := s.fields[filter.Column()].columnType
	if field == nil || filterAttributeCase(filter) == nil {
		return ctx
	}

	return context.WithValue(ctx, fields.FilterOptions{}, func(attribute *Attribute) []SelectOption {
		if attribute.options != nil || attribute.name != filter.Column() {
			return nil
		}

		return fieldOptions(field)
	})
}

func (r *RecordList) resolveFilters(ctx context.Context, selection *resolvedList, read listRead) error {
	filters, err := r.resolvedFilters(ctx)
	if err != nil {
		return err
	}
	if read.checkModel != nil {
		if err := read.checkModel(filters); err != nil {
			return err
		}
	}
	available := map[string]ListFilter{}
	for _, filter := range filters {
		if builder, ok := filter.(*QueryBuilder); ok {
			resolved, err := builder.forFields(ctx, selection.fields, read.related, read.table)
			if err != nil {
				return err
			}
			if resolved == nil {
				continue
			}
			filter = resolved
		}
		_, condition := filter.(namedFilter)
		// A relationship filter isn't one attribute, so it checks each related record instead.
		relationship := relationshipFilterQuery(filter) != nil
		if relationship && read.checkModel == nil {
			return fmt.Errorf("filament: the %q filter's relationship requires a model query", filter.Name())
		}
		if ternary, ok := ternaryOf(filter); ok && ternary.True != nil {
			condition = true
		}
		if field, ok := selection.fields[filter.Column()]; !condition && !relationship && (!ok || field.related != nil) {
			continue
		}
		// A filter built from an attribute needs the caller to view it, even with custom queries.
		if !relationship {
			denial, err := attributeDenial(ctx, filterAttributeCase(filter), false, nil)
			if err != nil {
				return err
			}
			if denial != nil {
				continue
			}
		}
		if read.describe {
			selection.filters = append(selection.filters, filter)
		}
		available[filter.Name()] = filter
	}
	for name := range selection.options.Filters {
		if available[name] == nil {
			return InvalidSelection("filters." + name)
		}
	}
	resetAll := read.table != nil && selection.options.Filters == nil
	selection.options.Filters = maps.Clone(selection.options.Filters)
	if resetAll {
		selection.options.Filters = map[string]any{}
	}
	if read.controls {
		selection.appliedFilters = map[string]any{}
	}
	for _, filter := range filters {
		name := filter.Name()
		filter = available[name]
		if filter == nil {
			continue
		}
		defaults := resetAll || read.resetFilters[name]
		if condition, ok := filter.(namedFilter); ok {
			if err := selection.resolveCondition(ctx, condition, read, defaults); err != nil {
				return err
			}

			continue
		}
		filterContext := selection.filterContext(ctx, filter)
		input, requested := selection.options.Filters[name]
		if initial, ok := filter.(interface {
			DefaultState(context.Context) (string, error)
		}); defaults && ok {
			value, err := initial.DefaultState(filterContext)
			if err != nil {
				return err
			}
			input, requested = value, !blank(value)
		}
		if read.controls {
			display, ok := filter.(interface {
				ForTable(context.Context) (context.Context, Field, error)
			})
			if !ok {
				return errors.New("filament: a table filter must provide a field")
			}
			var field Field
			filterContext, field, err = display.ForTable(filterContext)
			if err != nil {
				return err
			}
			selection.controls = append(selection.controls, field)
		}
		ternary, isTernary := ternaryOf(filter)
		if !requested {
			if isTernary && ternary.True != nil && ternary.Blank != nil {
				selection.ternaries = append(selection.ternaries, ternaryCondition{query: ternary.Blank, base: ternary.Base})
			}

			continue
		}
		value, err := filter.ResolveValue(filterContext, input)
		if err != nil {
			// An option may no longer be available to the current user.
			if defaults && errors.Is(err, InvalidSelection("filters."+name)) {
				continue
			}

			return err
		}
		if isTernary {
			choice := ternaryCondition{column: filter.Column(), nullable: ternary.Nullable, value: value.(bool)}
			if ternary.True != nil {
				choice = ternaryCondition{query: ternary.False}
				if value.(bool) {
					choice.query = ternary.True
				}
			}
			choice.base = ternary.Base
			selection.ternaries = append(selection.ternaries, choice)
			selection.options.Filters[name] = value
			if read.controls {
				// The table's select holds the same text as its options.
				selection.appliedFilters[name] = map[bool]string{true: "1", false: "0"}[value.(bool)]
			}
			if read.activeFilters != nil {
				read.activeFilters[name] = listCondition{filter.Column(), value}
			}

			continue
		}
		if read.controls {
			selection.appliedFilters[name] = input
		}
		if query := relationshipFilterQuery(filter); query != nil {
			selection.options.Filters[name] = value
			selection.relationships = append(selection.relationships, relationshipCondition{query, value})
			if read.activeFilters != nil {
				read.activeFilters[name] = listCondition{value: value}
			}

			continue
		}
		field := selection.fields[filter.Column()]
		if values, multiple := value.([]any); multiple {
			for index, item := range values {
				if values[index], err = field.filterValue(item); err != nil {
					return InvalidSelection("filters." + name)
				}
			}
		} else if value, err = field.filterValue(value); err != nil {
			return InvalidSelection("filters." + name)
		}
		selection.options.Filters[name] = value
		condition := listCondition{filter.Column(), value}
		selection.conditions = append(selection.conditions, condition)
		if read.activeFilters != nil {
			read.activeFilters[name] = condition
		}
	}

	return nil
}

// Parse numeric input after custom conversions, before a database can reject
// it or silently compare an invalid number as zero.
func (f resourceField) filterValue(value any) (any, error) {
	column := f.columnType
	if column == nil {
		return value, nil
	}
	var text string
	switch input := value.(type) {
	case string:
		text = input
	case bool:
		text = strconv.FormatBool(input)
	case float64:
		// Component methods decode JSON numbers as float64, including integers.
		text = formatNumber(input)
	default:
		return value, nil
	}
	for column.Kind() == reflect.Pointer {
		column = column.Elem()
	}
	switch column.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return strconv.ParseInt(text, 10, column.Bits())
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return strconv.ParseUint(text, 10, column.Bits())
	case reflect.Float32, reflect.Float64:
		number, err := strconv.ParseFloat(text, column.Bits())
		if math.IsNaN(number) || math.IsInf(number, 0) {
			return nil, strconv.ErrRange
		}
		if number == 0 && err == nil {
			// ParseFloat silently rounds a nonzero value below the model's range to zero.
			if exponent := strings.IndexAny(text, "eE"); exponent >= 0 {
				text = text[:exponent]
			}
			if strings.Trim(text, "+-0.") != "" {
				return nil, strconv.ErrRange
			}
		}

		return number, err
	}

	return value, nil
}

func (r *RecordList) resolveOrder(ctx context.Context, selection *resolvedList, read listRead) error {
	fields := selection.fields
	options := &selection.options
	requested := cmp.Or(options.Direction, "asc")
	direction, err := db.ParseDirection(requested)
	if err != nil {
		return errors.Join(InvalidSelection("direction"), err)
	}
	if requested != direction.String() {
		return InvalidSelection("direction")
	}
	requestedSort := options.Sort
	queries := map[string]any{}
	var names []string
	for _, sort := range r.sortQueries {
		// A more specific list's declarations precede its defaults.
		if _, exists := queries[sort.name]; !exists {
			queries[sort.name] = sort.query
			names = append(names, sort.name)
		}
	}
	columns := map[string]*columnSettings{}
	for _, column := range read.sortColumns {
		settings := column.columnBase()
		_, named := queries[settings.name]
		order := settings.sortQuery
		if settings.state == nil && !settings.bound() && settings.sortable != nil {
			// Keep denied defaults known, including when Paginate inherits a table-only order.
			columns[settings.name] = settings
			if mapped, ok := order.([]string); ok && settings.aggregate == nil {
				values := make([]*relatedValue, len(mapped))
				for index, name := range mapped {
					values[index] = read.related[settings.mappedName(name)]
				}
				order = values
			} else if !named && order == nil && read.related[settings.name] != nil {
				order = []*relatedValue{read.related[settings.name]}
			}
		}
		if order != nil {
			if !named {
				names = append(names, settings.name)
			}
			queries[settings.name] = order
		}
		if named || order != nil {
			columns[settings.name] = settings
		}
	}
	// A cap can remove a valid default, but must not hide an invalid one.
	if requestedSort == "" || read.only != nil || read.override != nil {
		column, order, err := r.defaultOrder(ctx)
		if err != nil {
			return err
		}
		_, custom := queries[column]
		if field, readable := fields[column]; column != "" && !custom && (!readable || field.related != nil) {
			if !read.denied[column] && columns[column] == nil {
				return errors.New("filament: the default sort must be readable on the list")
			}
			// The caller may not view the attribute, so the list keeps its key order.
			column, order = "", db.Asc
		}
		if requestedSort == "" {
			options.Sort, direction = column, order
		}
	}
	if read.only != nil {
		maps.DeleteFunc(fields, func(name string, _ resourceField) bool { return !slices.Contains(read.only, name) })
	}
	for _, name := range names {
		column := columns[name]
		field, readable := fields[name]
		bound := read.declared[name] || column != nil && column.bound()
		allowed := (!bound || readable) && field.related == nil
		if column != nil {
			if column.aggregate != nil || strings.Contains(name, ".") {
				allowed = read.related[name] != nil
				if values, mapped := queries[name].([]*relatedValue); mapped {
					allowed = allowed && !slices.Contains(values, nil)
				}
			} else if allowed && !column.bound() {
				allowed, err = resourceAllowed(column.ViewAuthorization(ctx, nil))
				if err != nil {
					return err
				}
				if !allowed && requestedSort == "" && options.Sort == name {
					options.Sort, direction = "", db.Asc
				}
			}
			if allowed && column.sortable != nil {
				allowed, err = column.sortable(ctx)
				if err != nil {
					return err
				}
			}
		}
		if allowed && selection.mode == PaginationModeCursor {
			// Cursor boundaries can represent just one stored value and the key.
			mapped, _ := queries[name].([]string)
			allowed = read.modelColumn != nil && len(mapped) == 1
			if allowed {
				_, err := read.modelColumn(mapped[0])
				allowed = err == nil
			}
			if !allowed && requestedSort == "" && options.Sort == name {
				return errors.New("filament: cursor pagination needs a default sort on a single model column")
			}
		}
		if !allowed {
			selection.sortable[name] = false
			delete(queries, name)

			continue
		}
		if queries[name] == nil && read.modelColumn != nil {
			return errors.New("filament: a model sort needs a query")
		}
		// Hiding a column limits user sorts, not an authorized default order.
		selection.sortable[name] = !read.hiddenColumns[name] && (r.sorts == nil || slices.Contains(r.sorts, name))
		if selection.sortable[name] && column == nil {
			selection.namedSorts = append(selection.namedSorts, name)
		}
	}
	if query, custom := queries[options.Sort]; custom {
		selection.sortQuery = query
	} else if requestedSort == "" && options.Sort != "" && fields[options.Sort].attribute == nil {
		options.Sort, direction = "", db.Asc
	}
	options.Direction = direction.String()
	if read.table != nil {
		for binding := range read.table.bindings {
			if _, custom := selection.sortable[binding.name]; custom || read.hiddenColumns[binding.name] || !read.sourceList && !read.controls && binding.name != requestedSort {
				continue
			}
			field, readable := fields[binding.name]
			if !readable {
				if read.sourceList && binding.sortable != nil && !read.declared[binding.name] {
					return fmt.Errorf("filament: unknown data source sort %q", binding.name)
				}

				continue
			}
			allowed, err := r.canSort(ctx, field.attribute)
			if err != nil {
				return err
			}
			if (allowed || read.sourceList) && binding.sortable != nil && field.attribute != binding {
				requested, err := binding.sortable(ctx)
				if err != nil {
					return err
				}
				if requested && !allowed {
					return fmt.Errorf("filament: the data source does not support sorting by %q", binding.name)
				}
				allowed = requested
			}
			selection.sortable[binding.name] = allowed
		}
	} else if _, custom := selection.sortable[requestedSort]; !custom && requestedSort != "" {
		selection.sortable[requestedSort], err = r.canSort(ctx, fields[requestedSort].attribute)
		if err != nil {
			return err
		}
	}
	if requestedSort != "" && !selection.sortable[requestedSort] {
		return InvalidSelection("sort")
	}
	if selection.mode == PaginationModeCursor {
		selection.cursorColumn = options.Sort
		if mapped, ok := selection.sortQuery.([]string); ok {
			selection.cursorColumn = mapped[0]
		}
	}

	return nil
}

func (r *RecordList) defaultOrder(ctx context.Context) (string, db.Direction, error) {
	direction := db.Asc
	var err error
	if r.direction != nil {
		direction, err = r.direction(ctx)
		if err != nil {
			return "", direction, err
		}
		if direction != db.Asc && direction != db.Desc {
			return "", direction, errors.New("filament: invalid default sort direction")
		}
	}
	var column string
	if r.sort != nil {
		column, err = r.sort(ctx)
	}

	return column, direction, err
}

func (r *RecordList) canSort(ctx context.Context, attribute *Attribute) (bool, error) {
	if attribute == nil || attribute.sortable == nil || strings.Contains(attribute.name, ".") || r.sorts != nil && !slices.Contains(r.sorts, attribute.name) {
		return false, nil
	}

	return attribute.sortable(ctx)
}

func (s *resolvedList) filteredQuery[T any](ctx context.Context, query *model.Builder[T], key string, mode PaginationMode) (*model.Builder[T], error) {
	var err error
	// Keep joins on the builder passed to the grouped conditions. Scope
	// groups WHERE clauses but a union can still add rows, so intersect
	// keys on the unmodified outer query as well.
	source := query
	for _, active := range s.active {
		source, err = active.apply(ctx, source, active.filter.baseQuery)
		if err != nil {
			return nil, err
		}
	}
	for _, ternary := range s.ternaries {
		source, err = activeFilter{}.apply(ctx, source, ternary.base)
		if err != nil {
			return nil, err
		}
	}
	var builders []activeFilter
	for _, active := range s.active {
		if active.builder != nil && active.filter.query == nil {
			builders = append(builders, active)
			continue
		}
		source, err = active.apply(ctx, source, active.filter.query)
		if err != nil {
			return nil, err
		}
	}
	for _, ternary := range s.ternaries {
		source, err = activeFilter{}.apply(ctx, source, ternary.query)
		if err != nil {
			return nil, err
		}
	}
	if source != query || len(builders) > 0 {
		keys := source.Reorder().Select(key)
		for _, active := range builders {
			keys = keys.Scope(func(group *db.Query) *db.Query {
				group, err = active.builder.applyGroup(ctx, group, source, key, active.data, mode)
				return group
			})
			if err != nil {
				return nil, err
			}
		}
		query = query.Scope(func(outer *model.Builder[T]) *model.Builder[T] {
			return restrictQuery(outer, keys, key, mode)
		})
	}
	relationships := make([]func(context.Context, *model.Builder[T], any) (*model.Builder[T], error), len(s.relationships))
	for index, condition := range s.relationships {
		var ok bool
		if relationships[index], ok = condition.query.(func(context.Context, *model.Builder[T], any) (*model.Builder[T], error)); !ok {
			return nil, errors.New("filament: a relationship filter must belong to the list model")
		}
	}
	if len(s.conditions)+len(relationships)+len(s.ternaries) > 0 || s.options.Search != nil || len(s.options.ColumnSearches) > 0 {
		// Apply filters to every branch of a source query containing OR.
		query = query.Scope(func(query *model.Builder[T]) *model.Builder[T] {
			for _, condition := range s.conditions {
				if values, multiple := condition.value.([]any); multiple {
					query = query.WhereIn(condition.column, values)
				} else {
					query = query.WhereEq(condition.column, condition.value)
				}
			}
			for index, apply := range relationships {
				if query, err = apply(ctx, query, s.relationships[index].value); err != nil {
					return query
				}
			}
			for _, ternary := range s.ternaries {
				switch {
				case ternary.query != nil:
				case !ternary.nullable:
					query = query.WhereEq(ternary.column, ternary.value)
				case ternary.value:
					query = query.WhereNotNull(ternary.column)
				default:
					query = query.WhereNull(ternary.column)
				}
			}

			query, err = s.applySearch(ctx, query, key)

			return query
		})
	}

	return query, err
}

// listQuery applies fixed restrictions before the user's filters and search.
// Keep the outer tenant scope separate so filters can still use the source joins.
func (s *resolvedList) listQuery[T any](ctx context.Context, query *model.Builder[T], key string) (*model.Builder[T], *model.Builder[T], error) {
	var outer *model.Builder[T]
	if s.standaloneQuery {
		ownership, err := scopedOwnership[T](ctx)
		if err != nil {
			return nil, nil, err
		}
		modifiers := s.definition.modifiersForTab(s.tab)
		if ownership != nil || len(modifiers) > 0 || s.reordering != nil || s.tab != nil || s.scopeQueryKeys {
			// WhereGroup starts a clean builder retaining On and With. Keep the
			// source joins available to filters but all union branches inside the tenant scope.
			query.WhereGroup(func(group *model.Builder[T]) *model.Builder[T] {
				outer = group
				if ownership != nil {
					outer = ownership.scope(group)
				}

				return group
			})
			// Scope groups the source's WHERE clauses under the tenant condition, keeping its joins.
			query = outer.Scope(func(*model.Builder[T]) *model.Builder[T] { return query })
			if len(modifiers) > 0 {
				// A modifier can replace its builder or add an OR. Intersect its
				// keys with the original source, including every union branch.
				allowed := restrictQuery(outer, query.Reorder().Select(key), key, s.mode)
				for _, modifier := range modifiers {
					modify, ok := modifier.(func(context.Context, *model.Builder[T]) *model.Builder[T])
					if !ok {
						return nil, nil, errors.New("filament: list query must use the table model")
					}
					scope := modify(ctx, allowed)
					if scope == nil {
						return nil, nil, errors.New("filament: expected a list query, not nil")
					}
					outer = restrictQuery(outer, scope.Reorder().Select(key), key, s.mode)
				}
			}
		}
	}
	query, err := applyListConditions(ctx, query, s.definition.conditions)

	return query, outer, err
}

func (s *resolvedList) pageQuery[T any](ctx context.Context, query *model.Builder[T], key string) (*model.Builder[T], error) {
	query, outer, err := s.listQuery(ctx, query, key)
	if err != nil {
		return nil, err
	}

	return s.filteredPageQuery(ctx, query, outer, key)
}

func (s *resolvedList) filteredPageQuery[T any](ctx context.Context, query, outer *model.Builder[T], key string) (*model.Builder[T], error) {
	query, err := s.filteredQuery(ctx, query, key, s.mode)
	if err != nil {
		return nil, err
	}
	if outer != nil {
		query = restrictQuery(outer, query.Reorder().Select(key), key, s.mode)
	}
	if s.mode == PaginationModeCursor {
		if err := s.resolveCursor(ctx, []any{s.source, reflect.TypeFor[T]().String()}); err != nil {
			return nil, err
		}
	}
	options := s.options
	direction := db.Asc
	if (options.Direction == "desc") != s.position.Before {
		direction = db.Desc
	}
	if s.grouping != nil {
		query, err = s.orderGroup(ctx, query.Reorder())
		if err != nil {
			return nil, err
		}
	}
	keyOrdered := false
	switch sort := s.sortQuery.(type) {
	case nil:
		if options.Sort != "" {
			query = query.OrderByDirection(options.Sort, direction)
			keyOrdered = options.Sort == key
		}
	case []string:
		for _, column := range sort {
			query = query.OrderByDirection(column, direction)
		}
		keyOrdered = slices.Contains(sort, key)
	case []*relatedValue:
		for _, value := range sort {
			sub, err := value.scalar()
			if err != nil {
				return nil, err
			}
			if direction == db.Desc {
				query = query.OrderBySubDesc(sub)
			} else {
				query = query.OrderBySub(sub)
			}
		}
	case func(context.Context, *model.Builder[T], db.Direction) *model.Builder[T]:
		// Laravel's immutable builders don't expose their orders separately.
		// Removing them must leave the original scope, filters and connection.
		ordered := sort(ctx, new(*query), direction)
		if ordered == nil || !reflect.DeepEqual(ordered.Reorder(), query.Reorder()) {
			return nil, errors.New("filament: a sort query may only change the ordering")
		}
		if s.grouping != nil {
			if err := checkGroupOrder(ctx, query, ordered); err != nil {
				return nil, err
			}
		}
		query = ordered
	default:
		return nil, errors.New("filament: the sort query must use the list model")
	}
	if !keyOrdered {
		query = query.OrderByDirection(key, direction)
	}

	return query, nil
}

func applyListConditions[T any](ctx context.Context, query *model.Builder[T], conditions []listCondition) (*model.Builder[T], error) {
	for _, condition := range conditions {
		value := condition.value
		if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func {
			results := callback.Call([]reflect.Value{reflect.ValueOf(ctx)})
			if err, _ := results[1].Interface().(error); err != nil {
				return nil, err
			}
			value = results[0].Interface()
		}
		query = query.WhereEq(condition.column, value)
	}

	return query, nil
}
