package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func EmptyStates() *filament.Page {
	return filament.NewPage("empty-states").Title("Empty states").Content([]filament.Component{
		schemas.NewEmptyState("No projects yet").
			Key("projects").
			Description("Create your first project to start organizing tasks.").
			Icon(filament.HeroiconOutlinedFolderOpen).
			Footer([]filament.Component{
				actions.NewAction("createProject").Icon(filament.HeroiconPlus).URL("/admin/projects"),
			}),
		schemas.NewEmptyState("No files attached").
			Key("files").
			Description("Upload photos or documents from your device.").
			Icon(filament.HeroiconOutlinedPhoto).
			IconColor(filament.ColorIndigo).
			IconSize(filament.IconSizeMedium).
			Compact(true).
			Footer([]filament.Component{
				actions.NewAction("uploadFiles").Link().URL("/admin/file-uploads"),
			}),
		schemas.NewSection("Activity").Schema([]filament.Component{
			schemas.NewEmptyState("No recent activity").
				HeadingLevel(schemas.HeadingLevelH3).
				Description("Updates will appear here when someone completes a task.").
				Icon(filament.HeroiconOutlinedClock).
				IconColor(filament.ColorGray).
				Contained(false),
		}),
	})
}
