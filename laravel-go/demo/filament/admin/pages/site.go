package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

func Site() *filament.Page {
	return filament.NewPage("site").Title("Site settings").Schema([]filament.Component{
		filament.NewSection("Site settings").
			Description("Configuration for your workspace.").
			Schema([]filament.Component{
				filament.NewForm("settings").
					SubmitActionLabel("Save settings").
					FillUsing(fillFromSession("site-settings", map[string]any{
						"site_name": "Acme Studio", "slug": "acme-studio",
						"support_email": "hello@example.com", "support_phone": "",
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
					Schema(filament.NewSchema([]filament.Component{
						filament.NewTextInput("site_name").Required(true).MaxLength(80).LiveOnBlur().
							HelperText("The name your customers see.").
							AfterStateUpdated(func(ctx *filament.Context) error {
								oldName, _ := ctx.Old.(string)
								if ctx.Get("slug") == str.Slug(str.ASCII(oldName)) {
									ctx.Set("slug", str.Slug(str.ASCII(ctx.String("site_name"))))
								}

								return nil
							}),
						filament.NewTextInput("slug").Label("Site address").Required(true).
							Rules([]validation.Rule{
								rule.Regex(`^[a-z0-9]+(?:-[a-z0-9]+)*$`).Message("Use lowercase letters, numbers and single dashes."),
							}).
							Prefix("https://").Suffix(".example.com"),
						filament.NewTextInput("support_email").Email().Label("Support email").
							HelperText("Leave empty to use a support phone number."),
						filament.NewTextEntry("site_name").Label("Preview").Placeholder("Your site"),
						filament.NewTextEntry("contact_method").HiddenLabel(true).
							State(filament.When[any](filament.State("support_email").IsFilled(), "Customers can contact you by email.", nil)).
							Placeholder(filament.When(filament.State("support_phone").IsFilled(),
								"Customers can contact you by phone.", "Add a phone number so customers can reach you.",
							)),
						filament.NewTextInput("support_phone").Tel().Label("Support phone").Required(true).
							Visible(filament.State("support_email").IsBlank()),
					}).FromState(true)),
			}),
	})
}
