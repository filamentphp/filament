package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func CollaborationCenter() *filament.Page {
	return filament.NewPage("collaboration-center").Title("Collaboration center").Content([]filament.Component{
		schemas.NewCollaborationCenter(),
	})
}
