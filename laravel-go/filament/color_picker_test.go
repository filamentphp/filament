package filament_test

import (
	"context"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/lang"
)

func TestColorPickerResolvesFormatPresetColorsAndLoadingPlaceholderFromCallbacksDuringTheRequest(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("mode").Default("rgb"),
		forms.NewColorPicker("color").
			Format(func(ctx *filament.Context) (forms.ColorFormat, error) {
				return forms.ColorFormat(ctx.String("mode")), nil
			}).
			PresetColors(func(*filament.Context) ([][2]string, error) {
				return [][2]string{{"rgb(239, 68, 68)", "Red"}, {"rgb(17, 24, 39)", ""}}, nil
			}).
			LoadingPlaceholder(func(*filament.Context) (filament.HTMLString, error) { return "<span>Loading colors…</span>", nil }).
			EyeDropper(true).
			Copyable(true),
		forms.NewColorPicker("list").
			PresetColors(func(*filament.Context) ([]string, error) { return []string{"#ffffff"}, nil }),
	}))

	const field = "page.schema.0.schema.1.props."
	client.Get(editPage).AssertOK().
		AssertProp(field+"format", "rgb").
		AssertProp(field+"presetColors", []map[string]string{
			{"color": "rgb(239, 68, 68)", "label": "Red"},
			{"color": "rgb(17, 24, 39)", "label": "rgb(17, 24, 39)"},
		}).
		AssertProp(field+"loadingPlaceholder", "<span>Loading colors…</span>").
		AssertProp(field+"copyMessage", "Copied").
		AssertProp(field+"eyeDropper", true).
		AssertProp("page.schema.0.schema.2.props.presetColors", []map[string]string{{"color": "#ffffff", "label": "#ffffff"}}).
		AssertProp("page.schema.0.schema.2.props.loadingPlaceholder", nil)
	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).Get(editPage).AssertOK().
		AssertProp(field+"copyMessage", "تم النسخ")
}

func TestColorPickerSettingsReplaceEarlierCalls(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewColorPicker("color").
			RGBA().Hex().
			PresetColors([]string{"#000000"}).PresetColors([][2]string{{"#ffffff", "White"}}).
			Copyable(true).CopyMessage("Copied!").CopyMessage(""),
		forms.NewColorPicker("accent").Default("#0ea5e9"),
	}))

	const field = "page.schema.0.schema.0.props."
	client.Get(editPage).AssertOK().
		AssertProp(field+"format", "hex").
		AssertProp(field+"presetColors", []map[string]string{{"color": "#ffffff", "label": "White"}}).
		AssertProp(field+"copyMessage", "Copied").
		AssertProp("page.schema.0.props.state.color", "").
		AssertProp("page.schema.0.props.state.accent", "#0ea5e9")
}

func TestColorPickerRejectsAFormatThePickerDoesNotWrite(t *testing.T) {
	const want = `filament: unsupported color picker format ["oklch"]`
	page := filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{
		forms.NewColorPicker("color").Format(forms.ColorFormat("oklch")),
	})})
	if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), want) {
		t.Fatalf("got %v, want an error containing %s", err, want)
	}

	newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewColorPicker("color").Format(func(*filament.Context) (forms.ColorFormat, error) { return "oklch", nil }),
	})).Get(editPage).AssertInternalServerError()
}

func TestColorPickerLetsTheBrowserAddRepeaterItemsOnlyWithoutCallbacks(t *testing.T) {
	if forms.NewColorPicker("color").HSL().PresetColors([]string{"#fff"}).LocalItemSupport().Component == nil {
		t.Error("got no local item support for fixed settings")
	}
	if forms.NewColorPicker("color").PresetColors(func(*filament.Context) ([]string, error) { return nil, nil }).LocalItemSupport().Component != nil {
		t.Error("got local item support for preset colors from a callback")
	}
}
