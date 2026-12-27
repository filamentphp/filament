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

type relationshipOptions struct {
	association     *filament.Association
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
	pivot           filament.Prop[db.Values]
}

type optionLookup struct {
	search *string
	skip   int
	limit  int
	values []string
	linked bool
	lock   bool
	record any
}

// Relationship uses the parent's belongs_to or belongs_to_many relationship
// for options, selected labels and persistence. Set AuthorizeOptionUsing even
// when the relationship has a scope. The title column can vary by context.
func (s *Select) Relationship[Parent, Related any, V string | func(*filament.Context) (string, error)](name string, title V) *Select {
	name = db.ColumnName(cmp.Or(name, s.stateName))
	fields.DefaultLabelFrom(s, name)
	r := &s.relationship
	r.title = filament.NewProp[string](title)
	r.modify, r.ignoreRecord = nil, false
	metadata, setupError := describeRelationship[Parent, Related](name)
	if !s.hasMultiple {
		s.multiple = filament.NewProp[bool](setupError == nil && metadata.foreignKey == "")
	}
	r.validate = func() error {
		if setupError != nil {
			return setupError
		}
		if authorize, ok := r.authorize.(func(*filament.Context, *Related) error); !ok || authorize == nil {
			return fmt.Errorf("filament: a relationship select requires AuthorizeOptionUsing for %s", reflect.TypeFor[Related]())
		}
		if column, fixed := r.title.Value(); fixed && column == "" && r.label == nil {
			return errMissingRelationshipLabel
		}
		if r.modify != nil {
			if modify, ok := r.modify.(func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related]); !ok || modify == nil {
				return errors.New("filament: the relationship modifier must use the related model")
			}
		}
		if multiple, fixed := s.multiple.Value(); fixed && multiple != (metadata.foreignKey == "") {
			return errors.New("filament: Multiple must match the relationship kind")
		}

		return nil
	}
	load := func(ctx *filament.Context, lookup optionLookup) ([]SelectOption, error) {
		if err := r.validate(); err != nil {
			return nil, err
		}
		multiple, err := s.multiple.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if multiple != (metadata.foreignKey == "") || ctx.SubjectType() != reflect.TypeFor[Parent]() {
			return nil, errors.New("filament: the select's subject and Multiple setting must match the relationship")
		}

		return relationshipChoices[Parent, Related](ctx, r, metadata, lookup)
	}
	labels := func(ctx *filament.Context, values []string) ([]SelectOption, error) {
		return load(ctx, optionLookup{values: values})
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
			options, err := load(ctx, optionLookup{linked: true})
			linked := make([]any, len(options))
			for index, option := range options {
				linked[index] = option.Key()
			}

			return linked, err
		},
		AuthorizedKeys: func(ctx *filament.Context, value any) ([]any, error) {
			return s.authorizedKeys(ctx, value, labels)
		},
		PivotData: func(ctx *filament.Context) (db.Values, error) {
			pivot, err := r.pivot.Resolve(ctx)
			for column := range pivot {
				if !pivotColumn.MatchString(column) || strings.EqualFold(column, metadata.parentColumn) || strings.EqualFold(column, metadata.relatedColumn) {
					return nil, errors.New("filament: PivotData must use columns other than the relationship keys")
				}
			}

			return pivot, err
		},
	}
	s.optionLabels, r.customLabels = labels, false

	return s.Options(func(ctx *filament.Context, search *string, page, perPage int) (SelectOptionPage, error) {
		if search != nil && *search == "" {
			search = nil
		}
		if search == nil {
			searchable, err := s.relationshipSearchable(ctx)
			if err != nil {
				return SelectOptionPage{}, err
			}
			preload, err := r.preload.Resolve(ctx)
			if err != nil || searchable && !preload {
				return SelectOptionPage{Options: []SelectOption{}}, err
			}
		}
		// Pages count only authorized options, so a later page rechecks the records before it.
		options, err := load(ctx, optionLookup{search: search, skip: (page - 1) * perPage, limit: perPage + 1})
		if err != nil || len(options) <= perPage {
			return SelectOptionPage{Options: options}, err
		}

		return SelectOptionPage{Options: options[:perPage], HasMore: true}, nil
	})
}

// RelationshipWithoutTitle uses GetOptionLabelFromRecordUsing for labels and
// the related key for default ordering and searching.
func (s *Select) RelationshipWithoutTitle[Parent, Related any](name string) *Select {
	return s.Relationship[Parent, Related](name, "")
}

// Association supplies ModelPersistence with this field's link mapping.
func (s *Select) Association() *filament.Association { return s.relationship.association }

// AuthorizeOptionUsing checks each related record. Return an auth.Denial to
// omit the option. Other errors abort the request.
func (s *Select) AuthorizeOptionUsing[T any](authorize func(ctx *filament.Context, record *T) error) *Select {
	s.relationship.authorize = authorize

	return s
}

// RelationshipModifyQueryUsing filters or orders the scoped related models.
// The search text is nil outside a search.
func (s *Select) RelationshipModifyQueryUsing[T any](modify func(ctx *filament.Context, query *model.Builder[T], search *string) *model.Builder[T]) *Select {
	s.relationship.modify = modify

	return s
}

// RelationshipIgnoreRecord excludes the current record from a self-relationship.
func (s *Select) RelationshipIgnoreRecord(ignore bool) *Select {
	s.relationship.ignoreRecord = ignore

	return s
}

// GetOptionLabelFromRecordUsing replaces the title column with a label from the related record.
func (s *Select) GetOptionLabelFromRecordUsing[T any, V string | filament.HTMLString](label func(ctx *filament.Context, record *T) (V, error)) *Select {
	s.relationship.label = func(ctx *filament.Context, value any) (SelectOption, error) {
		record, ok := value.(*T)
		if !ok {
			return SelectOption{}, errors.New("filament: GetOptionLabelFromRecordUsing must use the related model")
		}
		text, err := label(ctx, record)

		return NewSelectOption("", text), err
	}

	return s
}

// WithoutGetOptionLabelFromRecordUsing restores the title column as the label.
func (s *Select) WithoutGetOptionLabelFromRecordUsing() *Select {
	s.relationship.label = nil

	return s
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
func (s *Select) PivotData[V db.Values | map[string]any | func(*filament.Context) (db.Values, error) | func(*filament.Context) (map[string]any, error)](data V) *Select {
	switch value := any(data).(type) {
	case map[string]any:
		s.relationship.pivot = filament.NewProp[db.Values](db.Values(maps.Clone(value)))
	case db.Values:
		s.relationship.pivot = filament.NewProp[db.Values](maps.Clone(value))
	case func(*filament.Context) (map[string]any, error):
		s.relationship.pivot = filament.NewProp[db.Values](func(ctx *filament.Context) (db.Values, error) { return value(ctx) })
	default:
		s.relationship.pivot = filament.NewProp[db.Values](data)
	}

	return s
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

func (s *Select) relationshipSearchable(ctx *filament.Context) (bool, error) {
	// The options and both search flags must change together on a live render.
	key := struct {
		field          *Select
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

func (s *Select) authorizedKeys(ctx *filament.Context, value any, labels func(*filament.Context, []string) ([]SelectOption, error)) ([]any, error) {
	invalid := filament.ErrInvalidOption
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil || value == nil {
		return nil, err
	}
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
	options, err := labels(ctx, values)
	if err != nil {
		return nil, err
	}
	options, err = s.checkedOptions(ctx, options)
	if err != nil {
		return nil, err
	}
	enabled := map[string]any{}
	for _, option := range options {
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
	primaryKey                                           string
	key                                                  db.Field
	keyType                                              reflect.Type
}

func describeRelationship[Parent, Related any](name string) (optionRelationship, error) {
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
		switch {
		case kind == "belongs_to" && field.Type == reflect.PointerTo(related):
			metadata.foreignKey = cmp.Or(options["foreign_key"], name+"_id")
		case kind == "belongs_to_many" && field.Type.Kind() == reflect.Slice:
			element := field.Type.Elem()
			if element != related {
				if element.Kind() != reflect.Struct || element.NumField() != 2 {
					return metadata, errors.New("filament: unexpected related model")
				}
				embedded, ok := element.FieldByName(related.Name())
				if !ok || !embedded.Anonymous || embedded.Type != related || element.Field(1-embedded.Index[0]).Tag.Get("model") != "join" {
					return metadata, errors.New("filament: unexpected join model")
				}
			}
			metadata.parentColumn = cmp.Or(options["parent_column"], db.ColumnName(parent.Name())+"_id")
			metadata.relatedColumn = cmp.Or(options["related_column"], db.ColumnName(related.Name())+"_id")
		default:
			return metadata, fmt.Errorf("filament: %s.%s must be a belongs_to or belongs_to_many relationship of %s", parent, name, related)
		}
		key, err := model.KeyField(related)
		if err != nil {
			return metadata, err
		}
		for _, column := range db.Fields(related) {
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
	parent, err := ctx.Subject[Parent]()
	if err != nil {
		return nil, err
	}
	base, err := ctx.NewQuery[Related]()
	if err != nil {
		return nil, err
	}
	key := metadata.key.Column
	// MySQL rejects LIMIT directly inside an IN subquery.
	optionKeys := func(query *model.Builder[Related]) *db.Query {
		// tenantquery:allow db.TableSub: These keys only narrow the tenant-scoped query.
		return db.TableSub(query.Select(key), "relationship_options").Select(key)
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
		base = base.WhereIn(key, optionKeys(base.Scope(scope)))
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
	listing := !lookup.linked && lookup.values == nil
	searching := lookup.search != nil && *lookup.search != ""
	if settings.modify != nil && (!listing || searching) {
		// Match Chunk's primary key tie-breaker so every lookup uses the same window.
		base = base.WhereIn(key, optionKeys(query.OrderBy(title).OrderBy(metadata.primaryKey)))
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
			query = query.WhereIn(key, metadata.selectors(lookup.values))
			if lookup.lock {
				query = query.LockForUpdate()
			}
		}
	} else {
		if searching {
			columns := settings.columns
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
	authorize := settings.authorize.(func(*filament.Context, *Related) error)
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
			visible := map[any]bool{}
			for _, value := range relationshipKeys(metadata, allowed) {
				visible[value] = true
			}
			filtered := records[:0]
			for _, record := range records {
				if visible[metadata.key.Value(reflect.ValueOf(record)).Interface()] {
					filtered = append(filtered, record)
				}
			}
			records = filtered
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
			if err := authorize(ctx.Clone(), &record); err != nil {
				if _, denied := errors.AsType[*auth.Denial](err); denied {
					continue
				}

				return nil, err
			}
			if lookup.skip > 0 {
				lookup.skip--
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
			}
			fields.SetOptionKey(&option, text, value.Interface())
			options = append(options, option)
			if len(options) == lookup.limit {
				return options, nil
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
