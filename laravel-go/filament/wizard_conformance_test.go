package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func wizardConformancePage() *filament.Page {
	return filament.NewPage("wizard").RegisterNavigation(false).Content(filament.NewSchema(
		forms.NewForm("editor").Schema(filament.NewSchema(
			schemas.NewWizard([]*schemas.Step{
				schemas.NewStep("Project").Key("project").Description("Name your project").Icon("folder").CompletedIcon("check").Columns(2).
					Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						fields := []filament.Component{forms.NewTextInput("name").Required(true)}
						if ctx.Get("mode") == "7" {
							fields = append(fields, forms.NewTextInput("code").Required(true), forms.NewTextInput("region").Required(true).Default("West"))
						}

						return fields, nil
					}).
					BeforeValidation(func(ctx *filament.Context) error {
						switch ctx.Get("mode") {
						case "paused":
							return filament.ErrHalt
						case "verify":
							ctx.Set("mode", 7)
						}

						return nil
					}).AfterValidation(func(ctx *filament.Context) error {
					if ctx.Get("name") == "Reserved" {
						return filament.ErrHalt
					}
					ctx.Set("mode", "checked")

					return nil
				}),
				schemas.NewStep("Access").Key("access").Schema(filament.NewSchema(forms.NewTextInput("owner").Required(true)).LazyLoaded(true)),
			}).Key("setup").StartOnStep(2).PersistStepInQueryStringKey("stage").
				Skippable(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "draft", nil }).
				NextAction(func(action *actions.Action) *actions.Action { return action.Label("Continue") }),
			forms.NewTextInput("mode").Required(true),
		)),
		actions.NewAction("invite").Steps([]*schemas.Step{
			schemas.NewStep("Contact").Key("contact").Schema(filament.NewSchema(forms.NewTextInput("email").Required(true))),
			schemas.NewStep("Access").Key("access").Schema(filament.NewSchema(forms.NewTextInput("role").Required(true))),
		}).Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (string, error) { return "Invited", nil })),
	))
}
