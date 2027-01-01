package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// Importer declares a model and its CSV columns. Model returns the zero value of the model type.
type Importer[T any] interface {
	Model() T
	Columns() []*ImportColumn
}

// ImportResolution is a create, update or skip decision. A zero resolution is invalid.
type ImportResolution[T any] struct {
	operation string
	record    T
}

// ImportCreate selects a new record for the row, the default when ResolveRecord is absent.
func ImportCreate[T any]() ImportResolution[T] { return ImportResolution[T]{operation: "create"} }

// ImportSkip counts the row as skipped without saving a record or reporting a failure.
func ImportSkip[T any]() ImportResolution[T] { return ImportResolution[T]{operation: "skip"} }

// ImportUpdate selects a record by key. The worker reloads it within the current scope before writing.
func ImportUpdate[T any](record T) ImportResolution[T] {
	return ImportResolution[T]{operation: "update", record: record}
}

// RowImportFailed rejects one row with a user-facing explanation for the failure CSV.
type RowImportFailed string

// Error returns the explanation before sensitive values are masked in the failure CSV.
func (e RowImportFailed) Error() string { return string(e) }

type importRowKey struct{}

type importRow struct {
	options, data    map[string]any
	original, mapped map[string]string
}

// ImportOptions returns validated options with Action.Options overrides.
func (c *Context) ImportOptions() map[string]any {
	row, _ := c.Value(importRowKey{}).(*importRow)
	if row == nil {
		return nil
	}

	return cloneValue(row.options).(map[string]any)
}

// ImportData returns the current row, keyed by column name. Hooks may change mapped values.
func (c *Context) ImportData() map[string]any {
	row, _ := c.Value(importRowKey{}).(*importRow)
	if row == nil {
		return nil
	}

	return row.data
}

// OriginalImportData returns all original strings under their CSV headings, including unmapped cells.
func (c *Context) OriginalImportData() map[string]string {
	row, _ := c.Value(importRowKey{}).(*importRow)
	if row == nil {
		return nil
	}

	return maps.Clone(row.original)
}

type boundImporter[T any] struct {
	definition Importer[T]
	settings   *importSettings
	resource   *Resource[T]
	// parent keeps a nested resource's imported rows in its parent record.
	parent *parentRelationship
}

type (
	importResolver[T any] interface {
		ResolveRecord(*Context, *model.Builder[T]) (ImportResolution[T], error)
	}
	importAuthorization        interface{ AuthorizeCreate(*Context) error }
	importView[T any]          interface{ AuthorizeView(*Context, *T) error }
	importEdit[T any]          interface{ AuthorizeEdit(*Context, *T) error }
	importNotificationBody     interface{ CompletedNotificationBody(int, int, int) string }
	importNotificationModifier interface {
		ModifyCompletedNotification(*Notification, int, int, int)
	}
	importValidationRules interface {
		ValidationRules(*Context) (map[string][]validation.Rule, error)
	}
	importMessages       interface{ ValidationMessages() map[string]string }
	importAttributes     interface{ ValidationAttributes() map[string]string }
	importBeforeValidate interface{ BeforeValidate(*Context) error }
	importAfterValidate  interface{ AfterValidate(*Context) error }
	importBeforeFill     interface{ BeforeFill(*Context) error }
	importAfterFill      interface{ AfterFill(*Context) error }
	importBeforeSave     interface{ BeforeSave(*Context) error }
	importAfterSave      interface{ AfterSave(*Context) error }
	importBeforeCreate   interface{ BeforeCreate(*Context) error }
	importAfterCreate    interface{ AfterCreate(*Context) error }
	importBeforeUpdate   interface{ BeforeUpdate(*Context) error }
	importAfterUpdate    interface{ AfterUpdate(*Context) error }
	importFill           interface{ FillRecord(*Context) error }
	importSave           interface{ SaveRecord(*Context) error }
)

func checkImporterHooks[T any](definition Importer[T]) {
	checkFileHooks("importer", definition,
		reflect.TypeFor[importResolver[T]](), reflect.TypeFor[exporterOptions](),
		reflect.TypeFor[importAuthorization](), reflect.TypeFor[importView[T]](), reflect.TypeFor[importEdit[T]](),
		reflect.TypeFor[exporterNotificationTitle](), reflect.TypeFor[importNotificationBody](), reflect.TypeFor[importNotificationModifier](),
		reflect.TypeFor[importValidationRules](), reflect.TypeFor[importMessages](), reflect.TypeFor[importAttributes](),
		reflect.TypeFor[importBeforeValidate](), reflect.TypeFor[importAfterValidate](),
		reflect.TypeFor[importBeforeFill](), reflect.TypeFor[importAfterFill](),
		reflect.TypeFor[importBeforeSave](), reflect.TypeFor[importAfterSave](),
		reflect.TypeFor[importBeforeCreate](), reflect.TypeFor[importAfterCreate](),
		reflect.TypeFor[importBeforeUpdate](), reflect.TypeFor[importAfterUpdate](),
		reflect.TypeFor[importFill](), reflect.TypeFor[importSave]())
}

func (i boundImporter[T]) columns(ctx *Context, options map[string]any) (*Context, []*ImportColumn, error) {
	columns := i.definition.Columns()
	seen := map[string]bool{}
	for _, column := range columns {
		if column == nil || seen[column.name] {
			return nil, nil, errors.New("filament: import columns need unique names")
		}
		seen[column.name] = true
	}
	here := recordContext[T](ctx, nil)
	here.Context = context.WithValue(ctx.Context, importRowKey{}, &importRow{options: options})

	return here, columns, nil
}

func (i boundImporter[T]) row(ctx *Context, columns []*ImportColumn, values, original map[string]string) (bool, error) {
	if i.resource != nil {
		if err := i.resource.AuthorizeViewAny(ctx); err != nil {
			return false, err
		}
	}
	data := make(map[string]any, len(values))
	for key, value := range values {
		data[key] = value
	}
	row := &importRow{data: data, mapped: values, original: original, options: ctx.Value(importRowKey{}).(*importRow).options}
	current := recordContext[T](ctx, nil)
	current.where.container = nil
	current.Context = context.WithValue(ctx.Context, importRowKey{}, row)
	for _, column := range columns {
		if value, ok := values[column.name]; ok {
			cast, err := column.CastState(current, value)
			if err != nil {
				return false, err
			}
			data[column.name] = cast
		}
	}
	current.State = NewFormState(data)
	decision := ImportCreate[T]()
	if resolver, ok := i.definition.(importResolver[T]); ok {
		query, err := current.NewQuery[T]()
		if err != nil {
			return false, err
		}
		if i.resource != nil {
			resourceQuery, err := i.resource.query(current, nil, nil, PaginationModeDefault)
			if err != nil {
				return false, err
			}
			scope, err := current.TenantScope[T]()
			if err != nil {
				return false, err
			}
			query = scope(resourceQuery)
		}
		decision, err = resolver.ResolveRecord(current, query)
		if err != nil {
			return false, err
		}
	}
	var stored *T
	switch decision.operation {
	case "skip":
		return false, nil
	case "create":
	case "update":
		// Take only the key: the resolver may have loaded an unscoped or modified record.
		key := model.Keys([]T{decision.record})[0]
		if i.resource != nil {
			var err error
			stored, err = i.resource.viewableRecord(current, key, true)
			if err != nil {
				return false, err
			}
			if stored == nil {
				return false, auth.DenyAsNotFound()
			}
		} else {
			query, err := current.NewQuery[T]()
			if err != nil {
				return false, err
			}
			fresh, err := query.LockForUpdate().Find(current, key)
			if err != nil {
				return false, err
			}
			stored = &fresh
		}
	default:
		return false, errors.New("filament: an importer must create, update or skip")
	}
	persistence := NewModelPersistence[T]().AuthorizeUsing(func(ctx *Context, _ PersistenceOperation) error {
		if stored == nil {
			if i.resource != nil {
				if err := i.resource.AuthorizeCreate(ctx); err != nil {
					return err
				}
			}
			if policy, ok := i.definition.(importAuthorization); ok {
				return policy.AuthorizeCreate(ctx)
			}

			return nil
		}
		if policy, ok := i.definition.(importView[T]); ok {
			if err := policy.AuthorizeView(ctx, stored); err != nil {
				return err
			}
		}
		if i.resource != nil {
			if err := i.resource.AuthorizeEdit(ctx, stored); err != nil {
				return err
			}
		}
		if policy, ok := i.definition.(importEdit[T]); ok {
			return policy.AuthorizeEdit(ctx, stored)
		}

		return nil
	})
	record := new(T)
	if stored != nil {
		// Keep the locked model untouched for authorization, even when a hook mutates a field in place.
		record = cloneValue(stored).(*T)
	}
	persistence.save = func(ctx *Context) (*T, error) {
		// Replace the persistence subject rather than exposing the original as ParentSubject.
		here := recordContext(ctx, record)
		here.subject.parent = ctx.subject.parent

		return record, i.write(here, columns, row, record, stored)
	}
	if _, err := persistence.write(current, stored, NewFormState(data), nil); err != nil {
		return false, err
	}
	here := recordContext(current, record)
	here.State = NewFormState(data)
	if hook, ok := i.definition.(importAfterSave); ok {
		if err := hook.AfterSave(here); err != nil {
			return false, err
		}
	}
	var err error
	if hook, ok := i.definition.(importAfterCreate); ok && stored == nil {
		err = hook.AfterCreate(here)
	} else if hook, ok := i.definition.(importAfterUpdate); ok && stored != nil {
		err = hook.AfterUpdate(here)
	}
	if err == nil && i.parent != nil {
		// A row that left its parent, including through a hook, is refused and rolled back.
		err = i.parent.check(current, record, true)
	}

	return err == nil, err
}

func (i boundImporter[T]) write(ctx *Context, columns []*ImportColumn, row *importRow, record, stored *T) error {
	var registered attributeDefinitions
	if i.resource != nil && i.resource.attributes != nil {
		attributes, err := i.resource.attributes(ctx)
		if err != nil {
			return err
		}
		registered, err = resolveAttributeGroups(ctx, attributes, nil, false)
		if err != nil {
			return err
		}
	}
	var mapped []*ImportColumn
	for _, column := range columns {
		if _, present := row.mapped[column.name]; !present {
			if stored == nil {
				required, err := column.newOnly.Resolve(ctx)
				if err != nil {
					return err
				}
				if required {
					label, err := column.GetLabel(ctx)
					if err != nil {
						return err
					}

					return RowImportFailed(localization.Get(ctx, "filament-actions::import.failure_csv.column_mapping_required_for_new_record", "attribute", label))
				}
			}

			continue
		}
		mapped = append(mapped, column)
		if column.attribute != nil {
			if err := column.attribute.UpdateAuthorization(ctx, stored); err != nil {
				return err
			}
		}
	}
	var remaining attributeDefinitions
	for _, attribute := range registered {
		if slices.ContainsFunc(mapped, func(column *ImportColumn) bool { return strings.EqualFold(attribute.name, column.name) }) {
			if err := attribute.UpdateAuthorization(ctx, stored); err != nil {
				return err
			}
		} else {
			remaining = append(remaining, attribute)
		}
	}
	if hook, ok := i.definition.(importBeforeValidate); ok {
		if err := hook.BeforeValidate(ctx); err != nil {
			return err
		}
	}
	ctx.State = NewFormState(row.data)
	related, err := i.validate(ctx, mapped, row.data)
	if err != nil {
		return err
	}
	if hook, ok := i.definition.(importAfterValidate); ok {
		if err := hook.AfterValidate(ctx); err != nil {
			return err
		}
	}
	if hook, ok := i.definition.(importBeforeFill); ok {
		if err := hook.BeforeFill(ctx); err != nil {
			return err
		}
	}
	ctx.State = NewFormState(row.data)
	writable, err := row.writableColumns(ctx, mapped)
	if err != nil {
		return err
	}
	for _, column := range writable {
		if column.relationship != nil {
			related[column], err = column.resolveAssociation(ctx, row.data[column.name], related[column])
			if err != nil {
				return err
			}
		}
	}
	if hook, ok := i.definition.(importFill); ok {
		if err := hook.FillRecord(ctx); err != nil {
			return err
		}
	} else {
		for _, column := range writable {
			value := row.data[column.name]
			if column.fill != nil {
				if err := column.fill(ctx, value); err != nil {
					return err
				}

				continue
			}
			name := column.name
			if association := related[column]; association != nil {
				if association.append != nil {
					continue
				}
				name, value = association.foreignKey, association.key
			}
			if err := fillImportValue(record, name, value); err != nil {
				return err
			}
		}
	}
	if hook, ok := i.definition.(importAfterFill); ok {
		if err := hook.AfterFill(ctx); err != nil {
			return err
		}
	}
	if hook, ok := i.definition.(importBeforeSave); ok {
		if err := hook.BeforeSave(ctx); err != nil {
			return err
		}
	}
	if stored == nil {
		if hook, ok := i.definition.(importBeforeCreate); ok {
			if err := hook.BeforeCreate(ctx); err != nil {
				return err
			}
		}
	} else if hook, ok := i.definition.(importBeforeUpdate); ok {
		if err := hook.BeforeUpdate(ctx); err != nil {
			return err
		}
	}
	ctx.State = NewFormState(row.data)
	// Hooks can clear or populate a relationship between filling and saving it.
	writable, err = row.writableColumns(ctx, mapped)
	if err != nil {
		return err
	}
	for _, column := range writable {
		if column.relationship == nil {
			continue
		}
		prior := related[column]
		association, err := column.resolveAssociation(ctx, row.data[column.name], prior)
		if err != nil {
			return err
		}
		related[column] = association
		if _, custom := i.definition.(importFill); !custom && column.fill == nil && prior != association && association.foreignKey != "" {
			if err := fillImportValue(record, association.foreignKey, association.key); err != nil {
				return err
			}
		}
	}
	if ctx.subjectInstance() != record || stored != nil && persistenceKey(stored) != persistenceKey(record) {
		return auth.DenyAsNotFound()
	}
	// A custom fill or belongs_to association can change a protected field that wasn't mapped.
	original := reflect.Zero(reflect.TypeFor[T]())
	if stored != nil {
		original = reflect.ValueOf(stored).Elem()
	}
	for _, attribute := range remaining {
		field, err := persistenceColumn[T](attribute.name)
		if err == nil && !reflect.DeepEqual(field.Value(original).Interface(), field.Value(reflect.ValueOf(record).Elem()).Interface()) {
			if err := attribute.UpdateAuthorization(ctx, stored); err != nil {
				return err
			}
		}
	}
	var parent any
	if i.parent != nil && stored == nil {
		var err error
		if parent, err = i.parent.assign(ctx, record); err != nil {
			return err
		}
	}
	if err := i.save(ctx, record, stored); err != nil {
		return err
	}
	if parent != nil && i.parent.read.linked {
		if err := i.parent.attach(ctx, parent, i.parent.childKey(record)); err != nil {
			return err
		}
	}
	for _, column := range writable {
		if column.saveRelationships != nil {
			if err := column.saveRelationships(ctx, row.data[column.name]); err != nil {
				return err
			}
		} else if association := related[column]; association != nil && association.append != nil {
			if err := association.append(ctx); err != nil {
				return err
			}
		}
	}

	return nil
}

func fillImportValue[T any](record *T, name string, value any) error {
	column, path, nested := strings.Cut(name, ".")
	field, err := persistenceColumn[T](column)
	if err != nil {
		return err
	}
	destination := field.Value(reflect.ValueOf(record).Elem())
	if nested {
		current, err := normalize(destination.Interface())
		if err != nil {
			return err
		}
		value = setIn(current, strings.Split(path, "."), value)
	}
	if value == nil && destination.Kind() != reflect.Pointer && destination.Kind() != reflect.Map && destination.Kind() != reflect.Slice {
		return errors.New("filament: expected a nullable import field")
	}
	raw, err := json.Marshal(value)
	if err != nil {
		return err
	}
	converted := reflect.New(destination.Type())
	if err := json.Unmarshal(raw, converted.Interface()); err != nil {
		return err
	}
	destination.Set(converted.Elem())

	return nil
}

func (i boundImporter[T]) save(ctx *Context, record, stored *T) error {
	panel, err := scopedOwnership[T](ctx)
	if err != nil {
		return err
	}
	var resource *tenantOwnership[T]
	if i.resource != nil {
		resource, err = i.resource.tenantOwnership(ctx)
		if err != nil {
			return err
		}
		if panel != nil && resource != nil && panel.name == resource.name {
			resource = nil
		}
	}
	for _, owner := range []*tenantOwnership[T]{panel, resource} {
		if owner != nil {
			if _, custom := i.definition.(importSave); custom && stored == nil && owner.linksAfterInsert() {
				return errors.New("filament: SaveRecord cannot create records with post-insert tenant ownership")
			}
			if err := owner.associate(ctx, record); err != nil {
				return err
			}
		}
	}
	if hook, ok := i.definition.(importSave); ok {
		if err := hook.SaveRecord(ctx); err != nil {
			return err
		}
	} else if stored == nil {
		if err := createRecord(ctx, record, nil); err != nil {
			return err
		}
	} else {
		// tenantquery:allow model.Save: ModelPersistence locked and authorized the unchanged identity in both scopes.
		if err := model.Save(ctx, record); err != nil {
			return err
		}
	}
	if stored == nil {
		for _, owner := range []*tenantOwnership[T]{panel, resource} {
			if owner != nil {
				if err := owner.attach(ctx, record); err != nil {
					return err
				}
			}
		}
	}

	return resource.check(ctx, record, true)
}

func (r *importRow) writableColumns(ctx *Context, mapped []*ImportColumn) ([]*ImportColumn, error) {
	writable := make([]*ImportColumn, 0, len(mapped))
	for _, column := range mapped {
		value, ok := r.data[column.name]
		if !ok {
			continue
		}
		ignored, err := column.ignoresValue(ctx, value)
		if err != nil {
			return nil, err
		}
		if !ignored {
			writable = append(writable, column)
		}
	}

	return writable, nil
}

func (c *ImportColumn) ignoresValue(ctx *Context, value any) (bool, error) {
	if !blank(value) {
		return false, nil
	}

	return c.ignoreBlank.Resolve(ctx)
}

func (i boundImporter[T]) validate(ctx *Context, columns []*ImportColumn, data map[string]any) (map[*ImportColumn]*importAssociation, error) {
	var messages, attributes map[string]string
	if provider, ok := i.definition.(importMessages); ok {
		messages = provider.ValidationMessages()
	}
	if provider, ok := i.definition.(importAttributes); ok {
		attributes = provider.ValidationAttributes()
	}
	var custom map[string][]validation.Rule
	if provider, ok := i.definition.(importValidationRules); ok {
		var err error
		custom, err = provider.ValidationRules(ctx)
		if err != nil {
			return nil, err
		}
	}
	var problems []string
	related := map[*ImportColumn]*importAssociation{}
	for _, column := range columns {
		label, err := column.GetValidationAttribute(ctx)
		if err != nil {
			return nil, err
		}
		if override, ok := attributes[column.name]; ok {
			label = override
		}
		value := data[column.name]
		rules, err := column.rules.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if column.attribute != nil {
			inherited, err := column.attribute.GetRules(ctx)
			if err != nil {
				return nil, err
			}
			rules = slices.Concat(inherited, rules)
		}
		rules = slices.Concat(rules, custom[column.name])
		if items, ok := value.([]any); ok {
			nested, err := column.nested.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if len(nested) > 0 && len(items) > 0 {
				rules = append(rules, rule.Each(nested...))
			}
		}
		if len(rules) > 0 {
			overrides := map[string]string{}
			for key, message := range messages {
				if name, ok := strings.CutPrefix(key, column.name+"."); ok {
					overrides[name] = message
				}
			}
			var target struct {
				Value any `json:"value"`
			}
			var validator validation.Validator
			failed, err := validator.Validate(ctx, validation.Input{Target: &target, Data: map[string]any{"value": value}, Fields: []validation.FieldRules{rule.Field(&target.Value, messageRules(rules, overrides)...).Label(label)}})
			if err != nil {
				return nil, err
			}
			for _, failure := range failed {
				problems = append(problems, failure.Messages...)
			}
		}
		choices, err := column.choices(ctx)
		if err != nil {
			return nil, err
		}
		if choices != nil || column.enum != nil {
			for _, item := range importValues(value) {
				if !slices.ContainsFunc(choices, func(option SelectOption) bool { return !option.Disabled && option.Value == fmt.Sprint(item) }) {
					problems = append(problems, localization.Get(ctx, "filament-actions::import.failure_csv.invalid_value", "attribute", label))
					break
				}
			}
		}
		if column.relationship != nil {
			if ignored, err := column.ignoresValue(ctx, value); err != nil {
				return nil, err
			} else if ignored {
				continue
			}
			related[column], err = column.resolveAssociation(ctx, value, nil)
			if err != nil {
				return nil, err
			}
		}
	}
	if len(problems) > 0 {
		return nil, RowImportFailed(strings.Join(problems, " "))
	}

	return related, nil
}
