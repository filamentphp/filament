package filament

import (
	"context"
	"crypto/hmac"
	"errors"
	"fmt"
	"reflect"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"go.laravel.com/auth"
)

// ErrStaleRecord signals that the caller must review a fresh record before continuing.
var ErrStaleRecord = errors.New("filament: missing or stale read identifier")

func rejectedStaleRecord(err error) bool {
	return err == ErrStaleRecord //nolint:errorlint // An after-commit failure can wrap the same error after the write succeeded.
}

// RequiresReadIdentifier rejects calls without a matching read on this resource.
func (a *Action) RequiresReadIdentifier(required bool) *Action {
	if a.isRegistered != nil {
		panic("filament: set RequiresReadIdentifier on the action definition, not a copy from actions.Lookup")
	}
	a.requiresReadIdentifier = required

	return a
}

// ReadIdentifierUsing selects a version that changes on every relevant write.
func (r *Resource[T]) ReadIdentifierUsing[V ~string | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64](version func(context.Context, *T) (V, error)) *Resource[T] {
	if version == nil {
		panic("filament: use WithoutReadIdentifierUsing to remove the version callback")
	}
	r.version = func(ctx context.Context, record *T) (string, error) {
		value, err := version(ctx, record)
		return keys.String(reflect.ValueOf(value)), err
	}

	return r
}

// WithoutReadIdentifierUsing stops issuing read identifiers on this resource.
func (r *Resource[T]) WithoutReadIdentifierUsing() *Resource[T] {
	r.version = nil
	return r
}

func (r *Resource[T]) hasReadIdentifier() bool { return r.version != nil }

func (r *Resource[T]) checkReadIdentifiers(at location) []error {
	if r.version != nil {
		return nil
	}
	var problems []error
	for name, action := range r.actionRegistry {
		if action.template.requiresReadIdentifier {
			problems = append(problems, at.and("action", name).problem("configure ReadIdentifierUsing on the resource"))
		}
	}

	return problems
}

func (r *Resource[T]) recordKey(record *T) (string, error) {
	return r.recordsForActions().recordKey(record)
}

func (r *modelRecords[T]) recordKey(record *T) (string, error) {
	if r.host != nil && r.host.source != nil {
		key, ok := dataKey(any(record).(*Record).Key)
		if !ok {
			return "", errors.New("filament: a source record needs a non-empty string or integer key")
		}

		return key, nil
	}

	return keys.Model(r.key.Value(reflect.ValueOf(record).Elem()).Interface())
}

func (r *Resource[T]) readIdentifier(ctx context.Context, record *T) (string, error) {
	if r == nil || r.version == nil {
		return "", nil
	}
	key, err := r.recordKey(record)
	if err != nil {
		return "", err
	}
	version, err := r.version(ctx, record)
	if err != nil {
		return "", err
	}
	var identity string
	if r.source != nil {
		identity, err = subjects.Digest(ctx, "source", r.source.name, key)
	} else {
		identity, err = subjects.ModelDigest(ctx, reflect.TypeFor[T](), key)
	}
	if err != nil {
		return "", err
	}
	panel, tenantKeyValue, err := recordScope(ctx)
	if err != nil {
		return "", err
	}

	values := []string{"read", panel, tenantKeyValue, auth.ID(ctx), r.slug, identity, version}
	if r.parent != nil {
		// A read under one parent never authorizes a write under another.
		parents, err := parentRouteKeys(ctx, r)
		if err != nil {
			return "", err
		}
		values = append(values, fmt.Sprint(parents))
	}

	return subjects.Digest(ctx, values...)
}

func recordScope(ctx context.Context) (string, string, error) {
	var panel, tenantKeyValue string
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo != nil && memo.panel != nil {
		panel = memo.panel.id
	}
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok {
		panel = tenant.panel.id
		var err error
		tenantKeyValue, err = keys.Model(tenant.key)
		if err != nil {
			return "", "", err
		}
	}

	return panel, tenantKeyValue, nil
}

func (r *Resource[T]) actionRecord(ctx context.Context, key any, action *Action, identifier *string) (T, error) {
	check := action.requiresReadIdentifier || identifier != nil
	record, err := r.findModel(ctx, key, action.requiresRecordLock || action.approval != nil || check)
	if relationship := action.parentRelationship(); err == nil && relationship != nil {
		// A stale read must not reveal that an unrelated record exists.
		err = relationship.check(ctx, &record, true)
	}
	if err != nil || !check {
		return record, err
	}

	return record, r.checkReadIdentifier(ctx, &record, identifier)
}

func (r *Resource[T]) checkReadIdentifier(ctx context.Context, record *T, identifier *string) error {
	current, err := r.readIdentifier(ctx, record)
	if err != nil {
		return err
	}
	if current == "" || identifier == nil || !hmac.Equal([]byte(current), []byte(*identifier)) {
		return ErrStaleRecord
	}

	return nil
}
