// Package subjects shares model identities between reads and writes.
package subjects

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"reflect"
	"strings"
	"uuid"

	"go.laravel.com/broadcast"
	"go.laravel.com/config"
	"go.laravel.com/crypt"
	"go.laravel.com/db"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// Registry holds the key of each observed model and the application's viewer scope.
type Registry[C any] struct {
	Models map[reflect.Type]reflect.StructField
	Scope  func(ctx *C) (string, error)
}

// Channel identifies an application-wide key or a model on the database selected by ctx.
func (r *Registry[C]) Channel(ctx context.Context, subject any) (broadcast.Channel, error) {
	var digest string
	var err error
	if key, ok := subject.(string); ok {
		if strings.TrimSpace(key) == "" {
			return broadcast.Channel{}, errors.New("filament: a subject key must be a nonempty string")
		}
		digest, err = Digest(ctx, "key", key)
	} else {
		digest, err = r.modelDigest(ctx, subject)
	}
	if err != nil {
		return broadcast.Channel{}, err
	}

	return broadcast.Private("filament.subject." + digest), nil
}

func (r *Registry[C]) modelDigest(ctx context.Context, record any) (string, error) {
	value := reflect.Indirect(reflect.ValueOf(record))
	if !value.IsValid() {
		return "", errors.New("filament: real-time updates require an existing model or an explicit subject key")
	}
	typeOf := value.Type()
	field, ok := r.Models[typeOf]
	if !ok {
		return "", fmt.Errorf("filament: real-time updates require observing %s or an explicit subject key", typeOf)
	}
	key, err := value.FieldByIndexErr(field.Index)
	if err != nil || key.IsZero() {
		return "", errors.New("filament: real-time updates require a primary key")
	}
	var id string
	switch {
	case keys.IsScalar(key.Kind()):
		id = keys.String(key)
	case key.Type() == reflect.TypeFor[uuid.UUID]():
		id = key.Interface().(uuid.UUID).String()
	default:
		return "", errors.New("filament: real-time updates require a string, integer or UUID primary key")
	}

	return ModelDigest(ctx, typeOf, id)
}

// ModelDigest identifies a model on the configured database selected by ctx.
func ModelDigest(ctx context.Context, typeOf reflect.Type, id string) (string, error) {
	// Models don't retain a connection. Transactions and their outer contexts share the writer pool.
	database := config.From(ctx).Database
	var name string
	source := database.Connection
	pool := db.From(ctx).Pool()
	for candidate, connection := range database.Connections {
		if pool != nil && db.From(db.Connection(ctx, candidate)).Pool() == pool {
			name, source = candidate, connection

			break
		}
	}
	if name == "" {
		// A nil binding clears the context override so From resolves the application's default pool.
		if pool == nil || db.From((*db.DB)(nil).Context(ctx)).Pool() != pool {
			return "", errors.New("filament: model identity requires a configured database connection")
		}
		name = database.Default
	}

	table := db.TableName(typeOf.Name())
	if named, ok := reflect.New(typeOf).Interface().(interface{ TableName() string }); ok {
		table = named.TableName()
	}

	return Digest(ctx, "model", typeOf.PkgPath(), typeOf.Name(), name, cmp.Or(source.WriteURL, source.URL), table, id)
}

// Digest binds a sequence of values to this application's key without exposing them.
func Digest(ctx context.Context, values ...string) (string, error) {
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return "", err
	}
	signature := hmac.New(sha256.New, encrypter.Keys()[0])
	_, _ = fmt.Fprintf(signature, "%q", values)

	return hex.EncodeToString(signature.Sum(nil)), nil
}
