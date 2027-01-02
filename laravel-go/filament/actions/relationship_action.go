package actions

import (
	"cmp"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/model"
)

type relationshipBuilder string

// NewAttachAction links existing records through a belongs_to_many relationship.
func NewAttachAction() relationshipBuilder { return "attach" }

// NewDetachAction removes one join row without deleting the related record.
func NewDetachAction() relationshipBuilder { return "detach" }

// NewAssociateAction sets the foreign key on existing has_many records.
func NewAssociateAction() relationshipBuilder { return "associate" }

// NewDissociateAction clears the foreign key on one has_many record.
func NewDissociateAction() relationshipBuilder { return "dissociate" }

// RelationshipAction configures the picker for changing links to related records.
type RelationshipAction[Parent, Related any] struct {
	*Action
	verb, name                             string
	attribute                              filament.Prop[string]
	title                                  func(*filament.Context, *Related) (string, error)
	authorize                              func(*filament.Context, *Related) error
	modify                                 func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related]
	configure                              func(*forms.Select) *forms.Select
	pivotAttributes                        []*filament.Attribute
	columns                                filament.Prop[[]string]
	multiple, preload, duplicates, another filament.Prop[bool]
	insensitive                            *filament.Prop[bool]
}

// Relationship names a relationship on the owner record and the related title column.
func (b relationshipBuilder) Relationship[Parent, Related any, V string | func(*filament.Context) (string, error)](name string, title V) *RelationshipAction[Parent, Related] {
	verb := string(b)
	action := &RelationshipAction[Parent, Related]{Action: NewAction(verb), verb: verb, name: name, another: filament.NewProp[bool](true)}
	fields.BindRelationshipAction(action.Action, reflect.TypeFor[Parent](), reflect.TypeFor[Related](), name, verb, action.picker)

	return action.RecordTitleAttribute(title)
}

// Record supplies the owner when the host doesn't provide one.
func (a *RelationshipAction[Parent, Related]) Record[V *Parent | func(*filament.Context) (*Parent, error)](owner V) *RelationshipAction[Parent, Related] {
	a.Action.Record[Parent](owner)

	return a
}

// Key distinguishes multiple actions of the same kind on one resource.
func (a *RelationshipAction[Parent, Related]) Key(key string) *RelationshipAction[Parent, Related] {
	a.Action.Key(key)
	return a
}

// Label overrides the translated trigger text.
func (a *RelationshipAction[Parent, Related]) Label[V string | func(*filament.Context) (string, error) | filament.Expression[string]](label V) *RelationshipAction[Parent, Related] {
	a.Action.Label(label)
	return a
}

// Schema replaces the action form. Include GetRecordSelect in the schema.
func (a *RelationshipAction[Parent, Related]) Schema[V filament.SchemaContent](schema V) *RelationshipAction[Parent, Related] {
	a.Action.Schema(schema)
	return a
}

// API configures HTTP access when the parent resource also enables its API.
func (a *RelationshipAction[Parent, Related]) API[V bool | *filament.ActionAPI | func(*filament.ActionAPI) *filament.ActionAPI | func(*filament.ActionAPI)](api V) *RelationshipAction[Parent, Related] {
	a.Action.API(api)
	return a
}

// Before runs once after form validation and before the locked selection check.
func (a *RelationshipAction[Parent, Related]) Before(before func(*filament.Context) error) *RelationshipAction[Parent, Related] {
	a.Action.Before(before)
	return a
}

// After runs once when the batch returns no error, before the transaction commits.
func (a *RelationshipAction[Parent, Related]) After(after func(*filament.Context) error) *RelationshipAction[Parent, Related] {
	a.Action.After(after)
	return a
}

// Modal replaces the dialog or customizes a copy of its current settings.
func (a *RelationshipAction[Parent, Related]) Modal[V *filament.Modal | func(*filament.Modal) *filament.Modal | func(*filament.Modal)](modal V) *RelationshipAction[Parent, Related] {
	a.Action.Modal(modal)
	return a
}

// Using replaces the write for each authorized related record.
func (a *RelationshipAction[Parent, Related]) Using(using func(*filament.Context, *Related) error) *RelationshipAction[Parent, Related] {
	a.Action.Using(using)
	return a
}

// WithoutUsing restores the relationship's native write.
func (a *RelationshipAction[Parent, Related]) WithoutUsing() *RelationshipAction[Parent, Related] {
	a.Action.WithoutUsing()
	return a
}

// AuthorizeOptionUsing restricts the related records the caller may choose
// for this operation. Without it, any record in the relationship query is
// allowed.
func (a *RelationshipAction[Parent, Related]) AuthorizeOptionUsing(authorize func(*filament.Context, *Related) error) *RelationshipAction[Parent, Related] {
	a.authorize = authorize
	return a
}

// WithoutAuthorizeOptionUsing removes the AuthorizeOptionUsing restriction.
func (a *RelationshipAction[Parent, Related]) WithoutAuthorizeOptionUsing() *RelationshipAction[Parent, Related] {
	a.authorize = nil
	return a
}

// RecordTitleAttribute changes the column used for labels and default searches.
func (a *RelationshipAction[Parent, Related]) RecordTitleAttribute[V string | func(*filament.Context) (string, error)](attribute V) *RelationshipAction[Parent, Related] {
	a.attribute = filament.NewProp[string](attribute)
	return a
}

// RecordTitle replaces the option label without changing the search columns.
func (a *RelationshipAction[Parent, Related]) RecordTitle[V string | func(*filament.Context, *Related) (string, error)](title V) *RelationshipAction[Parent, Related] {
	if fixed, ok := any(title).(string); ok {
		a.title = func(*filament.Context, *Related) (string, error) { return fixed, nil }
	} else {
		a.title = any(title).(func(*filament.Context, *Related) (string, error))
	}

	return a
}

// WithoutRecordTitle restores labels from the title column.
func (a *RelationshipAction[Parent, Related]) WithoutRecordTitle() *RelationshipAction[Parent, Related] {
	a.title = nil
	return a
}

// Multiple lets the caller attach or associate a batch in one transaction.
func (a *RelationshipAction[Parent, Related]) Multiple[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	a.requireLink()
	a.multiple = filament.NewProp[bool](condition)

	return a
}

// PreloadRecordSelect loads the first page before the user searches.
func (a *RelationshipAction[Parent, Related]) PreloadRecordSelect[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	a.requireLink()
	a.preload = filament.NewProp[bool](condition)

	return a
}

// AllowPivotAttributes replaces the join-row attributes an attach action may write.
func (a *RelationshipAction[Parent, Related]) AllowPivotAttributes(attributes ...filament.HasAttribute) *RelationshipAction[Parent, Related] {
	if a.verb != "attach" {
		panic("filament: AllowPivotAttributes requires an attach action")
	}
	a.pivotAttributes = make([]*filament.Attribute, len(attributes))
	for index, attribute := range attributes {
		a.pivotAttributes[index] = filament.NewAttributeFromAttribute(attribute)
	}

	return a
}

// AllowDuplicates permits repeated attachments and identifies each link by its join row ID.
func (a *RelationshipAction[Parent, Related]) AllowDuplicates[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	if a.verb != "attach" && a.verb != "detach" {
		panic("filament: AllowDuplicates requires an attach or detach action")
	}
	a.duplicates = filament.NewProp[bool](condition)

	return a
}

// AttachAnother controls the extra submit button that resets the form after attaching.
func (a *RelationshipAction[Parent, Related]) AttachAnother[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	if a.verb != "attach" {
		panic("filament: AttachAnother requires an attach action")
	}
	a.another = filament.NewProp[bool](condition)

	return a
}

// AssociateAnother controls the extra submit button that resets the form after associating.
func (a *RelationshipAction[Parent, Related]) AssociateAnother[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	if a.verb != "associate" {
		panic("filament: AssociateAnother requires an associate action")
	}
	a.another = filament.NewProp[bool](condition)

	return a
}

// RecordSelectOptionsQuery narrows choices for search, label lookup and submission.
func (a *RelationshipAction[Parent, Related]) RecordSelectOptionsQuery(modify func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related]) *RelationshipAction[Parent, Related] {
	a.requireLink()
	a.modify = modify

	return a
}

// WithoutRecordSelectOptionsQuery removes the extra query restriction.
func (a *RelationshipAction[Parent, Related]) WithoutRecordSelectOptionsQuery() *RelationshipAction[Parent, Related] {
	a.modify = nil
	return a
}

// RecordSelectSearchColumns searches these columns instead of the title column.
func (a *RelationshipAction[Parent, Related]) RecordSelectSearchColumns[V []string | func(*filament.Context) ([]string, error)](columns V) *RelationshipAction[Parent, Related] {
	a.requireLink()
	a.columns = filament.NewProp[[]string](columns)
	if fixed, ok := a.columns.Value(); ok {
		a.columns = filament.NewProp[[]string](slices.Clone(fixed))
	}

	return a
}

// WithoutRecordSelectSearchColumns restores the title column search.
func (a *RelationshipAction[Parent, Related]) WithoutRecordSelectSearchColumns() *RelationshipAction[Parent, Related] {
	a.columns = filament.Prop[[]string]{}
	return a
}

// ForceSearchCaseInsensitive overrides the database's default LIKE behavior when true.
func (a *RelationshipAction[Parent, Related]) ForceSearchCaseInsensitive[V bool | func(*filament.Context) (bool, error)](condition V) *RelationshipAction[Parent, Related] {
	a.requireLink()
	a.insensitive = new(filament.NewProp[bool](condition))

	return a
}

// WithoutForceSearchCaseInsensitive restores the select's default search behavior.
func (a *RelationshipAction[Parent, Related]) WithoutForceSearchCaseInsensitive() *RelationshipAction[Parent, Related] {
	a.insensitive = nil
	return a
}

// RecordSelect customizes the field before the action binds its relationship and policy.
func (a *RelationshipAction[Parent, Related]) RecordSelect[V func(*forms.Select) | func(*forms.Select) *forms.Select](configure V) *RelationshipAction[Parent, Related] {
	a.requireLink()
	switch configure := any(configure).(type) {
	case func(*forms.Select):
		a.configure = func(field *forms.Select) *forms.Select { configure(field); return field }
	case func(*forms.Select) *forms.Select:
		a.configure = configure
	}

	return a
}

// WithoutRecordSelect removes the field customization.
func (a *RelationshipAction[Parent, Related]) WithoutRecordSelect() *RelationshipAction[Parent, Related] {
	a.configure = nil
	return a
}

// GetRecordSelect builds the required field for a custom action schema.
func (a *RelationshipAction[Parent, Related]) GetRecordSelect() *forms.Select {
	return a.picker().Field.(*forms.Select)
}

func (a *RelationshipAction[Parent, Related]) requireLink() {
	if a.verb != "attach" && a.verb != "associate" {
		panic("filament: this setting requires an attach or associate action")
	}
}

func (a *RelationshipAction[Parent, Related]) picker() *fields.RecordSelect {
	field := forms.NewSelect("recordId").Label(func(ctx *filament.Context) (string, error) {
		return localization.Get(ctx, "filament-actions::"+a.verb+".single.modal.fields.record_id.label"), nil
	}).HiddenLabel(true).Required(true).Searchable(true).Preload(a.preload.Resolve)
	if multiple, fixed := a.multiple.Value(); fixed {
		field.Multiple(multiple)
	} else {
		field.Multiple(a.multiple.Resolve)
	}
	if a.insensitive != nil {
		field.ForceSearchCaseInsensitive(a.insensitive.Resolve)
	}
	if a.title != nil {
		field.GetOptionLabelFromRecordUsing(a.title)
	}
	if a.configure != nil {
		field = cmp.Or(a.configure(field), field)
	}
	settings := &fields.RecordSelect{Verb: a.verb, Field: field, Columns: a.columns, Duplicates: a.duplicates, Another: a.another, PivotAttributes: a.pivotAttributes, AuthorizesOptions: a.authorize != nil}
	fields.ConfigureRecordSelect(settings)
	field.Relationship[Parent, Related](a.name, a.attribute.Resolve)
	if a.authorize != nil {
		field.AuthorizeOptionUsing(a.authorize)
	}
	if a.modify != nil {
		field.RelationshipModifyQueryUsing(a.modify)
	}

	return settings
}
