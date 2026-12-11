package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
)

func TestColorsRejectInvalidAndDuplicateRegistrations(t *testing.T) {
	for name, configure := range map[string]func(){
		"name":            func() { filament.SingleColor("bad; color:red") },
		"empty":           func() { filament.PaletteColor("brand") },
		"duplicate shade": func() { filament.PaletteColor("brand", 100, 100) },
		"range":           func() { filament.PaletteColor("brand", 1001) },
		"duplicate name": func() {
			filament.NewPage("colors").Colors(filament.SingleColor("navy"), filament.PairedColor("navy"))
		},
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("invalid configuration was accepted")
				}
			}()
			configure()
		})
	}
}
