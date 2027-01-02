package forms

import (
	"context"
	"errors"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func init() {
	fields.ConfigureRecordSelect = func(picker *fields.RecordSelect) {
		relationship := &picker.Field.(*Select).relationship
		relationship.picker = picker
		// A restriction set through RecordSelect applies unless the action sets its own.
		picker.AuthorizesOptions = picker.AuthorizesOptions || relationship.authorize != nil
	}
}

func bindRecordSelect[Parent, Related any, Self filament.Field](field *selectField[Self], metadata optionRelationship, load func(*filament.Context, optionLookup) ([]SelectOption, error)) {
	picker := field.relationship.picker
	picker.Related = reflect.TypeFor[Related]()
	picker.Change = func(ctx context.Context, data map[string]any, using any) (func() error, error) {
		here := ctx.(*filament.Context)
		parent, err := here.Subject[Parent]()
		if err != nil {
			return nil, err
		}
		records := map[any]*Related{}
		var relatedKeys []any
		var byPivot bool
		keys, err := field.authorizedKeys(here, data["recordId"], func(ctx *filament.Context, values []string) ([]SelectOption, error) {
			return load(ctx, optionLookup{values: values, lock: true, selected: func(key, record any, pivot bool) {
				records[key], byPivot = record.(*Related), pivot
				relatedKeys = append(relatedKeys, metadata.key.Value(reflect.ValueOf(record).Elem()).Interface())
			}})
		})
		if err != nil {
			return nil, err
		}
		if len(keys) == 0 || !picker.Linking() && len(keys) != 1 {
			return nil, filament.ErrInvalidOption
		}
		var pivot db.Values
		if picker.ValidatePivotData != nil {
			pivot, err = picker.ValidatePivotData(ctx, metadata.join, data)
			if err != nil {
				return nil, err
			}
		}
		// No write or custom handler runs until every selector has passed the locked lookup.
		for _, key := range keys {
			record := records[key]
			if using != nil {
				// Hooks and earlier writes may have changed the shared form state.
				for _, attribute := range picker.PivotAttributes.([]*filament.Attribute) {
					here.State.Set(attribute.Name(), pivot[attribute.Name()])
				}
				err = using.(func(*filament.Context, *Related) error)(here, record)
			} else {
				err = changeRelationship(here, parent, record, metadata, picker.Verb, key, byPivot, pivot)
			}
			if err != nil {
				return nil, err
			}
		}

		return func() error {
			query, err := here.NewQuery[Related]()
			if err != nil {
				return err
			}
			owned, err := query.WhereIn(metadata.key.Column, relatedKeys).LockForUpdate().Get(ctx)
			if err == nil && len(owned) != len(relatedKeys) {
				return auth.DenyAsNotFound()
			}

			return err
		}, nil
	}
}

func relationshipLinks[Related, Parent any](ctx *filament.Context, parent *Parent, metadata optionRelationship) (*model.Builder[Related], error) {
	tenant, err := ctx.TenantScope[Related]()
	if err != nil {
		return nil, err
	}

	// tenantquery:allow model.Related: Restrict the parent's native relationship to the verified tenant.
	return tenant(model.Related[Related](parent, metadata.name)), nil
}

func changeRelationship[Parent, Related any](ctx *filament.Context, parent *Parent, record *Related, metadata optionRelationship, verb string, key any, byPivot bool, pivot db.Values) error {
	switch verb {
	case "attach":
		var links *model.Builder[Related]
		var before []any
		if metadata.scope != "" {
			scoped, err := relationshipLinks[Related](ctx, parent, metadata)
			if err != nil {
				return err
			}
			links = scoped.WhereEq(metadata.key.Column, key).LockForUpdate()
			before, err = links.Pluck[any](ctx, metadata.key.Column)
			if err != nil {
				return err
			}
		}
		// tenantquery:allow model.AttachWith: Both models were locked in their tenant scopes before checking link access.
		if err := model.AttachWith(ctx, parent, map[any]db.Values{key: pivot}, metadata.name); err != nil || links == nil {
			return err
		}
		// AttachWith doesn't fill columns from the scope. Even with duplicates, a new
		// link must be visible through the relationship before the transaction commits.
		after, err := links.Pluck[any](ctx, metadata.key.Column)
		if err == nil && len(after) != len(before)+1 {
			return filament.ErrActionFailed
		}

		return err
	case "detach":
		var affected int64
		var err error
		if byPivot {
			// DetachFrom takes related keys, not individual join IDs. Only remove the locked, scoped link.
			// tenantquery:allow db.Table: Match the authorized pivot ID and both verified endpoints.
			affected, err = db.Table(metadata.table).WhereEq("id", key).
				WhereEq(metadata.parentColumn, model.Keys([]Parent{*parent})[0]).
				WhereEq(metadata.relatedColumn, model.Keys([]Related{*record})[0]).Delete(ctx)
		} else {
			// tenantquery:allow model.DetachFrom: Only unlink the authorized member of this locked parent.
			affected, err = model.DetachFrom(ctx, parent, metadata.name, key)
		}
		if err == nil && affected != 1 {
			return filament.ErrInvalidOption
		}

		return err
	case "associate":
		if err := model.Relate(parent, record, metadata.name); err != nil {
			return err
		}
		// tenantquery:allow model.Save: Only the selected child locked in this tenant may move to the locked parent.
		return model.Save(ctx, record)
	case "dissociate":
		// tenantquery:allow model.Update: The locked child still belongs to this authorized parent and tenant.
		return model.Update(ctx, record, db.Values{metadata.foreignKey: nil})
	}

	return errors.New("filament: unknown relationship operation")
}

func pivotIDs[T any](ctx *filament.Context, linked *model.Builder[T], metadata optionRelationship, records []T) (map[string][]int64, error) {
	type link struct {
		ID        int64
		RelatedID string
	}
	column := metadata.table + ".id"
	rows, err := linked.WhereIn(metadata.key.Column, relationshipKeys(metadata, records)).OrderBy(column).
		Select(column, metadata.table+"."+metadata.relatedColumn+" as related_id").Get[link](ctx)
	if err != nil {
		return nil, err
	}
	ids := map[string][]int64{}
	for _, row := range rows {
		ids[row.RelatedID] = append(ids[row.RelatedID], row.ID)
	}

	return ids, nil
}
