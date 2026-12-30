package filament

import (
	"context"
	"errors"
)

func (s *DataSource) supports(ability resourceAbility) bool {
	switch ability {
	case abilityCreate:
		return s.create != nil
	case abilityEdit:
		return s.record && s.records != nil && s.update != nil
	case abilityDelete:
		return s.record && s.records != nil && s.delete != nil
	}

	return false
}

type sourceCreateLabel struct{ anyProp }

// A successful provider call can't be rolled back when an After hook fails.
type unconfirmedSourceWrite struct{ error }

func (e unconfirmedSourceWrite) Unwrap() error { return e.error }

// Source binds a create, edit or delete action directly to a provider. It
// doesn't publish a resource, a browser data route or an API.
func (a *Action) Source(source *DataSource) *Action {
	if a.resourceAction == nil || a.isRegistered != nil && (a.lookup == nil || !a.lookup.standalone) || source == nil || !source.supports(a.resourceAction.ability) {
		panic("filament: Source requires a create, edit or delete action supported by the data source")
	}
	// Register a separate definition. The receiver stays the customizable
	// placement, including when Source replaces an earlier provider.
	definition := a.snapshot()
	definition.lookup, definition.isRegistered, definition.recordBinding = nil, nil, nil
	definition.registered = false
	definition.handler = Method{}
	if _, inherited := definition.label.(sourceCreateLabel); inherited {
		definition.label = nil
	}
	owner := NewResourceFromSource(source).Actions(definition)
	button, err := LookupAction(owner, a.GetKey())
	if err != nil {
		panic(err)
	}
	button.lookup.standalone = true
	if button.create != nil && definition.label == nil {
		button.label = sourceCreateLabel{button.label}
	}
	*a = *button
	a.self, a.owner = a, a

	return a
}

// RunSourceCreate validates the form and creates a record through [Action.Source].
func (a *Action) RunSourceCreate(ctx context.Context, data map[string]any) (*Record, error) {
	return a.RunCreate(ctx, a.sourceOwner(abilityCreate), data)
}

// RunSourceEdit validates the form against a fresh record from [Action.Source].
func (a *Action) RunSourceEdit(ctx context.Context, key any, data map[string]any) (*Record, error) {
	return a.RunEdit(ctx, a.sourceOwner(abilityEdit), key, data)
}

// RunSourceDelete deletes a fresh record through [Action.Source].
func (a *Action) RunSourceDelete(ctx context.Context, key any) (bool, error) {
	owner := a.sourceOwner(abilityDelete)
	registered := owner.action(a.GetKey())
	registered.template = a

	return runResourceAction(ctx, registered, key, nil, nil)
}

func (a *Action) sourceOwner(ability resourceAbility) *Resource[Record] {
	if a.resourceAction == nil || a.resourceAction.source == nil || a.resourceAction.ability != ability {
		panic("filament: bind the corresponding action with Source before running it")
	}

	return a.resourceAction.source
}

// Map only submitted form fields. API writes already use attribute names and
// their own validation rules. Mutation and hooks see the mapped values.
func (r *Resource[T]) sourceFormData(ctx *Context) (map[string]any, error) {
	attributes := map[string]*Attribute{}
	if r.attributes != nil {
		definitions, err := r.attributes(ctx)
		if err != nil {
			return nil, err
		}
		resolved, err := r.source.resolveAttributes(ctx, definitions, nil, false)
		if err != nil {
			return nil, err
		}
		for _, attribute := range resolved {
			attributes[attribute.name] = attribute
		}
	}
	var record any
	if subject, ok := ctx.subjectInstance().(*Record); ok {
		record = subject.Attributes
	}
	data := map[string]any{}
	for _, entry := range ctx.where.tree.entries {
		if entry.field == nil {
			continue
		}
		if entry.field.relationship != nil || associationOf(entry.field.Field) != nil {
			return nil, errors.New("filament: relationship fields require model persistence")
		}
		value, supplied := getPath(ctx.State.values(), entry.path)
		if !supplied {
			continue
		}
		name := entry.field.persistenceColumn(nil)
		if attribute := attributes[name]; attribute != nil {
			if err := attribute.UpdateAuthorization(ctx, record); err != nil {
				return nil, err
			}
		} else if r.attributes != nil {
			continue
		}
		data[name] = value
	}

	return data, nil
}

func (a *resourceAction) saveSource(ctx *Context) error {
	owner := a.source
	here, err := owner.sourceContext(ctx)
	if err != nil {
		return err
	}
	var saved Record
	var original string
	if a.ability == abilityCreate {
		saved, err = owner.source.create(here, ctx.State.All())
	} else {
		record := ctx.subjectInstance().(*Record)
		original, _ = dataKey(record.Key)
		saved, err = owner.source.update(here, record, ctx.State.All())
	}
	if err != nil {
		return err
	}
	if key, ok := dataKey(saved.Key); !ok || original != "" && key != original {
		return errors.New("filament: the data source must return the saved record with its key")
	}
	ctx.subject = recordContext(ctx, &saved).subject

	return nil
}
