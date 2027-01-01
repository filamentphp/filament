package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// pivotAttribute is the case of a component built by [FromPivotAttribute].
// Its value belongs to the link to the parent record, so the parent decides
// who may view or change it.
type pivotAttribute struct{ HasAttribute }

// pivotState is the form state that holds a related record's pivot values.
const pivotState = "pivot"

var pivotAttributeName = regexp.MustCompile(`^[a-zA-Z_][a-zA-Z0-9_]*$`)

// FromPivotAttribute returns the component newComponent makes for a value
// stored on the link to the parent record, such as a member's role on a team.
// It's named pivot.{name}, with the attribute's settings, and the attribute's
// view and update checks get the parent record as their subject. The create
// or edit action must allow the attribute with [Action.AllowPivotAttributes];
// otherwise building the form fails. A custom component's constructor uses it
// as the built-in ones do:
//
//	import "github.com/filamentphp/filament-laravel-go"
//
//	func NewRatingFromPivotAttribute(attributeCase filament.HasAttribute) *Rating {
//		return filament.FromPivotAttribute(attributeCase, NewRating)
//	}
func FromPivotAttribute[C interface {
	fromPivotAttribute(HasAttribute, *Attribute)
}](attributeCase HasAttribute, newComponent func(name string) C,
) C {
	attribute := attributeCase.Attribute()
	component := newComponent(pivotState + "." + attribute.Name())
	component.fromPivotAttribute(pivotAttribute{attributeCase}, attribute)

	return component
}

func (f *fieldSettings) fromPivotAttribute(attributeCase HasAttribute, attribute *Attribute) {
	f.fromAttribute(attributeCase, attribute)
}

func (c *columnCore[Self]) fromPivotAttribute(attributeCase HasAttribute, attribute *Attribute) {
	if _, editable := any(c.self).(editableColumn); editable {
		panic("filament: edit pivot attributes with an edit action that allows them")
	}
	// The column reads the link, never a field of the related record.
	c.settings.attributeCase = attributeCase
	// A related column is labelled after its relationship. A pivot column is labelled after its own attribute.
	c.settings.label = fixed(defaultLabel(attribute.Name()))
	if attribute.label != nil {
		c.settings.label = *attribute.label
	}
	if attribute.sortable != nil {
		c.settings.sortable = attribute.sortable
	}
}

// publicAttributeCase returns the case a component was built from.
func publicAttributeCase(attributeCase HasAttribute) HasAttribute {
	if pivot, ok := attributeCase.(pivotAttribute); ok {
		return pivot.HasAttribute
	}

	return attributeCase
}

func isPivotAttribute(attributeCase HasAttribute) bool {
	_, ok := attributeCase.(pivotAttribute)

	return ok
}

// pivotDenial returns the denial of a pivot attribute's view, or with update
// its update, decision for the parent of the record ctx is for. A value on a
// link stays hidden without a parent.
func pivotDenial(ctx context.Context, attributeCase pivotAttribute, update bool) (denial, err error) {
	here, _ := ctx.(*Context)
	if here == nil || here.subject == nil || here.subject.parent == nil || here.subject.parent.instance == nil {
		return auth.Allow(false), nil
	}

	return attributeDenial(ctx, attributeCase.HasAttribute, update, recordSubject(here.subject.parent.instance, nil))
}

// bindPivotOwner makes the parent record of a related create or edit that
// allows pivot attributes the parent of its form's subject, so pivot fields
// check their access against it. Without a parent they stay hidden.
func (f *formSettings) bindPivotOwner(ctx *Context) error {
	if f.saveAction == nil || f.saveAction.resourceAction == nil || ctx.subject == nil {
		return nil
	}
	action := f.saveAction.resourceAction
	if action.parent == nil || len(action.pivotAttributes) == 0 || ctx.subject.parent != nil && ctx.subject.parent.instance != nil {
		return nil
	}
	owner, err := action.parent.resolve(ctx, false)
	if err != nil {
		if _, denied := errors.AsType[*auth.Denial](err); denied || db.IsNotFound(err) {
			return nil
		}

		return err
	}
	action.parent.bindScope(ctx, owner)

	return nil
}

// AllowPivotAttributes replaces the values on the link to the parent record
// that a related create or edit action may write, such as a member's role on a
// team. The relationship must be many-to-many and declare each column on its
// join model.
func (a *Action) AllowPivotAttributes(attributes ...HasAttribute) *Action {
	if a.resourceAction == nil || a.save == nil || a.isRegistered != nil {
		panic("filament: set AllowPivotAttributes on a create or edit action definition")
	}
	a.resourceAction.pivotAttributes = pivotAttributesFrom(attributes)

	return a
}

// pivotAttributesFrom returns the attributes of the cases, rejecting names
// that can't stand beside a link's keys.
func pivotAttributesFrom(attributes []HasAttribute) []*Attribute {
	allowed := make([]*Attribute, len(attributes))
	names := map[string]bool{}
	for index, attributeCase := range attributes {
		attribute := NewAttributeFromAttribute(attributeCase)
		name := strings.ToLower(attribute.name)
		if !pivotAttributeName.MatchString(attribute.name) || name == "id" || name == "recordid" || names[name] {
			panic(fmt.Sprintf("filament: AllowPivotAttributes requires distinct non-key columns, got %q", attribute.name))
		}
		names[name] = true
		allowed[index] = attribute
	}

	return allowed
}

// checkPivotRelationship reports whether parent is a many-to-many
// relationship whose join model declares each attribute as a non-key column.
func checkPivotRelationship(parent *parentRelationship, attributes []*Attribute) error {
	if len(attributes) == 0 {
		return nil
	}
	if parent == nil || parent.pivot == nil {
		return errors.New("filament: pivot attributes require a many-to-many relationship")
	}

	return checkPivotColumns(parent.pivot.join, parent.pivot.parentColumn, parent.pivot.relatedColumn, attributes)
}

// joinModel returns the join row of a belongs_to_many element that holds
// model beside a struct tagged model:"join", or nil.
func joinModel(element, model reflect.Type) reflect.Type {
	if element.Kind() != reflect.Struct || element.NumField() != 2 {
		return nil
	}
	embedded, join := element.Field(0), element.Field(1)
	if join.Anonymous {
		embedded, join = join, embedded
	}
	if !embedded.Anonymous || embedded.Type != model || join.Tag.Get("model") != "join" || join.Type.Kind() != reflect.Struct {
		return nil
	}

	return join.Type
}

// checkPivotColumns reports whether a join model declares each attribute as a
// column other than the keys.
func checkPivotColumns(join reflect.Type, parentColumn, relatedColumn string, attributes []*Attribute) error {
	if join == nil && len(attributes) != 0 {
		return errors.New("filament: pivot attributes require a many-to-many relationship whose join model declares them")
	}
	reserved := map[string]bool{"id": true, strings.ToLower(parentColumn): true, strings.ToLower(relatedColumn): true}
	for _, attribute := range attributes {
		if reserved[strings.ToLower(attribute.name)] || attribute.Type(reflect.New(join).Interface()) == nil {
			return fmt.Errorf("filament: declare the non-key pivot column %q on the relationship's join model", attribute.name)
		}
	}

	return nil
}

// pivotValues returns the pivot values in data, under pivot.{name} keys or a
// pivot object, and whether there were any.
func pivotValues(data map[string]any) (any, bool) {
	value, nested := data[pivotState]
	flat := map[string]any{}
	for path, item := range data {
		if name, found := strings.CutPrefix(path, pivotState+"."); found {
			flat[name] = item
		}
	}
	if len(flat) == 0 {
		return value, nested
	}
	if values, ok := value.(map[string]any); ok {
		maps.Copy(flat, values)
	} else if nested {
		return value, true
	}

	return flat, true
}

// validatedPivotData checks the allowed pivot attributes against owner, the
// parent record, and returns the values to write on its link. values holds
// the supplied values by attribute name, and path names each in errors. A
// caller may echo a disabled value, but not one it can't see, so inputPaths
// lists the paths the caller sent. With partial, as when editing an existing
// link, omitted values stay unchanged and aren't validated.
func validatedPivotData(ctx *Context, owner, join any, attributes []*Attribute, values map[string]any, path func(string) string, inputPaths []string, partial bool) (db.Values, error) {
	here := newContext(ctx, NewFormState(values))
	pivot := db.Values{}
	var invalid validation.Errors
	for _, attribute := range attributes {
		value, supplied := values[attribute.name]
		err := attribute.ViewAuthorization(here, owner)
		hidden := err != nil
		if err == nil {
			err = attribute.UpdateAuthorization(here, owner)
		}
		if err != nil {
			if _, denied := errors.AsType[*auth.Denial](err); !denied {
				return nil, err
			}
			// A disabled control can echo its initial value. A hidden one cannot.
			if hidden && slices.Contains(inputPaths, path(attribute.name)) {
				invalid.Add(path(attribute.name), localization.Get(ctx, "filament-forms::validation.form.unauthorized"))
			} else if supplied {
				invalid.Add(path(attribute.name), attributeDenialMessage(ctx, err))
			}

			continue
		}
		if partial && !supplied {
			continue
		}
		var failed validation.Errors
		if err := attribute.validateInput(here.Clone(), join, &failed); err != nil {
			return nil, err
		}
		for _, field := range failed {
			for _, message := range field.Messages {
				invalid.Add(path(field.Field), message)
			}
		}
		if supplied && len(failed) == 0 {
			switch value.(type) {
			case []any, map[string]any:
				// The join model's type, such as *db.JSON[[]string], encodes a list for the database.
				if value, err = columnValue(value, attribute.fieldType(join)); err != nil {
					return nil, err
				}
			}
			pivot[attribute.name] = value
		}
	}
	if len(invalid) != 0 {
		return nil, &web.InputError{Fields: invalid}
	}

	return pivot, nil
}

// columnValue decodes a list or object value into field, the join model's
// type for its column, so the database driver can encode it.
func columnValue(value any, field reflect.Type) (any, error) {
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}
	decoded := reflect.New(field)
	if err := json.Unmarshal(raw, decoded.Interface()); err != nil {
		return nil, err
	}

	return decoded.Elem().Interface(), nil
}

// relatedPivotPath names a related record form's pivot value.
func relatedPivotPath(name string) string { return pivotState + "." + name }

// pivotInput is what a related create or edit received for the link to the
// parent: the paths the caller sent, and for a direct run or the API, the
// pivot values that have no field.
type pivotInput struct {
	paths    []string
	values   any
	supplied bool
	// direct is whether the values may go without a field, as in a direct
	// run or the API. A field's submission rules still decide its own value.
	direct bool
}

type pivotInputKey struct{}

func withPivotInput(ctx *Context, input *pivotInput) {
	ctx.Context = context.WithValue(ctx.Context, pivotInputKey{}, input)
}

func pivotInputOf(ctx context.Context) *pivotInput {
	input, _ := ctx.Value(pivotInputKey{}).(*pivotInput)

	return input
}

// checkPivotFields reports a pivot field whose attribute the form's create or
// edit action doesn't allow, including in any other form: a field never
// grants a write.
func (f *formSettings) checkPivotFields(resolved *tree) error {
	allowed := map[string]bool{}
	if f.saveAction != nil && f.saveAction.resourceAction != nil {
		for _, attribute := range f.saveAction.resourceAction.pivotAttributes {
			allowed[relatedPivotPath(attribute.name)] = true
		}
	}
	for _, index := range resolved.fields() {
		field := resolved.entries[index].field
		if isPivotAttribute(field.attributeCase) && !allowed[field.name] {
			return fmt.Errorf("filament: allow the pivot attribute of the field %q on the action with AllowPivotAttributes", field.name)
		}
	}

	return nil
}

// pivotData validates the pivot values a related create or edit writes on the
// link to the parent record. state holds the form's pivot values, if any.
func (a *Action) pivotData(ctx *Context, state any, supplied bool) (db.Values, error) {
	attributes := a.resourceAction.pivotAttributes
	allowed := map[string]bool{}
	for _, attribute := range attributes {
		allowed[attribute.name] = true
	}
	parent := a.resourceAction.parent
	if len(attributes) != 0 && (parent == nil || parent.pivot == nil) {
		return nil, errors.New("filament: pivot attributes require a many-to-many relationship")
	}
	input := pivotInputOf(ctx)
	if !supplied {
		state = nil
	}
	values, ok := state.(map[string]any)
	if state != nil && !ok {
		return nil, &web.InputError{Fields: validation.Errors{{Field: pivotState, Messages: []string{localization.Get(ctx, "filament-actions::action.validation.unexpected_input")}}}}
	}
	if input != nil && input.direct && input.supplied {
		// A direct run or the API may supply values that have no field.
		direct, ok := input.values.(map[string]any)
		if !ok {
			return nil, &web.InputError{Fields: validation.Errors{{Field: pivotState, Messages: []string{localization.Get(ctx, "filament-actions::action.validation.unexpected_input")}}}}
		}
		values = maps.Clone(values)
		if values == nil {
			values = map[string]any{}
		}
		for name, value := range direct {
			if _, kept := values[name]; !kept {
				values[name] = value
			}
		}
	}
	var invalid validation.Errors
	for _, name := range slices.Sorted(maps.Keys(values)) {
		if !allowed[name] {
			invalid.Add(relatedPivotPath(name), localization.Get(ctx, "filament-actions::action.validation.unexpected_input"))
		}
	}
	if len(invalid) != 0 {
		return nil, &web.InputError{Fields: invalid}
	}
	if len(attributes) == 0 {
		return db.Values{}, nil
	}
	if err := checkPivotColumns(parent.pivot.join, parent.pivot.parentColumn, parent.pivot.relatedColumn, attributes); err != nil {
		return nil, err
	}
	owner, err := parent.resolve(ctx, true)
	if err != nil {
		return nil, err
	}
	var paths []string
	if input != nil {
		paths = input.paths
	}

	return validatedPivotData(ctx, owner, reflect.New(parent.pivot.join).Interface(), attributes, values, relatedPivotPath, paths, a.create == nil && a.replicate == nil)
}

// fillPivot adds the allowed pivot values the caller may view to an edit
// form's data, from the one link the action changes.
func (a *resourceAction) fillPivot(ctx *Context, data map[string]any) (map[string]any, error) {
	parent := a.parent
	if err := checkPivotRelationship(parent, a.pivotAttributes); err != nil {
		return nil, err
	}
	owner, err := parent.resolve(ctx, false)
	if err != nil {
		return nil, err
	}
	var columns []string
	for _, attribute := range a.pivotAttributes {
		allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, owner))
		if err != nil {
			return nil, err
		}
		if allowed {
			columns = append(columns, attribute.name)
		}
	}
	if len(columns) == 0 {
		return data, nil
	}
	// A save compares the draft with the link it's about to write, so hold it.
	link, err := parent.pivotLink(ctx, owner, ctx.subjectInstance(), columns, editing(ctx) != nil)
	if err != nil || link == nil {
		return data, err
	}
	values := map[string]any{}
	for _, column := range columns {
		values[column] = link[column]
	}
	data = maps.Clone(data)
	data[pivotState] = values

	return data, nil
}

// parentPivotValues returns, by record ID, the pivot values that the parent
// registration allows and the caller may view on the request's parent, from
// each record's link to it. A record with several links shows the first by
// link key.
func (r *Resource[T]) parentPivotValues(ctx context.Context, recordKeys []any) (map[string]map[string]any, error) {
	if r.parent == nil || len(r.parent.pivotAttributes) == 0 || r.source != nil || len(recordKeys) == 0 {
		return nil, nil
	}
	owner, err := r.verifiedParent(ctx)
	if err != nil || owner == nil {
		return nil, err
	}
	var columns []string
	for _, attribute := range r.parent.pivotAttributes {
		allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, owner))
		if err != nil {
			return nil, err
		}
		if allowed {
			columns = append(columns, attribute.name)
		}
	}
	if len(columns) == 0 {
		return nil, nil
	}
	parent := r.recordsForActions().bindParent(r.parentForActions())
	if err := checkPivotRelationship(parent, r.parent.pivotAttributes); err != nil {
		return nil, err
	}

	return parent.pivot.first(ctx, parent.local(owner), recordKeys, columns)
}

// requestPaths lists the paths of the values in state, which may nest them.
func requestPaths(state map[string]any) []string {
	var paths []string
	for path, value := range state {
		if values, ok := value.(map[string]any); ok && len(values) != 0 {
			for _, nested := range requestPaths(values) {
				paths = append(paths, path+"."+nested)
			}

			continue
		}
		paths = append(paths, path)
	}

	return paths
}
