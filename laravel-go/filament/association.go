package filament

import (
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// ErrInvalidOption rejects the submitted association at the field's resolved path.
var ErrInvalidOption = errors.New("filament: invalid association option")

// Association describes links to existing records. A custom field can implement
// Association() *filament.Association, for example by delegating to a select.
// LinkedKeys returns only links the user can manage. For belongs_to_many,
// nil means the set cannot be edited, while an empty slice means no links.
// AuthorizedKeys rechecks the submitted value in the save transaction and
// returns native keys.
type Association struct {
	Name           string
	ForeignKey     string // Empty for belongs_to_many.
	LinkedKeys     func(ctx *Context) ([]any, error)
	AuthorizedKeys func(ctx *Context, value any) ([]any, error)
	PivotData      func(ctx *Context) (db.Values, error)
	// CanListOptions is set by a belongs_to_many field that lists every
	// option it can save at once, as a relationship checkbox list does, and
	// reports whether they all fit. While it reports false, the form disables
	// the field, explains the option limit instead of the link limit, and
	// neither submits nor saves the field, even before the parent record
	// exists or in a form without persistence. Leave it nil for a field that
	// lists only the links, as a select does.
	CanListOptions func(ctx *Context) (bool, error)
}

func associationOf(field Field) *Association {
	if snapshot, ok := field.(*persistenceField); ok {
		field = snapshot.Field
	}
	if source, ok := field.(interface{ Association() *Association }); ok {
		return source.Association()
	}

	return nil
}

type persistedAssociation struct {
	*Association
	path   string
	source *Context
}

// Unlike a handler's positional paths, the field already knows its browser item key.
type associationInputError struct{ *web.InputError }

func (a associationInputError) Unwrap() error { return a.InputError }

func (a persistedAssociation) authorizedKeys(ctx *Context, value any) ([]any, error) {
	keys, err := a.AuthorizedKeys(ctx, value)
	if errors.Is(err, ErrInvalidOption) {
		var invalid validation.Errors
		invalid.Add(a.source.where.path, localization.Get(ctx, "filament-forms::validation.select.invalid_option"))

		return nil, associationInputError{&web.InputError{Fields: invalid}}
	}

	return keys, err
}

// A fill callback may reorder rows, so identify a selection by its persisted
// owner and the field path inside that owner, not its position in the form.
func (a *Association) editKey(owner *subjectScope, path string) (relatedKey, error) {
	key, err := model.KeyField(owner.subjectType)
	if err != nil {
		return relatedKey{}, err
	}
	id := reflect.ValueOf(owner.instance).Elem().FieldByIndex(key.Index).Interface()

	return relatedKey{parent: owner.subjectType, id: selectorKey(id), name: "association:" + a.Name, path: path}, nil
}

// A browser draft can supply the field without a fill. Use the same selection
// for both paths, but never reuse it for a write in the save transaction.
func (a *Association) draftKeys(ctx *Context) ([]any, error) {
	memo := memoOf(ctx)
	if memo == nil || a.ForeignKey != "" {
		return a.manageableKeys(ctx)
	}
	// Whether the options fit depends on the values, which filling the form
	// completes after the first check, so only the links are remembered.
	if listed, err := a.listsEveryOption(ctx); err != nil || !listed {
		return nil, err
	}
	key := struct {
		association *Association
		owner       any
		path        string
	}{a, ctx.subjectInstance(), ctx.where.path}
	if kept, ok := memo.remembered[key]; ok {
		return kept.value.([]any), nil
	}
	linked, err := a.LinkedKeys(ctx)
	if err == nil {
		memo.remembered[key] = rememberedValue{value: linked}
	}

	return linked, err
}

// manageableKeys returns LinkedKeys, or nil while a field that lists every
// option can't list them all, so it never edits links from a partial view.
func (a *Association) manageableKeys(ctx *Context) ([]any, error) {
	if listed, err := a.listsEveryOption(ctx); err != nil || !listed {
		return nil, err
	}

	return a.LinkedKeys(ctx)
}

func (a *Association) listsEveryOption(ctx *Context) (bool, error) {
	if a.CanListOptions == nil {
		return true, nil
	}

	return a.CanListOptions(ctx)
}

// bindSelection disables a field that can't edit the whole set of links.
// Without a persisted parent, only a field that lists every option has a
// limit to check, and there are no links to load.
func (a *Association) bindSelection(ctx *Context, field *formField, persisted bool) error {
	listed, err := a.listsEveryOption(ctx)
	if err != nil {
		return err
	}
	if !listed {
		a.withhold(ctx, field)

		return nil
	}
	if !persisted {
		// An empty selection lets a draft opened over the limit re-render once it fits again.
		if a.CanListOptions != nil {
			field.linkedKeys = []any{}
		}

		return nil
	}
	linked, err := a.draftKeys(ctx)
	if err != nil {
		return err
	}
	field.linkedKeys = linked
	if linked == nil {
		a.withhold(ctx, field)
	}

	return nil
}

// withhold disables the field and explains the limit it exceeds.
func (a *Association) withhold(ctx *Context, field *formField) {
	field.linksUnavailable = true
	settings := *field.fieldSettings
	settings.disabled = fixed(true)
	key := "filament-forms::components.select.relationship_limit_message"
	if a.CanListOptions != nil {
		key = "filament-forms::components.checkbox_list.relationship_limit_message"
	}
	settings.helperText = fixed(localization.Get(ctx, key, "limit", fields.MaxSelectLabels))
	settings.deriveUsing = nil
	field.fieldSettings = &settings
}

func (a *Association) load(ctx *Context, path string) (any, error) {
	linked, err := a.draftKeys(ctx)
	if err != nil {
		return nil, err
	}
	// Keep the authorized links from the read, before a fill callback can
	// turn different stored selections into the same draft.
	if loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any); loaded != nil {
		key, err := a.editKey(ctx.subject, path)
		if err != nil {
			return nil, err
		}
		loaded[key] = fingerprint(linked)
	}
	if a.ForeignKey == "" {
		if linked == nil {
			return []any{}, nil
		}

		return normalize(linked)
	}
	if len(linked) == 0 {
		return nil, nil
	}

	return normalize(linked[0])
}

func (a persistedAssociation) context[T any](ctx *Context, parent *T) *Context {
	// Retain the field's siblings and item identity, but use the transaction
	// and the actual owner, which may have just been inserted.
	here := recordContext(a.source, parent)
	here.Context = ctx.Context

	return here
}

func (a persistedAssociation) sync[T any](ctx *Context, saved *T, value any) error {
	here := a.context(ctx, saved)
	selected, err := a.authorizedKeys(here, value)
	if err != nil {
		return err
	}
	linked, err := a.manageableKeys(here)
	if err != nil || linked == nil {
		return err
	}
	var pivot db.Values
	if a.PivotData != nil {
		pivot, err = a.PivotData(here)
		if err != nil {
			return err
		}
	}
	links := make(map[any]db.Values, len(selected))
	for _, key := range selected {
		links[key] = pivot
	}
	var removed []any
	for _, key := range linked {
		if _, keep := links[key]; !keep {
			removed = append(removed, key)
		}
	}
	if len(removed) > 0 {
		// tenantquery:allow model.DetachFrom: Only links loaded and authorized for this saved parent may be removed.
		if _, err := model.DetachFrom(here, saved, a.Name, removed...); err != nil {
			return err
		}
	}
	// tenantquery:allow model.AttachMissingWith: AuthorizedKeys checks every related record in this transaction.
	_, err = model.AttachMissingWith(here, saved, links, a.Name)

	return err
}

func (p *ModelPersistence[T]) associationValues(ctx *Context, record *T, values *FormState, ownership *tenantOwnership[T]) (db.Values, error) {
	updates := db.Values{}
	for _, association := range p.associations {
		column := association.ForeignKey
		value, present := getPath(values, association.path)
		if !present || column == "" || ownership.ownsColumn(column) {
			continue
		}
		field, err := persistenceColumn[T](column)
		if err != nil {
			return nil, err
		}
		key, err := model.KeyField(reflect.TypeFor[T]())
		if err != nil {
			return nil, err
		}
		if slices.Equal(field.Index, key.Index) {
			return nil, errors.New("filament: an association cannot change the record key")
		}
		here := association.context(ctx, record)
		selected, err := association.authorizedKeys(here, value)
		if err != nil {
			return nil, err
		}
		if record != nil && !field.Value(reflect.ValueOf(record).Elem()).IsZero() {
			linked, err := association.LinkedKeys(here)
			if err != nil {
				return nil, err
			}
			if len(linked) == 0 {
				// An inaccessible link isn't an empty choice the user can clear.
				continue
			}
		}
		updates[column] = nil
		if len(selected) != 0 {
			updates[column] = selected[0]
		}
	}

	return updates, nil
}
