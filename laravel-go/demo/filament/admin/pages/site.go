package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

func Site() *filament.Page {
	return filament.NewPage("site").Title("Site settings").Content([]filament.Component{
		schemas.NewSection("Site settings").
			Description("Configuration for your workspace.").
			Schema([]filament.Component{
				forms.NewForm("settings").
					SubmitActionLabel("Save settings").
					FillUsing(fillFromSession("site-settings", map[string]any{
						"site_name": "Acme Studio", "slug": "acme-studio",
						"support_email": "hello@example.com", "support_phone": "", "brand_color": "#2563eb",
					})).
					SubmitUsing(func(ctx *filament.Context, submitted map[string]any) error {
						if submitted["site_name"] == "admin" {
							var invalid validation.Errors
							invalid.Add("site_name", "Choose a name other than admin.")

							return &web.InputError{Fields: invalid}
						}

						ctx.Request().Session().Put("site-settings", submitted)

						return nil
					}).
					Columns(2).
					Schema(filament.NewSchema(
						forms.NewTextInput("site_name").Required(true).MaxLength(80).LiveOnBlur(true).
							HelperText("The name your customers see.").
							AfterStateUpdated(func(ctx *filament.Context) error {
								oldName, _ := ctx.Old.(string)
								if ctx.Get("slug") == str.Slug(str.ASCII(oldName)) {
									ctx.Set("slug", str.Slug(str.ASCII(ctx.String("site_name"))))
								}

								return nil
							}),
						forms.NewTextInput("slug").Label("Site address").Required(true).
							Rules([]validation.Rule{
								rule.Regex(`^[a-z0-9]+(?:-[a-z0-9]+)*$`).Message("Use lowercase letters, numbers and single dashes."),
							}).
							Prefix("https://").Suffix(".example.com"),
						forms.NewTextInput("support_email").Email().Label("Support email").
							HelperText("Leave empty to use a support phone number."),
						infolists.NewTextEntry("site_name").Label("Preview").Placeholder("Your site"),
						infolists.NewTextEntry("contact_method").HiddenLabel(true).
							State(filament.When[any](filament.State("support_email").IsFilled(), "Customers can contact you by email.", nil)).
							Placeholder(filament.When(filament.State("support_phone").IsFilled(),
								"Customers can contact you by phone.", "Add a phone number so customers can reach you.",
							)),
						forms.NewTextInput("support_phone").Tel().Label("Support phone").Required(true).
							Visible(filament.State("support_email").IsBlank()),
						forms.NewColorPicker("brand_color").Label("Brand color").
							PresetColors([][2]string{{"#2563eb", "Blue"}, {"#16a34a", "Green"}, {"#d97706", "Amber"}, {"#dc2626", "Red"}}).
							EyeDropper(true).
							Copyable(true).
							HexColor(),
					).FromState(true)),
			}),
		schemas.NewSection("Brand colors").
			Description("Select a swatch to copy its color.").
			Schema(filament.NewSchema(
				infolists.NewColorEntry("primary").Default("#6366f1").Copyable(true).CopyMessage("Primary color copied"),
				infolists.NewColorEntry("accents").State([]string{"hsl(188 86% 43%)", "rgb(16, 185, 129)", "rgba(245, 158, 11, 0.8)"}).
					Tooltip(func(ctx *filament.Context) (string, error) {
						color, _ := ctx.EntryState().(string)

						return color, nil
					}).Copyable(true),
				infolists.NewColorEntry("background").Placeholder("Not set"),
			).Columns(3)),
	})
}
