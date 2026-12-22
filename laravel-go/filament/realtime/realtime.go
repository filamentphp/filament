// Package realtime publishes subject changes for read-only Filament components.
package realtime

import (
	"context"
	"reflect"

	laravel "go.laravel.com"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

// Realtime registers the viewer scope and model listeners shared by all panels and workers in one app.
type Realtime struct {
	registry  subjects.Registry[filament.Context]
	listeners []laravel.Listener
	problem   error
}

// New returns a package to install in laravel.Options.Packages.
func New() *Realtime {
	return &Realtime{registry: subjects.Registry[filament.Context]{Models: map[reflect.Type]reflect.StructField{}}}
}

// Observe signals committed creates, updates and deletes of exactly T.
func (r *Realtime) Observe[T any]() *Realtime {
	typeOf := reflect.TypeFor[T]()
	if _, observed := r.registry.Models[typeOf]; observed || r.problem != nil {
		return r
	}
	key, err := model.KeyField(typeOf)
	if err != nil {
		r.problem = err

		return r
	}
	r.registry.Models[typeOf] = key
	signal := func(ctx context.Context, record T, changes []model.Change) error {
		if err := broadcastChange(ctx, record, changes); err != nil {
			laravel.Report(ctx, err)
		}

		return nil
	}
	r.listeners = append(r.listeners,
		laravel.ListenAtDispatch(func(ctx context.Context, event model.Created[T]) error { return signal(ctx, event.Model, nil) }),
		laravel.ListenAtDispatch(func(ctx context.Context, event model.Updated[T]) error {
			return signal(ctx, event.Model, event.Changes)
		}),
		laravel.ListenAtDispatch(func(ctx context.Context, event model.Deleted[T]) error { return signal(ctx, event.Model, nil) }),
	)

	return r
}

// ScopeUsing binds reads to additional trusted context, such as the current tenant.
// Without an authenticated user, it must identify the viewer, such as by session ID.
func (r *Realtime) ScopeUsing(scope func(ctx *filament.Context) (string, error)) *Realtime {
	if scope == nil {
		panic("filament: ScopeUsing takes a callback, not nil")
	}
	r.registry.Scope = scope

	return r
}

// WithoutScope removes the extra scope and requires an authenticated viewer.
func (r *Realtime) WithoutScope() *Realtime {
	r.registry.Scope = nil

	return r
}

// Register installs the subscriptions and listeners in the Laravel application.
func (r *Realtime) Register(app *laravel.Registrar) error {
	if r.problem != nil {
		return r.problem
	}
	registry := r.registry
	registry.Lists = laravel.Builder[subjects.Lists](app)
	app.Services(&registry)
	app.Listeners(r.listeners...)

	return nil
}

// BroadcastChange signals a change to an observed model (value or pointer) or
// an explicit subject key after the outermost transaction in ctx commits.
// Delivery errors are reported separately and never fail the write.
func BroadcastChange(ctx context.Context, subject any) error {
	return broadcastChange(ctx, subject, nil)
}

type subjectChanged struct{ channels []broadcast.Channel }

func (s subjectChanged) BroadcastOn() []broadcast.Channel { return s.channels }
func (subjectChanged) BroadcastAs() string                { return "filament.subject.changed" }
func (subjectChanged) BroadcastWith() any                 { return struct{}{} }
func (subjectChanged) BroadcastNow() bool                 { return true }

func broadcastChange(ctx context.Context, subject any, changes []model.Change) error {
	registry := laravel.ServicesOf[*subjects.Registry[filament.Context]](ctx)
	channels, err := registry.Channels(ctx, subject, changes)
	if err != nil {
		return err
	}

	return db.AfterCommit(ctx, func(ctx context.Context) error {
		if err := broadcast.From(ctx).Event(ctx, subjectChanged{channels: channels}); err != nil {
			laravel.Report(ctx, err)
		}

		return nil
	})
}
