package filamentlaravel_test

import (
	"fmt"
	"net/http"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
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
	filamentlaravel.ComponentBase[*bindingProbe]
}

func newBindingProbe() *bindingProbe {
	probe := &bindingProbe{}
	probe.ComponentBase = filamentlaravel.NewComponentBase(probe)
	return probe.Key("probe")
}

func (*bindingProbe) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "text", Props: map[string]any{"content": "Probe"}}
}

func (*bindingProbe) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"inspect": filamentlaravel.NewMethod(func(ctx *filamentlaravel.Context, _ struct{}) (string, error) { return bindingDescription(ctx) }),
		"readonly": filamentlaravel.NewMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			return nil, ctx.Rebind(&bindingPost{ID: "read"})
		}),
		"wrong": filamentlaravel.NewMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) { return ctx.Record[bindingUser]() }),
		"replace": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (string, error) {
			if err := ctx.Rebind(&bindingPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}
			return bindingDescription(ctx)
		}),
		"switch": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			ctx.Set("headline", "second")
			return nil, nil
		}),
		"change": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (string, error) {
			ctx.Set("headline", "changed")
			if err := ctx.Rebind(&bindingPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}
			return bindingDescription(ctx)
		}),
		"overflow": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			ctx.Set("rows", []any{"a", "b"})
			return nil, ctx.Rebind(&bindingPost{ID: "rejected", Title: "Too many items"})
		}),
	}
}

func bindingDescription(ctx *filamentlaravel.Context) (string, error) {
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

func bindingSnapshot() *filamentlaravel.Text {
	return filamentlaravel.NewText("").Content(bindingDescription)
}

func bindingConformancePage() *filamentlaravel.Page {
	existing := filamentlaravel.NewBinding[bindingPost]().RecordUsing(func(ctx *filamentlaravel.Context) (*bindingPost, error) {
		switch ctx.Request().Header.Get("X-Binding-Access") {
		case "denied":
			return nil, web.Errorf(http.StatusForbidden, "Not authorized.")
		case "missing":
			return nil, web.Errorf(http.StatusNotFound, "Not found.")
		}

		return &bindingPost{ID: "0", Title: "Original", Secret: "not for the browser"}, nil
	})
	dependent := filamentlaravel.NewBinding[bindingPost]().RecordUsing(func(ctx *filamentlaravel.Context) (*bindingPost, error) {
		parent, err := ctx.Record[bindingPost]()
		if err != nil {
			return nil, err
		}

		return &bindingPost{ID: "child-" + parent.ID, Title: parent.Title}, nil
	})

	form := filamentlaravel.NewForm("bound").Binding(existing).
		FillUsing(func(ctx *filamentlaravel.Context) (any, error) {
			post, err := ctx.Record[bindingPost]()
			if err != nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title, "body": post.Body, "locked": "server", "members": []any{map[string]any{}, map[string]any{}}}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("headline").Required(func(ctx *filamentlaravel.Context) (bool, error) {
				post, err := ctx.Record[bindingPost]()

				return post != nil, err
			}).Live(true).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				label, err := bindingDescription(ctx)
				ctx.Set("seen", label)

				return err
			}),
			filamentlaravel.NewTextInput("body").Default("fallback"),
			filamentlaravel.NewTextInput("missing").Default(bindingDescription),
			filamentlaravel.NewTextInput("locked").Disabled(true),
			filamentlaravel.NewTextInput("seen"),
			bindingSnapshot(),
			filamentlaravel.NewSection("Inherited").StatePath("meta").Schema([]filamentlaravel.Component{bindingSnapshot()}),
			filamentlaravel.NewSection("New child").Binding(filamentlaravel.NewBinding[bindingPost]()).Schema([]filamentlaravel.Component{bindingSnapshot()}),
			filamentlaravel.NewSection("Data").Binding(nil).Schema([]filamentlaravel.Component{bindingSnapshot()}),
			filamentlaravel.NewSection("Child").Binding(dependent).Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				label, err := bindingDescription(ctx)

				return []filamentlaravel.Component{filamentlaravel.NewText(label)}, err
			}),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Default(bindingDescription)}),
			filamentlaravel.NewForm("independent").Schema([]filamentlaravel.Component{bindingSnapshot()}),
		}).
		SubmitUsing(func(ctx *filamentlaravel.Context, input map[string]any) error {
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

	create := filamentlaravel.NewForm("create").Binding(filamentlaravel.NewBinding[bindingPost]()).
		FillUsing(func(ctx *filamentlaravel.Context) (any, error) {
			post, err := ctx.Record[bindingPost]()
			if err != nil || post == nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title}, nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("headline"), bindingSnapshot()}).
		SubmitUsing(func(ctx *filamentlaravel.Context, input struct {
			Headline *string `json:"headline"`
		}) error {
			return ctx.Rebind(&bindingPost{ID: "created", Title: *input.Headline})
		})

	selected := filamentlaravel.NewBinding[bindingPost]().RecordUsing(func(ctx *filamentlaravel.Context) (*bindingPost, error) {
		return &bindingPost{ID: ctx.String("headline"), Title: "Selected"}, nil
	})
	methods := filamentlaravel.NewForm("methods").Binding(existing).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("headline"), newBindingProbe(), filamentlaravel.NewText("").Content(func(ctx *filamentlaravel.Context) (string, error) {
			label, err := bindingDescription(ctx)
			return label + "|" + ctx.String("headline"), err
		}),
		filamentlaravel.NewSelect("lookup").SearchUsing(func(ctx *filamentlaravel.Context, _ string) ([]filamentlaravel.SelectOption, error) {
			label, err := bindingDescription(ctx)
			return []filamentlaravel.SelectOption{{Value: "0", Label: label}}, err
		}).OptionLabelUsing(func(ctx *filamentlaravel.Context, value string) (string, bool, error) {
			label, err := bindingDescription(ctx)
			return label, value == "0", err
		}),
		filamentlaravel.NewSection("Selected").Key("selected").Binding(selected).Schema([]filamentlaravel.Component{bindingSnapshot()}),
	})
	return filamentlaravel.NewPage("bindings").Schema([]filamentlaravel.Component{
		form, create, filamentlaravel.NewForm("data").Schema([]filamentlaravel.Component{bindingSnapshot()}), methods,
		filamentlaravel.NewForm("nested").MaxItems(1).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("headline"),
			filamentlaravel.NewSection("Parent").Key("parent").Binding(existing).Schema([]filamentlaravel.Component{
				filamentlaravel.NewSection("Nested").Key("scope").Binding(existing).Schema([]filamentlaravel.Component{newBindingProbe(), bindingSnapshot()}),
			}),
			filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		}),
		bindingRoles(),
		newBindingProbe().Binding(filamentlaravel.NewBinding[bindingPost]()),
	})
}

func bindingRoles() *filamentlaravel.Form {
	shared := filamentlaravel.NewBinding[bindingPost]()
	return filamentlaravel.NewForm("roles").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("headline"),
		filamentlaravel.NewSection("Dynamic").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			return []filamentlaravel.Component{
				filamentlaravel.NewSection("Role").Key(ctx.String("headline")).Schema([]filamentlaravel.Component{
					filamentlaravel.NewSection("Scope").Key("scope").Binding(shared).Schema([]filamentlaravel.Component{newBindingProbe(), bindingSnapshot()}),
				}),
			}, nil
		}),
	})
}
