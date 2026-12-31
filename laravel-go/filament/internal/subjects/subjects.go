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
	"net/url"
	"reflect"
	"slices"
	"strings"
	"uuid"

	laravel "go.laravel.com"
	"go.laravel.com/broadcast"
	"go.laravel.com/config"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// Registry holds the key of each observed model and the application's viewer scope.
type Registry[C any] struct {
	Models map[reflect.Type]reflect.StructField
	Scope  func(ctx *C) (string, error)
	Lists  *Lists
}

// Lists collects each model's distinct ownership columns across the application's panels.
type Lists struct {
	fields map[reflect.Type]map[string]db.Field
}

// Register adds a scoped list, or a shared list if field is empty.
func (l *Lists) Register(record reflect.Type, field db.Field) {
	if l.fields == nil {
		l.fields = map[reflect.Type]map[string]db.Field{}
	}
	if l.fields[record] == nil {
		l.fields[record] = map[string]db.Field{}
	}
	l.fields[record][field.Column] = field
}

// ListChannel separates shared lists from lists scoped by a specific ownership column.
func (r *Registry[C]) ListChannel(ctx context.Context, record reflect.Type, column, owner string) (broadcast.Channel, error) {
	if _, observed := r.Models[record]; !observed {
		return broadcast.Channel{}, fmt.Errorf("filament: real-time lists require observing %s or an explicit subject key", record)
	}
	digest, err := databaseDigest(ctx, record, "list", column, owner)
	if err != nil {
		return broadcast.Channel{}, err
	}

	return broadcast.Private("filament.subject." + digest), nil
}

// SignalRecord signals only the record's own channel after commit, such as
// after its history changes, when the application observes its model.
// Failures are reported, so a committed write is never retried.
func SignalRecord[C any](ctx context.Context, record any) {
	registry := installed[C](ctx)
	if registry == nil {
		return
	}
	if _, observed := registry.Models[reflect.Indirect(reflect.ValueOf(record)).Type()]; !observed {
		return
	}
	channel, err := registry.Channel(ctx, record)
	if err == nil {
		err = db.AfterCommit(ctx, func(ctx context.Context) error {
			if err := broadcast.SendNow(ctx, channel, "filament.subject.changed", struct{}{}); err != nil {
				laravel.Report(ctx, err)
			}

			return nil
		})
	}
	if err != nil {
		laravel.Report(ctx, err)
	}
}

// installed returns the registry, or nil when the application doesn't install real-time updates.
func installed[C any](ctx context.Context) (registry *Registry[C]) {
	defer func() {
		if recover() != nil {
			registry = nil
		}
	}()

	return laravel.ServicesOf[*Registry[C]](ctx)
}

// Channels snapshots the record and its current and previous list owners before commit.
func (r *Registry[C]) Channels(ctx context.Context, subject any, changes []model.Change) ([]broadcast.Channel, error) {
	channel, err := r.Channel(ctx, subject)
	if err != nil {
		return nil, err
	}
	channels := []broadcast.Channel{channel}
	record := reflect.Indirect(reflect.ValueOf(subject))
	for column, field := range r.Lists.fields[record.Type()] {
		for _, owner := range listOwners(record, field, changes) {
			list, err := r.ListChannel(ctx, record.Type(), column, owner)
			if err != nil {
				return nil, err
			}
			channels = append(channels, list)
		}
	}

	return channels, nil
}

func listOwners(record reflect.Value, field db.Field, changes []model.Change) []string {
	if field.Column == "" {
		return []string{""}
	}
	current, _ := record.FieldByIndexErr(field.Index)
	values := []reflect.Value{current}
	for _, change := range changes {
		if change.Column == field.Column {
			values = append(values, reflect.ValueOf(change.Old))
		}
	}
	var owners []string
	for _, value := range values {
		owner := reflect.Indirect(value)
		if !owner.IsValid() || owner.IsZero() {
			continue
		}
		if id, err := keys.Model(owner.Interface()); err == nil && !slices.Contains(owners, id) {
			owners = append(owners, id)
		}
	}

	return owners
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
	return databaseDigest(ctx, typeOf, "model", id)
}

func databaseDigest(ctx context.Context, typeOf reflect.Type, kind string, identity ...string) (string, error) {
	name, source, table, err := modelSource(ctx, typeOf)
	if err != nil {
		return "", err
	}

	return Digest(ctx, append([]string{kind, typeOf.PkgPath(), typeOf.Name(), name, cmp.Or(source.WriteURL, source.URL), table}, identity...)...)
}

// ModelIdentity identifies a durable target by its logical database, independently of its server and credentials.
func ModelIdentity(ctx context.Context, typeOf reflect.Type, id string) ([]string, error) {
	name, source, table, err := modelSource(ctx, typeOf)
	if err != nil {
		return nil, err
	}
	database, err := databaseIdentity(cmp.Or(source.WriteURL, source.URL))
	if err != nil {
		return nil, err
	}

	return []string{"model", typeOf.PkgPath(), typeOf.Name(), name, database, table, id}, nil
}

func modelSource(ctx context.Context, typeOf reflect.Type) (string, config.Connection, string, error) {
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
			return "", source, "", errors.New("filament: model identity requires a configured database connection")
		}
		name = database.Default
	}

	table := db.TableName(typeOf.Name())
	if named, ok := reflect.New(typeOf).Interface().(interface{ TableName() string }); ok {
		table = named.TableName()
	}

	return name, source, table, nil
}

func databaseIdentity(writer string) (string, error) {
	// SQLite names the database by its literal filename, including relative paths and :memory:.
	if strings.HasPrefix(writer, "sqlite:") {
		path, _, _ := strings.Cut(strings.TrimPrefix(writer, "sqlite:"), "?")

		return path, nil
	}
	parsed, err := url.Parse(writer)
	if err != nil || parsed.Scheme == "" || parsed.Opaque != "" {
		return "", errors.New("filament: model identity requires a valid database URL")
	}

	// The logical database survives moving servers, so hosts, ports and credentials stay out.
	return strings.TrimPrefix(parsed.Path, "/") + "\x00" + parsed.Query().Get("search_path"), nil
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
