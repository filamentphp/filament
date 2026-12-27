package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestInboxRejectsAmbiguousItemKeysAcrossSources(t *testing.T) {
	for _, key := range []string{"", "  ", "call.1", "call-1"} {
		t.Run(key, func(t *testing.T) {
			inbox := schemas.NewInbox().Sources(
				func(*filament.Context) ([]*schemas.InboxItem, error) {
					return []*schemas.InboxItem{schemas.NewInboxItem("call-1")}, nil
				},
				func(*filament.Context) ([]*schemas.InboxItem, error) {
					return []*schemas.InboxItem{schemas.NewInboxItem(key)}, nil
				},
			)
			newPage(t, inbox).Get(editPage).AssertInternalServerError()
		})
	}
}
