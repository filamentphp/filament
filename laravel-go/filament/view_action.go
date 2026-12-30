package filament

import (
	"cmp"
	"context"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/db"
)

// Infolist sets the default schema for displaying a record.
func (r *Resource[T]) Infolist[V fixedSchemaContent](schema V) *Resource[T] {
	r.infolist = fixedSchema(schema)

	return r
}

// WithoutInfolist restores the disabled form for viewing records.
func (r *Resource[T]) WithoutInfolist() *Resource[T] {
	r.infolist = nil

	return r
}

// GetInfolist returns a copy of the resource's infolist schema.
func (r *Resource[T]) GetInfolist() *Schema { return r.infolist.snapshot() }

// NewViewAction displays the current resource record in a read-only modal.
func NewViewAction() *Action {
	action := NewAction("view").OpenFromURL(true).Label(translated("filament-actions::view.single.label")).Color(ColorGray).Icon(func(ctx *Context) (string, error) {
		if ctx.where.inMenu {
			return HeroiconEye, nil
		}

		return "", nil
	})
	action.resourceAction = &resourceAction{
		builtIn: "actions.NewViewAction",
		ability: abilityView,
	}

	return action
}

func (a *ActionBase[Self]) isView() bool {
	return a.resourceAction != nil && a.resourceAction.ability == abilityView
}

func (r *modelRecords[T]) bindView(template *Action) registeredAction {
	if template.resourceAction.using != nil || template.approval != nil {
		panic("filament: a view action has no operation to replace or approve")
	}
	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		label, err := r.recordTitle(ctx)
		if err != nil {
			return "", err
		}

		return localization.Get(ctx, "filament-actions::view.single.modal.heading", "label", label), nil
	})
	template.resourceAction.viewModal = r.viewModal

	return r.bindResourceAction(template, r.authorizeView, Method{})
}

func (r *modelRecords[T]) viewSubject(record *T) *Subject {
	subject := NewSubject[T]().ResolveUsing(func(*Context) (*T, error) { return record, nil })
	display := newDisplaySubject()
	display.load = func(ctx *Context, paths []string) (map[string]any, error) {
		return r.viewData(ctx, record, paths)
	}
	display.relationship = func(ctx *Context, name string) (*viewRelationship, error) {
		if ctx.subjectInstance() != record || r.host == nil {
			return nil, nil
		}

		return r.host.viewRelationship(ctx, record, name)
	}
	subject.view = display

	return subject
}

func (r *modelRecords[T]) mutateViewData(ctx *Context, display *displaySubject, mutate func(*Context, map[string]any) (map[string]any, error), replace bool) error {
	values, err := display.load(ctx, nil)
	if err != nil {
		return err
	}
	changed, err := mutate(ctx.Clone(), maps.Clone(values))
	if err != nil {
		return err
	}
	inferred := r.host == nil || r.host.attributes == nil
	for name, value := range changed {
		if _, readable := values[name]; readable || inferred && computedViewKey[T](name) {
			display.values[name] = value
		}
	}
	// Inferred record data has no relationship columns. Load only the
	// related paths requested by the schema, never the original root values.
	display.relatedOnly = inferred && !replace
	display.complete = !display.relatedOnly

	return nil
}

func (r *modelRecords[T]) viewModal(action *Action, modal *modalSettings) error {
	if action.hasOperation() || action.canRequireConfirmation() || modal.apply != nil || modal.fill != nil || modal.hasBody() {
		return errors.New("filament: a view action only displays a record; configure its schema on the action")
	}
	fallback := false
	switch {
	case action.actionSchema != nil:
		modal.schema = *action.actionSchema
	case r.host == nil:
		modal.schema = fixed(NewSchema())
	case len(r.host.infolist.children()) > 0:
		modal.schema = fixed(r.host.GetInfolist())
	default:
		fallback = true
		modal.schema = fixed(r.host.GetForm())
	}
	modal.lazy = new(true)
	modal.viewDetails = func(ctx *Context, schema *Schema) (*Schema, error) {
		useForm := fallback || schema.hasViewFields()
		if ctx == nil { // Validate fixed schemas without reading a record.
			if useForm {
				return viewFormSchema(schema, nil), nil
			}

			return schema, nil
		}
		subject := r.viewSubject(ctx.subjectInstance().(*T))
		replace := action.fillUsing != nil || action.fill != nil
		if replace || action.mutateRecordDataUsing != nil {
			if err := r.mutateViewData(ctx, subject.view, action.viewValues, replace); err != nil {
				return nil, err
			}
		}
		if useForm {
			return viewFormSchema(schema, subject), nil
		}

		return schema.Subject(subject), nil
	}
	if r.host == nil {
		return nil
	}
	edit := r.host.action("edit").template
	if edit == nil || edit.resourceAction == nil || edit.resourceAction.ability != abilityEdit || modal.footer != nil || len(modal.extraFooterActions) > 0 {
		return nil
	}
	button, err := LookupAction(r.host, "edit")
	if err != nil {
		return err
	}
	if action.linkViewEditToPage && button.canUsePageDestination() {
		button.linkToResourcePage(r.host, "edit")
	} else if button.opensModal() && button.cancelParentActions == nil {
		button.CancelParentActions(action.GetKey())
	}
	modal.extraFooterActions = []ActionGroupItem{button}

	return nil
}

func newViewForm(schema *Schema) *Form {
	form := NewForm("form").Schema(schema).Disabled(true).SubmitAction(false)
	// The copied root inherits the authorized form subject. Nested bindings stay local.
	form.schema.subject = subjectSetting{}

	return form
}

func viewFormSchema(schema *Schema, subject *Subject) *Schema {
	form := newViewForm(schema)
	body := NewSchema(form)
	if subject != nil {
		form.Subject(subject)
		record := *subject
		record.view = nil
		body.Subject(&record)
	}

	return body
}

func (s *Schema) hasViewFields() bool {
	for _, component := range s.children() {
		if _, field := component.(Field); field {
			return true
		}
		if _, display := component.(DisplayItemComponent); display {
			continue
		}
		if settings := settingsOf(component); settings != nil {
			if children, fixed := settings.schema.Value(); fixed && children.hasViewFields() {
				return true
			}
		}
	}

	return false
}

func computedViewKey[T any](name string) bool {
	if name == "" || strings.Contains(name, ".") {
		return false
	}
	if _, err := persistenceColumn[T](name); err == nil {
		return false
	}
	for _, field := range reflect.VisibleFields(reflect.TypeFor[T]()) {
		if db.ColumnName(field.Name) == name || strings.SplitN(field.Tag.Get("json"), ",", 2)[0] == name {
			return false
		}
	}

	return true
}

func (a *Action) viewValues(ctx *Context, values map[string]any) (map[string]any, error) {
	if a.fillUsing != nil {
		filled, err := a.fillUsing(ctx)
		if err != nil {
			return nil, err
		}

		return wire.Object(filled)
	}
	if a.fill != nil {
		filled := maps.Clone(a.fill)
		for name, value := range filled {
			if expression, ok := value.(interface{ binding() *expressionNode }); ok {
				node := expression.binding()
				if node == nil {
					return nil, errors.New("filament: missing binding expression for a view action")
				}
				filled[name] = node.evaluate(ctx)
			}
		}

		return filled, nil
	}

	return a.mutateRecordDataUsing(ctx, values)
}

type viewRelationship struct {
	*relatedRead
	columns map[string]db.Field
}

// A callback may inspect the related model only when at least one of
// its columns is readable through the root resource.
func (r *Resource[T]) viewRelationship(ctx *Context, record *T, name string) (*viewRelationship, error) {
	reads, err := r.relatedReads(ctx)
	if err != nil || reads[name] == nil {
		return nil, err
	}
	read := reads[name]
	columns := map[string]db.Field{}
	if r.attributes == nil {
		for _, field := range db.Fields(read.model) {
			if visibleColumnType(read.model, field) != nil {
				columns[field.Column] = field
			}
		}
	} else {
		attributes, err := r.viewAttributes(ctx, record, nil)
		if err != nil {
			return nil, err
		}
		for _, attribute := range attributes {
			if leaf, ok := strings.CutPrefix(attribute.name, name+"."); ok {
				if column, visible := read.visible(leaf); visible {
					columns[leaf] = column
				}
			}
		}
	}
	if len(columns) == 0 {
		return nil, nil
	}

	return &viewRelationship{read, columns}, nil
}

func (r *Resource[T]) viewAttributes(ctx *Context, record *T, paths []string) ([]*Attribute, error) {
	attributes, err := r.readableAttributes(ctx, paths)
	if err != nil {
		return nil, err
	}
	// A single record is known up front, so exclude denied relationships
	// before fetching either the callback subject or the mutation's data.
	allowed := attributes[:0]
	for _, attribute := range attributes {
		if strings.Contains(attribute.name, ".") && attribute.checksView() {
			visible, err := resourceAllowed(attribute.ViewAuthorization(ctx, record))
			if err != nil {
				return nil, err
			}
			if !visible {
				continue
			}
		}
		allowed = append(allowed, attribute)
	}

	return allowed, nil
}

func (r *modelRecords[T]) viewData(ctx *Context, record *T, paths []string) (map[string]any, error) {
	if r.host != nil && r.host.attributes != nil {
		attributes, err := r.host.viewAttributes(ctx, record, paths)
		if err != nil {
			return nil, err
		}

		return r.host.displayValues(ctx, record, attributes)
	}

	// The modal need not display the same columns as the table.
	var attributes []*Attribute
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if paths == nil || slices.Contains(paths, field.Column) {
			attributes = append(attributes, NewAttribute(field.Column))
		}
	}
	for _, path := range paths {
		if strings.Contains(path, ".") {
			attributes = append(attributes, NewAttribute(path))
		}
	}

	return r.displayValues(ctx, record, attributes)
}

func (t *tree) viewFieldValue(ctx context.Context, index int, state *FormState) (any, bool, error) {
	entry := &t.entries[index]
	here := t.contextFor(ctx, index, state)
	if field, ok := entry.component.(interface{ CanPreserveValue(*Context) (bool, error) }); ok {
		if allowed, err := field.CanPreserveValue(here); err != nil || !allowed {
			return nil, false, err
		}
	}
	if denial, err := componentAttributeDenial(here, entry.attributeCase(), false); err != nil || denial != nil {
		return nil, false, err
	}
	display := entry.subject.view
	if relationship := entry.field.relationship; relationship != nil {
		return display.viewItems(here, relationship)
	}
	path := cmp.Or(entry.field.attribute, entry.field.name)
	association := associationOf(entry.field.Field)
	if association != nil {
		if association.ForeignKey == "" {
			read, err := display.relationship(here, association.Name)
			if err != nil || read == nil || !read.linked || read.columns[read.remote.Column].Column == "" {
				return []any{}, true, err
			}
			value, err := association.load(here, t.editRelativePath(index))

			return value, true, err
		}
		path = association.ForeignKey
	}
	for ancestor := t.stateParent(index); ancestor >= 0; ancestor = t.stateParent(ancestor) {
		if settings := settingsOf(t.entries[ancestor].component); settings != nil && settings.relationship != nil {
			path = join(settings.relationship.name, path)
		}
	}
	display.request([]string{path})
	values, err := display.scoped(here, []string{path})
	if err != nil {
		return nil, false, err
	}
	value, ok := getPath(values, path)
	if !ok {
		return nil, false, nil
	}
	if association != nil {
		if _, err := association.AuthorizedKeys(here, displayValue(reflect.ValueOf(value))); errors.Is(err, ErrInvalidOption) {
			return nil, false, nil
		} else if err != nil {
			return nil, false, err
		}
	}
	value, err = normalize(value)

	return value, true, err
}

func (s *displaySubject) viewItems(ctx *Context, relationship *relationshipSetting) (any, bool, error) {
	read, err := s.relationship(ctx, relationship.name)
	if err != nil || read == nil || !read.many || read.linked || read.model != relationship.subject.subjectType {
		return []any{}, true, err
	}
	records, err := relationship.viewRows(ctx)
	if err != nil {
		return nil, false, err
	}
	// Only ordinal item keys go into the form. Each child reads its own
	// projected value after its schema and attribute checks have resolved.
	if s.rows == nil {
		s.rows = map[string]*subjectScope{}
	}
	items := make([]any, len(records))
	for index, record := range records {
		row := recordSubject(record, ctx.subject)
		row.view = newDisplaySubject()
		row.view.relationship = s.relationship
		row.view.complete = true
		for name, field := range read.columns {
			row.view.values[name] = field.Value(reflect.ValueOf(record).Elem()).Interface()
		}
		s.rows[join(ctx.where.path, strconv.Itoa(index))] = row
		items[index] = map[string]any{}
	}

	return items, true, nil
}
