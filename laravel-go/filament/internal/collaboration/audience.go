// Package collaboration checks the audience of a shared page or record.
package collaboration

import (
	"errors"
	"reflect"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"

	"github.com/filamentphp/filament-laravel-go"
)

// Identity returns a participant's stable type and authentication identifier.
func Identity[U auth.Authenticatable](user U) string {
	typeOf := reflect.TypeFor[U]()

	return typeOf.PkgPath() + "." + typeOf.Name() + ":" + user.AuthIdentifier()
}

// DisplayName returns the participant's Name field, or "Participant" when it is blank.
func DisplayName[U any](user *U) string {
	name := reflect.ValueOf(user).Elem().FieldByName("Name")
	if name.Kind() == reflect.String && strings.TrimSpace(name.String()) != "" {
		return name.String()
	}

	return "Participant"
}

// Participant loads the identified user only while the panel, tenant and authorize callback still allow them.
func Participant[U auth.Authenticatable](ctx *filament.Context, identity string, authorize func(*filament.Context, *U) error) (*U, error) {
	_, id, ok := strings.Cut(identity, ":")
	if !ok || id == "" {
		return nil, nil
	}
	query, err := ctx.NewQuery[U]()
	if err != nil {
		return nil, err
	}
	user, err := query.Find(ctx, id)
	if db.IsNotFound(err) {
		return nil, nil
	}
	if err != nil || Identity(user) != identity {
		return nil, err
	}
	if allowed, err := ctx.AllowsParticipant(&user); err != nil || !allowed {
		return nil, err
	}
	if err := authorize(ctx.Clone(), &user); err != nil {
		if _, denied := errors.AsType[*auth.Denial](err); denied {
			return nil, nil
		}

		return nil, err
	}

	return &user, nil
}
