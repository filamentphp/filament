package filament_test

import (
	"fmt"
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

type bindingPost struct {
	ID     string  `json:"id"`
	Title  string  `json:"title"`
	Body   *string `json:"body"`
	Secret string  `json:"secret"`
}

type bindingUser struct {
	ID string
}

type bindingProbe struct {
	filament.ComponentBase[*bindingProbe]
}

func newBindingProbe() *bindingProbe {
	probe := &bindingProbe{}
	probe.ComponentBase = filament.NewComponentBase(probe)
	return probe.Key("probe")
}

func (*bindingProbe) Node() filament.Node {
	return filament.Node{Type: "text", Props: map[string]any{"content": "Probe"}}
}

func (*bindingProbe) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"inspect": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) { return bindingDescription(ctx) }),
		"readonly": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return nil, ctx.Rebind(&bindingPost{ID: "read"})
		}),
		"wrong": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return ctx.Record[bindingUser]() }),
		"replace": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			if err := ctx.Rebind(&bindingPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}
			return bindingDescription(ctx)
		}),
		"switch": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("headline", "second")
			return nil, nil
		}),
		"change": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			ctx.Set("headline", "changed")
			if err := ctx.Rebind(&bindingPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}
			return bindingDescription(ctx)
		}),
		"overflow": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("rows", []any{"a", "b"})
			return nil, ctx.Rebind(&bindingPost{ID: "rejected", Title: "Too many items"})
		}),
	}
}

func bindingDescription(ctx *filament.Context) (string, error) {
	if ctx.Model() == nil {
		return "data-only", nil
	}
	post, err := ctx.Record[bindingPost]()
	if err != nil {
		return "", err
	}
	if post == nil {
		return "model-only", nil
	}

	return post.ID + ":" + post.Title, nil
}

func bindingSnapshot() *filament.Text {
	return filament.NewText("").Content(bindingDescription)
}

func bindingConformancePage() *filament.Page {
	existing := filament.NewBinding[bindingPost]().RecordUsing(func(ctx *filament.Context) (*bindingPost, error) {
		switch ctx.Request().Header.Get("X-Binding-Access") {
		case "denied":
			return nil, web.Errorf(http.StatusForbidden, "Not authorized.")
		case "missing":
			return nil, web.Errorf(http.StatusNotFound, "Not found.")
		}

		return &bindingPost{ID: "0", Title: "Original", Secret: "not for the browser"}, nil
	})
	dependent := filament.NewBinding[bindingPost]().RecordUsing(func(ctx *filament.Context) (*bindingPost, error) {
		parent, err := ctx.Record[bindingPost]()
		if err != nil {
			return nil, err
		}

		return &bindingPost{ID: "child-" + parent.ID, Title: parent.Title}, nil
	})

	form := filament.NewForm("bound").Binding(existing).
		FillUsing(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Record[bindingPost]()
			if err != nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title, "body": post.Body, "locked": "server", "members": []any{map[string]any{}, map[string]any{}}}, nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("headline").Required(func(ctx *filament.Context) (bool, error) {
				post, err := ctx.Record[bindingPost]()

				return post != nil, err
			}).Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				label, err := bindingDescription(ctx)
				ctx.Set("seen", label)

				return err
			}),
			filament.NewTextInput("body").Default("fallback"),
			filament.NewTextInput("missing").Default(bindingDescription),
			filament.NewTextInput("locked").Disabled(true),
			filament.NewTextInput("seen"),
			bindingSnapshot(),
			filament.NewSection("Inherited").StatePath("meta").Schema([]filament.Component{bindingSnapshot()}),
			filament.NewSection("New child").Binding(filament.NewBinding[bindingPost]()).Schema([]filament.Component{bindingSnapshot()}),
			filament.NewSection("Data").Binding(nil).Schema([]filament.Component{bindingSnapshot()}),
			filament.NewSection("Child").Binding(dependent).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				label, err := bindingDescription(ctx)

				return []filament.Component{filament.NewText(label)}, err
			}),
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name").Default(bindingDescription)}),
			filament.NewForm("independent").Schema([]filament.Component{bindingSnapshot()}),
		}).
		SubmitUsing(func(ctx *filament.Context, input map[string]any) error {
			post, err := ctx.Record[bindingPost]()
			if err != nil {
				return err
			}
			headline, _ := input["headline"].(string)
			if err := ctx.Rebind(&bindingPost{ID: post.ID, Title: headline}); err != nil {
				return err
			}
			if headline == "fail" {
				var invalid validation.Errors
				invalid.Add("headline", "Try another headline.")
				return &web.InputError{Fields: invalid}
			}
			if _, leaked := input["locked"]; leaked {
				return fmt.Errorf("locked field reached submission")
			}

			return nil
		})

	create := filament.NewForm("create").Binding(filament.NewBinding[bindingPost]()).
		FillUsing(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Record[bindingPost]()
			if err != nil || post == nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title}, nil
		}).
		Schema([]filament.Component{filament.NewTextInput("headline"), bindingSnapshot()}).
		SubmitUsing(func(ctx *filament.Context, input struct {
			Headline *string `json:"headline"`
		}) error {
			return ctx.Rebind(&bindingPost{ID: "created", Title: *input.Headline})
		})

	selected := filament.NewBinding[bindingPost]().RecordUsing(func(ctx *filament.Context) (*bindingPost, error) {
		return &bindingPost{ID: ctx.String("headline"), Title: "Selected"}, nil
	})
	methods := filament.NewForm("methods").Binding(existing).Schema([]filament.Component{
		filament.NewTextInput("headline"), newBindingProbe(), filament.NewText("").Content(func(ctx *filament.Context) (string, error) {
			label, err := bindingDescription(ctx)
			return label + "|" + ctx.String("headline"), err
		}),
		filament.NewSelect("lookup").SearchOptionsUsing(func(ctx *filament.Context, _ string) ([]filament.SelectOption, error) {
			label, err := bindingDescription(ctx)
			return []filament.SelectOption{{Value: "0", Label: label}}, err
		}).ResolveOptionsUsing(func(ctx *filament.Context, _ []string) ([]filament.SelectOption, error) {
			label, err := bindingDescription(ctx)
			return []filament.SelectOption{{Value: "0", Label: label}}, err
		}).DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
			expected, err := bindingDescription(ctx)
			return value != "0" || label != expected, err
		}),
		filament.NewSection("Selected").Key("selected").Binding(selected).Schema([]filament.Component{bindingSnapshot()}),
	})
	return filament.NewPage("bindings").Schema([]filament.Component{
		form, create, filament.NewForm("data").Schema([]filament.Component{bindingSnapshot()}), methods,
		filament.NewForm("nested").MaxItems(1).Schema([]filament.Component{
			filament.NewTextInput("headline"),
			filament.NewSection("Parent").Key("parent").Binding(existing).Schema([]filament.Component{
				filament.NewSection("Nested").Key("scope").Binding(existing).Schema([]filament.Component{newBindingProbe(), bindingSnapshot()}),
			}),
			filament.NewRepeater("rows").Schema([]filament.Component{filament.NewTextInput("name")}),
		}),
		bindingRoles(),
		newBindingProbe().Binding(filament.NewBinding[bindingPost]()),
	})
}

func bindingRoles() *filament.Form {
	shared := filament.NewBinding[bindingPost]()
	return filament.NewForm("roles").Schema([]filament.Component{
		filament.NewTextInput("headline"),
		filament.NewSection("Dynamic").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{
				filament.NewSection("Role").Key(ctx.String("headline")).Schema([]filament.Component{
					filament.NewSection("Scope").Key("scope").Binding(shared).Schema([]filament.Component{newBindingProbe(), bindingSnapshot()}),
				}),
			}, nil
		}),
	})
}
