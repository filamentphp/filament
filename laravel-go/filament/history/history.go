// Package history records committed model changes for Filament timelines.
package history

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"uuid"

	"github.com/filamentphp/filament-laravel-go"
	store "github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

// History installs tracking for all panels and workers in the application.
type History struct {
	models    store.Registry
	listeners []laravel.Listener
}

// New returns a package to install in laravel.Options.Packages.
func New() *History { return &History{models: store.Registry{}} }

// Record shows the current subject's history through the registered resource.
func Record[T any](resource *filament.Resource[T]) *filament.RecordHistory[T] {
	return filament.NewRecordHistory(resource)
}

// Observe tracks creates and updates of T. Report deletes explicitly because
// model.Deleted carries the caller's model, not the removed row.
func (h *History) Observe[T any](tracking *Tracking[T]) *History {
	if tracking == nil {
		panic("filament: Observe requires tracking settings")
	}
	typeOf := reflect.TypeFor[T]()
	_, registered := h.models[typeOf]
	h.models[typeOf] = tracking
	if registered {
		return h
	}
	h.listeners = append(h.listeners,
		laravel.ListenAtDispatch(func(ctx context.Context, event model.Created[T]) error {
			return ReportChange(ctx, &event.Model, nil, attributes(&event.Model))
		}),
		laravel.ListenAtDispatch(func(ctx context.Context, event model.Updated[T]) error {
			before, after := db.Values{}, db.Values{}
			for _, change := range event.Changes {
				before[change.Column], after[change.Column] = change.Old, change.New
			}

			return ReportChange(ctx, &event.Model, before, after)
		}),
	)

	return h
}

// GetTracking returns the settings for T, or nil if it isn't observed.
func (h *History) GetTracking[T any]() *Tracking[T] {
	tracking, _ := h.models[reflect.TypeFor[T]()].(*Tracking[T])

	return tracking
}

// Register installs the history migration, settings and model listeners.
func (h *History) Register(app *laravel.Registrar) error {
	for typeOf, tracking := range h.models {
		if _, err := model.KeyField(typeOf); err != nil {
			return err
		}
		columns := db.Fields(typeOf)
		for _, name := range tracking.GetFields() {
			if !slices.ContainsFunc(columns, func(field db.Field) bool { return field.Column == name }) {
				return fmt.Errorf("filament: unknown history column %q on %s", name, typeOf)
			}
		}
	}
	app.Services(h.models)
	app.Listeners(h.listeners...)
	app.Migrations(db.Migration{Name: "2026_01_01_000000_create_filament_history_table", Run: func(ctx context.Context) error {
		return schema.Create(ctx, "filament_history", func(table *schema.Blueprint) {
			table.Char("id").Length(36).Primary()
			table.Char("subject").Length(64)
			table.String("occurred_at").Length(27)
			table.LongText("payload")
			table.Index("subject", "occurred_at", "id")
		})
	}})

	return nil
}

// ReportChange records a write that bypassed model events. Omit a key for a
// missing value, and include it with nil for an explicit null.
func ReportChange[T any](ctx context.Context, record *T, before, after db.Values) error {
	tracking, _ := laravel.ServicesOf[store.Registry](ctx)[reflect.TypeFor[T]()].(*Tracking[T])
	if tracking == nil || record == nil {
		return errors.New("filament: report changes for a registered model instance")
	}
	current := store.CurrentChange(ctx)
	recovery, _ := current.(*store.Recovery)
	if recovery != nil && recovery.Reports.Add(1) != 1 {
		return wire.InvalidArguments("restore", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.additional_change"))
	}
	if track, err := tracking.ShouldTrack(ctx, record); err != nil || !track {
		return err
	}

	var fields []map[string]any
	for _, name := range tracking.GetFields() {
		old, hadValue := before[name]
		value, hasValue := after[name]
		if hadValue == hasValue && reflect.DeepEqual(old, value) {
			continue
		}
		field := map[string]any{"name": name}
		if !slices.Contains(tracking.withoutValues, name) {
			if hadValue {
				field["before"] = old
			}
			if hasValue {
				field["after"] = value
			}
		}
		fields = append(fields, field)
	}
	if len(fields) == 0 {
		return nil
	}

	var change Change
	if recovery != nil {
		current = recovery.Requested
	}
	switch current := current.(type) {
	case Change:
		change = current
	case store.Requested:
		change = Change{source: "approval", group: &current.Group, actor: actor(current.PerformedBy)}
		if recovery != nil {
			change.source = "recovery"
		}
		if change.actor != nil && current.RequesterID != "" {
			change.requester = new(*change.actor)
			change.requester.Name = current.RequesterID
		}
	default:
		change.source = "model"
		if user, panel := store.PanelUser(ctx); panel {
			change.source = "panel"
			change.actor = actor(user)
		} else if user, group, approved := store.Approval(ctx); approved {
			change.source, change.group = "approval", &group
			change.actor = actor(user)
		}
	}
	payload, err := json.Marshal(map[string]any{
		"source": change.source, "requestedBy": change.requester, "performedBy": change.actor,
		"group": change.group, "reason": change.reason, "fields": fields,
	})
	if err != nil {
		return err
	}
	subject, err := store.Identity(ctx, record)
	if err != nil {
		return err
	}
	var id string
	if recovery != nil {
		if subject != recovery.Subject || !db.InTransaction(ctx) {
			return wire.InvalidArguments("restore", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.not_updated"))
		}
		id = recovery.ID
	} else {
		id = uuid.NewV7().String()
	}
	occurredAt := date.Now(ctx).UTC().Format("2006-01-02T15:04:05.000000Z")

	// Signal live timelines only once the entry exists, even if the model's own signal arrives first.
	insert := func(ctx context.Context) error {
		// tenantquery:allow db.Table: Each entry belongs to the model on its writing connection.
		if err := db.Table("filament_history").Insert(ctx, db.Values{
			"id": id, "subject": subject, "occurred_at": occurredAt, "payload": string(payload),
		}); err != nil {
			return err
		}
		subjects.SignalRecord[filament.Context](ctx, record)

		return nil
	}
	if recovery != nil {
		return insert(ctx)
	}

	return db.AfterCommit(ctx, insert)
}

func attributes[T any](record *T) db.Values {
	values := db.Values{}
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if value, err := reflect.ValueOf(record).Elem().FieldByIndexErr(field.Index); err == nil {
			values[field.Column] = value.Interface()
		}
	}

	return values
}

// actor identifies a user Filament passed in, or nobody.
func actor(user any) *Actor {
	if user, ok := user.(auth.Authenticatable); ok {
		return new(User(user))
	}

	return nil
}
