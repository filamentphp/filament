package forms

import (
	"cmp"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

// relationshipField holds the relationship settings [Select] and
// [CheckboxList] share.
type relationshipField[Self any] struct {
	self         Self
	relationship relationshipOptions
}

type relationshipOptions struct {
	association     *filament.Association
	load            func(*filament.Context, optionLookup) ([]SelectOption, error)
	nonPrimaryKey   bool
	picker          *fields.RecordSelect
	bindOption      func(*filament.Action, string)
	canEdit         func(*filament.Context, string) (bool, error)
	customLabels    bool
	validate        func() error
	title           filament.Prop[string]
	columns         []string
	preload         filament.Prop[bool]
	caseInsensitive *filament.Prop[bool]
	ignoreRecord    bool
	modify          any
	authorize       any
	label           func(*filament.Context, any) (SelectOption, error)
	description     func(*filament.Context, any) (any, error)
	pivot           filament.Prop[db.Values]
	metadata        optionRelationship
	filter          *filterRelationship
}

// filterRelationship marks the select of a table's relationship select
// filter, which reads options without a parent record, and its empty option.
type filterRelationship struct {
	emptyLabel *string
}

func init() {
	fields.FilterRelationship = func(field any, emptyOptionLabel *string) (string, string) {
		r := &field.(*Select).relationship
		r.filter = &filterRelationship{emptyLabel: emptyOptionLabel}

		return r.metadata.name, r.metadata.key.Column
	}
}

// emptyOption returns the empty option of a relationship filter when search,
// which may be nil, matches its label.
func (r *relationshipOptions) emptyOption(search *string) (SelectOption, bool) {
	if r.filter == nil || r.filter.emptyLabel == nil {
		return SelectOption{}, false
	}
	label := *r.filter.emptyLabel
	if search != nil && !strings.Contains(strings.ToLower(label), strings.ToLower(*search)) {
		return SelectOption{}, false
	}

	return NewSelectOption(fields.EmptyRelationshipOption, label), true
}

type optionLookup struct {
	table    *fields.TablePicker
	search   *string
	skip     int
	limit    int
	values   []string
	linked   bool
	lock     bool
	record   any
	selected func(any, any, bool)
}

// Relationship uses the parent's belongs_to or belongs_to_many relationship
// for options, selected labels and persistence. Users may choose any record in
// the relationship query unless AuthorizeOptionUsing restricts them. The title
// column can vary by context.
func (s *selectField[Self]) Relationship[Parent, Related any, V string | func(*filament.Context) (string, error)](name string, title V) Self {
	name = db.ColumnName(cmp.Or(name, s.stateName))
	fields.DefaultLabelFrom(s.self, name)
	r := &s.relationship
	r.title = filament.NewProp[string](title)
	r.modify, r.ignoreRecord = nil, false
	metadata, setupError := describeRelationship[Parent, Related](name, r.picker)
	r.metadata = metadata
	r.nonPrimaryKey = metadata.key.Column != metadata.primaryKey
	if !s.hasMultiple {
		s.multiple = filament.NewProp[bool](setupError == nil && metadata.foreignKey == "")
	}
	r.validate = func() error {
		if setupError != nil {
			return setupError
		}
		if r.authorize != nil {
			if authorize, ok := r.authorize.(func(*filament.Context, *Related) error); !ok || authorize == nil {
				return errors.New("filament: AuthorizeOptionUsing must use the related model")
			}
		}
		if column, fixed := r.title.Value(); fixed && column == "" && r.label == nil {
			return errMissingRelationshipLabel
		}
		if r.modify != nil {
			if modify, ok := r.modify.(func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related]); !ok || modify == nil {
				return errors.New("filament: the relationship modifier must use the related model")
			}
		}
		// A filter only reads options, so either kind of relationship suits a single or multiple filter.
		if multiple, fixed := s.multiple.Value(); r.picker == nil && r.filter == nil && fixed && multiple != (metadata.foreignKey == "") {
			return errors.New("filament: Multiple must match the relationship kind")
		}

		return nil
	}
	load := func(ctx *filament.Context, lookup optionLookup) ([]SelectOption, error) {
		if err := r.validate(); err != nil {
			return nil, err
		}
		if r.picker == nil && r.filter == nil {
			multiple, err := s.multiple.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if multiple != (metadata.foreignKey == "") || ctx.SubjectType() != reflect.TypeFor[Parent]() {
				return nil, errors.New("filament: the select's subject and Multiple setting must match the relationship")
			}
		}

		return relationshipChoices[Parent, Related](ctx, r, metadata, lookup)
	}
	labels := func(ctx *filament.Context, values []string) ([]SelectOption, error) {
		empty, hasEmpty := r.emptyOption(nil)
		if !hasEmpty || !slices.Contains(values, fields.EmptyRelationshipOption) {
			return load(ctx, optionLookup{values: values})
		}
		values = slices.DeleteFunc(slices.Clone(values), func(value string) bool { return value == fields.EmptyRelationshipOption })
		options := []SelectOption{}
		if len(values) > 0 {
			var err error
			if options, err = load(ctx, optionLookup{values: values}); err != nil {
				return nil, err
			}
		}

		return append([]SelectOption{empty}, options...), nil
	}
	s.optionLabels, r.customLabels, r.load = labels, false, load
	if r.picker != nil {
		bindRecordSelect[Parent, Related](s, metadata, load)
		return s.relationshipPages(load)
	}
	eligible := func(ctx *filament.Context, value string, lock bool) (*Related, error) {
		var record Related
		options, err := load(ctx, optionLookup{values: []string{value}, lock: lock, record: &record})
		if err != nil {
			return nil, err
		}
		options, err = s.checkedOptions(ctx, options)
		if err != nil {
			return nil, err
		}
		if len(options) != 1 || options[0].Value != value || options[0].Disabled {
			return nil, nil
		}
		// A custom label source can narrow the choices, never widen the relationship.
		if r.customLabels {
			enabled, err := s.hasEnabledLabel(ctx, value)
			if err != nil || !enabled {
				return nil, err
			}
		}

		return &record, nil
	}
	r.canEdit = func(ctx *filament.Context, value string) (bool, error) {
		record, err := eligible(ctx, value, false)

		return record != nil, err
	}
	r.bindOption = func(action *filament.Action, value string) {
		var resolve func(*filament.Context, bool) (*Related, error)
		if value != "" {
			resolve = func(ctx *filament.Context, lock bool) (*Related, error) {
				record, err := eligible(ctx, value, lock)
				if err == nil && record == nil {
					return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
				}

				return record, err
			}
		}
		fields.BindOption(action, filament.NewModelPersistence[Related](), resolve, func(ctx *filament.Context, saved *Related) error {
			key := keys.String(metadata.key.Value(reflect.ValueOf(saved).Elem()))
			if key == "" || value != "" && key != value {
				return auth.Allow(false)
			}
			record, err := eligible(ctx, key, false)
			if err != nil {
				return err
			}
			if record == nil || model.Keys([]Related{*record})[0] != model.Keys([]Related{*saved})[0] {
				return auth.Allow(false)
			}
			if value != "" {
				return nil
			}

			return s.selectCreated(ctx, key)
		})
	}
	r.association = &filament.Association{
		Name: name, ForeignKey: metadata.foreignKey,
		LinkedKeys: func(ctx *filament.Context) ([]any, error) {
			options, err := load(ctx, optionLookup{linked: true, limit: maxLabels + 1})
			if err != nil || len(options) > maxLabels {
				return nil, err
			}
			linked := make([]any, len(options))
			for index, option := range options {
				linked[index] = option.Key()
			}

			return linked, nil
		},
		AuthorizedKeys: func(ctx *filament.Context, value any) ([]any, error) {
			return s.authorizedKeys(ctx, value, labels)
		},
		PivotData: r.pivotData(metadata),
	}

	return s.relationshipPages(load)
}

func (s *selectField[Self]) relationshipPages(load func(*filament.Context, optionLookup) ([]SelectOption, error)) Self {
	return s.Options(func(ctx *filament.Context, search *string, page, perPage int) (SelectOptionPage, error) {
		if search != nil && *search == "" {
			search = nil
		}
		if search == nil {
			searchable, err := s.relationshipSearchable(ctx)
			if err != nil {
				return SelectOptionPage{}, err
			}
			preload, err := s.relationship.preload.Resolve(ctx)
			if err != nil || searchable && !preload {
				return SelectOptionPage{Options: []SelectOption{}}, err
			}
		}
		// A filter's empty option leads the first page, so the records after it shift back by one.
		empty, hasEmpty := s.relationship.emptyOption(search)
		skip := (page - 1) * perPage
		if hasEmpty && page == 1 {
			perPage--
		} else if hasEmpty {
			skip--
		}
		// Pages count only authorized options, so a later page rechecks the records before it.
		options, err := load(ctx, optionLookup{search: search, skip: skip, limit: perPage + 1})
		if err != nil {
			return SelectOptionPage{}, err
		}
		results := SelectOptionPage{Options: options}
		if len(options) > perPage {
			results = SelectOptionPage{Options: options[:perPage], HasMore: true}
		}
		if hasEmpty && page == 1 {
			results.Options = append([]SelectOption{empty}, results.Options...)
		}

		return results, nil
	})
}

// RelationshipWithoutTitle uses GetOptionLabelFromRecordUsing for labels and
// the related key for default ordering and searching.
func (s *selectField[Self]) RelationshipWithoutTitle[Parent, Related any](name string) Self {
	return s.Relationship[Parent, Related](name, "")
}

// Association supplies ModelPersistence with this field's link mapping.
func (f *relationshipField[Self]) Association() *filament.Association {
	return f.relationship.association
}

// AuthorizeOptionUsing checks each related record. Return an auth.Denial to
// omit the option. Other errors abort the request.
func (f *relationshipField[Self]) AuthorizeOptionUsing[T any](authorize func(ctx *filament.Context, record *T) error) Self {
	f.relationship.authorize = authorize

	return f.self
}

// WithoutAuthorizeOptionUsing removes the AuthorizeOptionUsing restriction.
func (f *relationshipField[Self]) WithoutAuthorizeOptionUsing() Self {
	f.relationship.authorize = nil

	return f.self
}

// RelationshipModifyQueryUsing filters or orders the scoped related models.
// The search text is nil outside a search.
func (f *relationshipField[Self]) RelationshipModifyQueryUsing[T any](modify func(ctx *filament.Context, query *model.Builder[T], search *string) *model.Builder[T]) Self {
	f.relationship.modify = modify

	return f.self
}

// RelationshipIgnoreRecord excludes the current record from a self-relationship.
func (s *selectField[Self]) RelationshipIgnoreRecord(ignore bool) Self {
	s.relationship.ignoreRecord = ignore

	return s.self
}

// GetOptionLabelFromRecordUsing replaces the title column with a label from the related record.
func (f *relationshipField[Self]) GetOptionLabelFromRecordUsing[T any, V string | filament.HTMLString](label func(ctx *filament.Context, record *T) (V, error)) Self {
	f.relationship.label = func(ctx *filament.Context, value any) (SelectOption, error) {
		record, ok := value.(*T)
		if !ok {
			return SelectOption{}, errors.New("filament: GetOptionLabelFromRecordUsing must use the related model")
		}
		text, err := label(ctx, record)

		return NewSelectOption("", text), err
	}

	return f.self
}

// WithoutGetOptionLabelFromRecordUsing restores the title column as the label.
func (f *relationshipField[Self]) WithoutGetOptionLabelFromRecordUsing() Self {
	f.relationship.label = nil

	return f.self
}

// Preload shows the first authorized options before the user searches.
func (s *Select) Preload[V bool | func(*filament.Context) (bool, error)](condition V) *Select {
	s.relationship.preload = filament.NewProp[bool](condition)

	return s
}

// ForceSearchCaseInsensitive controls whether relationship searches ignore case.
func (s *Select) ForceSearchCaseInsensitive[V bool | func(*filament.Context) (bool, error)](condition V) *Select {
	setting := filament.NewProp[bool](condition)
	s.relationship.caseInsensitive = &setting

	return s
}

// PivotData writes additional values on new and retained join rows.
func (f *relationshipField[Self]) PivotData[V db.Values | map[string]any | func(*filament.Context) (db.Values, error) | func(*filament.Context) (map[string]any, error)](data V) Self {
	switch value := any(data).(type) {
	case map[string]any:
		f.relationship.pivot = filament.NewProp[db.Values](db.Values(maps.Clone(value)))
	case db.Values:
		f.relationship.pivot = filament.NewProp[db.Values](maps.Clone(value))
	case func(*filament.Context) (map[string]any, error):
		f.relationship.pivot = filament.NewProp[db.Values](func(ctx *filament.Context) (db.Values, error) { return value(ctx) })
	default:
		f.relationship.pivot = filament.NewProp[db.Values](data)
	}

	return f.self
}

// pivotData resolves PivotData, which mustn't write the relationship's keys.
func (r *relationshipOptions) pivotData(metadata optionRelationship) func(*filament.Context) (db.Values, error) {
	return func(ctx *filament.Context) (db.Values, error) {
		pivot, err := r.pivot.Resolve(ctx)
		for column := range pivot {
			if !pivotColumn.MatchString(column) || strings.EqualFold(column, metadata.parentColumn) || strings.EqualFold(column, metadata.relatedColumn) {
				return nil, errors.New("filament: PivotData must use columns other than the relationship keys")
			}
		}

		return pivot, err
	}
}

func (r *relationshipOptions) configuredSetting() string {
	switch {
	case r.columns != nil:
		return "Searchable with columns"
	case r.authorize != nil:
		return "AuthorizeOptionUsing"
	case r.modify != nil:
		return "RelationshipModifyQueryUsing"
	case r.ignoreRecord:
		return "RelationshipIgnoreRecord"
	case r.label != nil:
		return "GetOptionLabelFromRecordUsing"
	case r.description != nil:
		return "GetOptionDescriptionFromRecordUsing"
	}
	if preload, fixed := r.preload.Value(); !fixed || preload {
		return "Preload"
	}
	if r.caseInsensitive != nil {
		if insensitive, fixed := r.caseInsensitive.Value(); !fixed || insensitive {
			return "ForceSearchCaseInsensitive"
		}
	}
	if pivot, fixed := r.pivot.Value(); !fixed || len(pivot) != 0 {
		return "PivotData"
	}

	return ""
}

func (s *selectField[Self]) relationshipSearchable(ctx *filament.Context) (bool, error) {
	// The options and both search flags must change together on a live render.
	key := struct {
		field          *selectField[Self]
		repeater, item string
	}{s, ctx.ParentRepeaterStatePath(), ctx.ParentRepeaterItemKey()}
	enabled, err := fields.Remember(ctx, key, func() (any, error) {
		if !s.hasSearchable {
			return s.multiple.Resolve(ctx)
		}

		return s.searchable.Resolve(ctx)
	})
	if err != nil {
		return false, err
	}

	return enabled.(bool), nil
}

func (s *selectField[Self]) authorizedKeys(ctx *filament.Context, value any, labels func(*filament.Context, []string) ([]SelectOption, error)) ([]any, error) {
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil || value == nil {
		return nil, err
	}

	return authorizedOptionKeys(ctx, value, multiple, func(ctx *filament.Context, values []string) ([]SelectOption, error) {
		options, err := labels(ctx, values)
		if err != nil {
			return nil, err
		}

		return s.checkedOptions(ctx, options)
	})
}

// authorizedOptionKeys returns the native key of each submitted value, one or
// a list, that options returns enabled, or [filament.ErrInvalidOption].
func authorizedOptionKeys(ctx *filament.Context, value any, multiple bool, options func(*filament.Context, []string) ([]SelectOption, error)) ([]any, error) {
	invalid := filament.ErrInvalidOption
	items := []any{value}
	if multiple {
		list := reflect.ValueOf(value)
		if list.Kind() != reflect.Slice || list.Len() > maxLabels {
			return nil, invalid
		}
		items = make([]any, list.Len())
		for index := range items {
			items[index] = list.Index(index).Interface()
		}
	}
	if len(items) == 0 {
		return nil, nil
	}
	values := make([]string, len(items))
	seen := map[string]bool{}
	for index, item := range items {
		key := reflect.ValueOf(item)
		if !keys.IsScalar(key.Kind()) {
			return nil, invalid
		}
		text := keys.String(key)
		if text == "" || seen[text] {
			return nil, invalid
		}
		seen[text] = true
		values[index] = text
	}
	checked, err := options(ctx, values)
	if err != nil {
		return nil, err
	}
	enabled := map[string]any{}
	for _, option := range checked {
		if !option.Disabled {
			enabled[option.Value] = option.Key()
		}
	}
	for index, text := range values {
		if items[index] = enabled[text]; items[index] == nil {
			return nil, invalid
		}
	}

	return items, nil
}

var errMissingRelationshipLabel = errors.New("filament: a relationship select requires a title column or GetOptionLabelFromRecordUsing")

var pivotColumn = regexp.MustCompile(`^[a-zA-Z_][a-zA-Z0-9_]*$`)

type optionRelationship struct {
	name, foreignKey, parentColumn, relatedColumn, scope string
	table                                                string
	join                                                 any
	columns                                              []string
	primaryKey                                           string
	key                                                  db.Field
	keyType                                              reflect.Type
}

func describeRelationship[Parent, Related any](name string, picker *fields.RecordSelect) (optionRelationship, error) {
	parent, related := reflect.TypeFor[Parent](), reflect.TypeFor[Related]()
	for _, field := range reflect.VisibleFields(parent) {
		if db.ColumnName(field.Name) != name {
			continue
		}
		kind, raw, _ := strings.Cut(field.Tag.Get("model"), ",")
		options := map[string]string{}
		for part := range strings.SplitSeq(raw, ",") {
			key, value, _ := strings.Cut(part, "=")
			options[key] = value
		}
		metadata := optionRelationship{name: name, scope: options["scope"]}
		if picker != nil {
			expected := "has_many"
			if picker.Verb == "attach" || picker.Verb == "detach" {
				expected = "belongs_to_many"
			}
			if kind != expected {
				return metadata, fmt.Errorf("filament: %s.%s must be a %s relationship", parent, name, expected)
			}
		}
		switch {
		case kind == "belongs_to" && field.Type == reflect.PointerTo(related):
			metadata.foreignKey = cmp.Or(options["foreign_key"], name+"_id")
		case picker != nil && kind == "has_many" && field.Type == reflect.SliceOf(related):
			metadata.foreignKey = cmp.Or(options["foreign_key"], db.ColumnName(parent.Name())+"_id")
		case kind == "belongs_to_many" && field.Type.Kind() == reflect.Slice:
			element := field.Type.Elem()
			if element != related {
				if element.Kind() != reflect.Struct || element.NumField() != 2 {
					return metadata, errors.New("filament: unexpected related model")
				}
				embedded, join := element.Field(0), element.Field(1)
				if join.Anonymous && join.Type == related {
					embedded, join = join, embedded
				}
				if !embedded.Anonymous || embedded.Type != related || join.Tag.Get("model") != "join" {
					return metadata, errors.New("filament: unexpected join model")
				}
				metadata.join = reflect.New(join.Type).Interface()
			}
			metadata.parentColumn = cmp.Or(options["parent_column"], db.ColumnName(parent.Name())+"_id")
			metadata.relatedColumn = cmp.Or(options["related_column"], db.ColumnName(related.Name())+"_id")
			if picker != nil {
				reserved := map[string]bool{"id": true, "recordid": true, strings.ToLower(metadata.parentColumn): true, strings.ToLower(metadata.relatedColumn): true}
				for _, attribute := range picker.PivotAttributes.([]*filament.Attribute) {
					column := attribute.Name()
					if !pivotColumn.MatchString(column) || reserved[strings.ToLower(column)] || attribute.Type(metadata.join) == nil {
						return metadata, fmt.Errorf("filament: AllowPivotAttributes requires distinct non-key columns declared on the join model, got %q", column)
					}
					reserved[strings.ToLower(column)] = true
				}
			}
			metadata.table = options["table"]
			if metadata.table == "" {
				names := []string{db.ColumnName(parent.Name()), db.ColumnName(related.Name())}
				slices.Sort(names)
				metadata.table = strings.Join(names, "_")
			}
		default:
			return metadata, fmt.Errorf("filament: %s.%s must be a belongs_to or belongs_to_many relationship of %s", parent, name, related)
		}
		key, err := model.KeyField(related)
		if err != nil {
			return metadata, err
		}
		for _, column := range db.Fields(related) {
			metadata.columns = append(metadata.columns, column.Column)
			if slices.Equal(column.Index, key.Index) {
				metadata.primaryKey = column.Column
			}
			if column.Column == options["owner_key"] || options["owner_key"] == "" && slices.Equal(column.Index, key.Index) {
				metadata.key = column
				metadata.keyType = related.FieldByIndex(column.Index).Type
				if !keys.IsScalar(metadata.keyType.Kind()) {
					return metadata, errors.New("filament: relationship keys must be strings or integers")
				}
			}
		}
		if metadata.keyType != nil && metadata.primaryKey != "" {
			return metadata, nil
		}
	}

	return optionRelationship{}, fmt.Errorf("filament: invalid relationship %s.%s", parent, name)
}

// Convert integer selectors before querying so malformed or overflowing input
// cannot cause a database conversion error or match a coerced value.
func (m optionRelationship) selectors(values []string) []any {
	selectors := make([]any, 0, len(values))
	for _, value := range values {
		switch kind := m.keyType.Kind(); {
		case kind == reflect.String:
			selectors = append(selectors, value)
		case kind <= reflect.Int64:
			if key, err := strconv.ParseInt(value, 10, m.keyType.Bits()); err == nil {
				selectors = append(selectors, key)
			}
		default:
			if key, err := strconv.ParseUint(value, 10, m.keyType.Bits()); err == nil {
				selectors = append(selectors, key)
			}
		}
	}

	return selectors
}

func relationshipChoices[Parent, Related any](ctx *filament.Context, settings *relationshipOptions, metadata optionRelationship, lookup optionLookup) ([]SelectOption, error) {
	// A filter's options belong to a blank record of the filtered model.
	var parent *Parent
	var err error
	if settings.filter == nil {
		parent, err = ctx.Subject[Parent]()
		if err != nil {
			return nil, err
		}
	}
	base, err := ctx.NewQuery[Related]()
	if err != nil {
		return nil, err
	}
	key := metadata.key.Column
	// MySQL rejects LIMIT directly inside an IN subquery.
	optionKeys := func(query *model.Builder[Related]) *db.Query {
		// Keep the model's qualified projection: PostgreSQL requires DISTINCT to
		// select every column the modifier or the picker orders by.
		// tenantquery:allow db.TableSub: These keys only narrow the tenant-scoped query.
		return db.TableSub(query.Select(metadata.columns...), "relationship_options").Select(key)
	}
	var pivots *model.Builder[Related]
	if settings.picker != nil {
		if parent == nil {
			return nil, errors.New("filament: relationship actions require a saved parent")
		}
		duplicates, err := settings.picker.Duplicates.(filament.Prop[bool]).Resolve(ctx)
		if err != nil {
			return nil, err
		}
		linked, err := relationshipLinks[Related](ctx, parent, metadata)
		if err != nil {
			return nil, err
		}
		if lookup.lock {
			linked = linked.LockForUpdate()
		}
		switch settings.picker.Verb {
		case "detach", "dissociate":
			metadata.scope = "" // The native query already includes any join-row restrictions.
			if duplicates {
				if lookup.values != nil {
					ids := optionRelationship{keyType: reflect.TypeFor[int64]()}
					linked = linked.WhereIn(metadata.table+".id", ids.selectors(lookup.values))
				}
				pivots = linked
			}
			base = base.WhereIn(key, optionKeys(linked))
		default:
			if !duplicates {
				base = base.WhereNotIn(key, optionKeys(linked))
			}
		}
	}
	if metadata.scope != "" {
		method := reflect.ValueOf(new(Related)).MethodByName(metadata.scope)
		if !method.IsValid() {
			return nil, fmt.Errorf("filament: missing relationship scope %s", metadata.scope)
		}
		scope, ok := method.Interface().(func(*model.Builder[Related]) *model.Builder[Related])
		if !ok {
			return nil, fmt.Errorf("filament: invalid relationship scope %s", metadata.scope)
		}
		candidates := base
		if settings.picker != nil && settings.picker.Verb == "attach" {
			// A candidate has no join row yet. Evaluate the entire scope with NULL join
			// columns, never with values borrowed from another link to the same record.
			candidates = candidates.LeftJoinOn(metadata.table, func(join *db.Query) *db.Query {
				return join.WhereRaw("1 = 0")
			})
		}
		base = base.WhereIn(key, optionKeys(candidates.Scope(scope)))
	}
	if settings.ignoreRecord && parent != nil && reflect.TypeFor[Parent]() == reflect.TypeFor[Related]() {
		base = base.WhereNe(key, metadata.key.Value(reflect.ValueOf(parent).Elem()).Interface())
	}
	query := base
	if settings.modify != nil {
		modify := settings.modify.(func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related])
		var invalid bool
		query = base.Scope(func(query *model.Builder[Related]) *model.Builder[Related] {
			modified := modify(ctx.Clone(), query, lookup.search)
			invalid = modified == nil

			return cmp.Or(modified, query)
		})
		if invalid {
			return nil, errors.New("filament: the relationship query modifier returned nil")
		}
		query = query.On(nil) // Use the request connection even for a replacement builder.
	}
	title, err := settings.title.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if title == "" && settings.label == nil {
		return nil, errMissingRelationshipLabel
	}
	title = cmp.Or(title, key)
	var label db.Field
	if settings.label == nil && !lookup.linked {
		for _, field := range db.Fields(reflect.TypeFor[Related]()) {
			if field.Column == title {
				label = field
				break
			}
		}
		if label.Column == "" {
			return nil, fmt.Errorf("filament: no relationship title column %q", title)
		}
	}
	listing := !lookup.linked && lookup.values == nil && lookup.table == nil
	searching := lookup.search != nil && *lookup.search != ""
	if settings.modify != nil && (!listing || searching) {
		// Match Chunk's primary key tie-breaker so every lookup uses the same window.
		base = base.WhereIn(key, optionKeys(query.OrderBy(title).OrderBy(metadata.primaryKey)))
	}
	if lookup.table != nil {
		lookup.table.Query = base
		lookup.table.DefaultQuery = func(table any) { table.(*filament.Table).Query[Related](base) }

		return nil, nil
	}
	if !listing {
		// Keep the tenant and exact selectors outside even a replacement query or UNION.
		query = base
		if lookup.linked {
			if parent == nil {
				return []SelectOption{}, nil
			}
			// tenantquery:allow model.Related: Intersect this parent's native links with the tenant-scoped query above.
			query = query.WhereIn(key, optionKeys(model.Related[Related](parent, metadata.name))).OrderBy(key)
		} else {
			if pivots == nil {
				query = query.WhereIn(key, metadata.selectors(lookup.values))
			}
			if lookup.lock {
				query = query.LockForUpdate()
			}
		}
	} else {
		if searching {
			columns := settings.columns
			if settings.picker != nil && len(columns) == 0 {
				columns, err = settings.picker.Columns.(filament.Prop[[]string]).Resolve(ctx)
				if err != nil {
					return nil, err
				}
			}
			if len(columns) == 0 {
				columns = []string{title}
			}
			insensitive := true
			if settings.caseInsensitive != nil {
				insensitive, err = settings.caseInsensitive.Resolve(ctx)
				if err != nil {
					return nil, err
				}
			}
			match := func(group *model.Builder[Related]) *model.Builder[Related] {
				for _, column := range columns {
					if insensitive {
						group = group.OrWhereLike(column, "%"+*lookup.search+"%", false)
					} else {
						group = group.OrWhere(column, "like", "%"+*lookup.search+"%")
					}
				}

				return group
			}
			base = base.WhereGroup(match)
			if settings.modify == nil {
				query = base
			} else {
				// Keep the modifier's ordering but apply its offset only in the subquery.
				query = query.Offset(0).WhereIn(key, base.Select(key))
			}
		}
		query = query.OrderBy(title)
	}
	options := []SelectOption{}
	seen := map[string]bool{}
	authorize, _ := settings.authorize.(func(*filament.Context, *Related) error)
	for records, err := range query.Chunk(ctx, cmp.Or(lookup.limit, maxLabels+1)) {
		if err != nil {
			return nil, err
		}
		if listing && settings.modify != nil {
			// A UNION can add rows outside the builder's WHERE. Keep its ordering,
			// but only authorize records from the original scoped query.
			allowed, err := base.WhereIn(key, relationshipKeys(metadata, records)).Get(ctx)
			if err != nil {
				return nil, err
			}
			visible := map[any]Related{}
			for _, record := range allowed {
				visible[metadata.key.Value(reflect.ValueOf(record)).Interface()] = record
			}
			filtered := records[:0]
			for _, record := range records {
				if actual, ok := visible[metadata.key.Value(reflect.ValueOf(record)).Interface()]; ok {
					if settings.picker != nil {
						record = actual
					}
					filtered = append(filtered, record)
				}
			}
			records = filtered
		}
		var ids map[string][]int64
		if pivots != nil {
			ids, err = pivotIDs(ctx, pivots, metadata, records)
			if err != nil {
				return nil, err
			}
		}
		for _, record := range records {
			value := metadata.key.Value(reflect.ValueOf(record))
			text := keys.String(value)
			if seen[text] {
				continue
			}
			if lookup.record != nil {
				if text != lookup.values[0] {
					continue
				}
				*lookup.record.(*Related) = record
			}
			seen[text] = true
			if authorize != nil {
				if err := authorize(ctx.Clone(), &record); err != nil {
					if _, denied := errors.AsType[*auth.Denial](err); denied {
						continue
					}

					return nil, err
				}
			}
			count := 1
			if pivots != nil {
				count = len(ids[text])
			}
			if lookup.skip >= count {
				lookup.skip -= count
				continue
			}
			var option SelectOption
			if !lookup.linked {
				if settings.label != nil {
					option, err = settings.label(ctx.Clone(), &record)
					if err != nil {
						return nil, err
					}
				} else if attribute := reflect.Indirect(label.Value(reflect.ValueOf(record))); attribute.IsValid() {
					option.Label = fmt.Sprint(attribute.Interface())
				}
				if listing && settings.description != nil {
					description, err := settings.description(ctx.Clone(), &record)
					if err != nil {
						return nil, err
					}
					fields.SetOptionDescription(&option, description)
				}
			}
			start := lookup.skip
			lookup.skip = 0
			for index := start; index < count; index++ {
				choice := option
				if pivots != nil {
					id := ids[text][index]
					choice = NewSelectOption(id, option.Label+" #"+strconv.FormatInt(id, 10))
				} else {
					fields.SetOptionKey(&choice, text, value.Interface())
				}
				if lookup.selected != nil {
					lookup.selected(choice.Key(), &record, pivots != nil)
				}
				options = append(options, choice)
				if len(options) == lookup.limit {
					return options, nil
				}
			}
		}
	}

	return options, nil
}

func relationshipKeys[T any](metadata optionRelationship, records []T) []any {
	values := make([]any, len(records))
	for index, record := range records {
		values[index] = metadata.key.Value(reflect.ValueOf(record)).Interface()
	}

	return values
}
