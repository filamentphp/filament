package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

func Inbox(products *filament.Resource[models.Product]) *filament.Page {
	return filament.NewPage("inbox").Content([]filament.Component{
		schemas.NewInbox().Sources(actions.ApprovalsInbox(products)),
	})
}
