// Package history shares the tracking registry and stable database identity between reads and writes.
package history

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"sync/atomic"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"go.laravel.com/model"
)

// Registry contains the current tracking settings for each observed model.
type Registry map[reflect.Type]Fields

// Fields is the read side of a typed tracking configuration.
type Fields interface {
	GetFields() []string
	GetFieldsWithoutValues() []string
}

// HasCondition reports whether tracking, a *history.Tracking[T], restricts
// its writes with When. Package history sets it.
var HasCondition = func(Fields) bool { return false }

// Identity follows the record's logical database, independently of its server, credentials and application key.
func Identity[T any](ctx context.Context, record *T) (string, error) {
	typeOf := reflect.TypeFor[T]()
	field, err := model.KeyField(typeOf)
	if err != nil {
		return "", err
	}
	key, err := reflect.ValueOf(record).Elem().FieldByIndexErr(field.Index)
	if err != nil || key.IsZero() {
		return "", errors.New("filament: history requires a persisted model key")
	}
	id, err := keys.Model(key.Interface())
	if err != nil {
		return "", err
	}
	identity, err := subjects.ModelIdentity(ctx, typeOf, id)
	if err != nil {
		return "", err
	}
	encoded, err := json.Marshal(identity)
	if err != nil {
		return "", err
	}

	return fmt.Sprintf("%x", sha256.Sum256(encoded)), nil
}

type currentChange struct{}

// Requested attributes a reviewer's write to both participants in the approval.
type Requested struct {
	Group, RequesterID string
	PerformedBy        any
}

// Recovery binds the one allowed report to the record the user reviewed.
type Recovery struct {
	Requested
	Subject string
	ID      string
	Reports atomic.Int32
}

// WithChange describes the writes in ctx. A later call replaces it for the returned context only.
func WithChange(ctx context.Context, change any) context.Context {
	return context.WithValue(ctx, currentChange{}, change)
}

// CurrentChange returns the innermost value passed to WithChange, or nil.
func CurrentChange(ctx context.Context) any { return ctx.Value(currentChange{}) }

type panelUser struct{}

type panelSave struct {
	user   any
	active atomic.Bool
}

// WithPanelUser marks writes in ctx as a panel form save by its signed-in user, which may be nil, until end is called.
// Contexts kept for later work, such as after-commit callbacks, then see no panel save.
func WithPanelUser(ctx context.Context, user any) (marked context.Context, end func()) {
	save := &panelSave{user: user}
	save.active.Store(true)

	return context.WithValue(ctx, panelUser{}, save), func() { save.active.Store(false) }
}

type approvedRun struct{}

type approval struct {
	user   any
	group  string
	active atomic.Bool
}

// WithApproval marks writes in ctx as an approved run by user, which may be nil, grouped under the round's ID, until end is called.
func WithApproval(ctx context.Context, user any, group string) (marked context.Context, end func()) {
	run := &approval{user: user, group: group}
	run.active.Store(true)

	return context.WithValue(ctx, approvedRun{}, run), func() { run.active.Store(false) }
}

// Approval reports whether ctx is in a running approved run, with its performer and round ID.
func Approval(ctx context.Context) (user any, group string, ok bool) {
	run, ok := ctx.Value(approvedRun{}).(*approval)
	if !ok || !run.active.Load() {
		return nil, "", false
	}

	return run.user, run.group, true
}

// PanelUser reports whether ctx is in a running panel form save, and its signed-in user.
func PanelUser(ctx context.Context) (any, bool) {
	save, ok := ctx.Value(panelUser{}).(*panelSave)
	if !ok || !save.active.Load() {
		return nil, false
	}

	return save.user, true
}
