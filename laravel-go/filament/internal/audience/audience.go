// Package audience identifies users across user types for shared records.
package audience

import (
	"context"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
)

// Identity returns a user's stable type and authentication identifier.
func Identity[U auth.Authenticatable](user U) string {
	typeOf := reflect.TypeFor[U]()

	return typeOf.PkgPath() + "." + typeOf.Name() + ":" + user.AuthIdentifier()
}

// DisplayName returns the user's Name field, or "Participant" when it is blank.
func DisplayName[U any](ctx context.Context, user *U) string {
	name := reflect.ValueOf(user).Elem().FieldByName("Name")
	if name.Kind() == reflect.String && strings.TrimSpace(name.String()) != "" {
		return name.String()
	}

	return localization.Get(ctx, "filament-panels::collaboration.participant")
}
