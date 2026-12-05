package pages

import "github.com/filamentphp/filament-go"

func Settings() *filament.Page {
	return filament.NewPage("settings").WithTitle("Settings").WithSchema(
		filament.NewSection("General").WithSchema(filament.NewText("Settings will appear here.")),
	)
}
