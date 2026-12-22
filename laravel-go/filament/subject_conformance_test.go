package filament_test

import (
	"errors"
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

type subjectPost struct {
	ID     string  `json:"id"`
	Title  string  `json:"title"`
	Body   *string `json:"body"`
	Secret string  `json:"secret"`
}

type subjectUser struct {
	ID string
}

func (s subjectUser) AuthIdentifier() string {
	return s.ID
}

func (subjectUser) AuthPassword() string {
	return ""
}

func (subjectUser) AuthRememberToken() string {
	return ""
}

type subjectProbe struct {
	filament.ComponentBase[*subjectProbe]
}

func newSubjectProbe() *subjectProbe {
	probe := &subjectProbe{}
	probe.ComponentBase = filament.NewComponentBase(probe)

	return probe.Key("probe")
}

func (*subjectProbe) Node() filament.Node {
	return filament.Node{Type: "text", Props: map[string]any{
		"content": "Probe", "color": "gray", "size": nil, "weight": nil, "badge": false,
	}}
}

func (*subjectProbe) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"inspect": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) { return subjectDescription(ctx) }),
		"readonly": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return nil, ctx.ReplaceSubject(&subjectPost{ID: "read"})
		}),
		"wrong": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return ctx.Subject[subjectUser]() }),
		"replace": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			if err := ctx.ReplaceSubject(&subjectPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}

			return subjectDescription(ctx)
		}),
		"switch": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("headline", "second")
			return nil, nil
		}),
		"change": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			ctx.Set("headline", "changed")
			if err := ctx.ReplaceSubject(&subjectPost{ID: "written", Title: "From a method"}); err != nil {
				return "", err
			}

			return subjectDescription(ctx)
		}),
		"overflow": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("rows", []any{"a", "b"})
			return nil, ctx.ReplaceSubject(&subjectPost{ID: "rejected", Title: "Too many items"})
		}),
	}
}

func subjectDescription(ctx *filament.Context) (string, error) {
	if ctx.SubjectType() == nil {
		return "data-only", nil
	}
	post, err := ctx.Subject[subjectPost]()
	if err != nil {
		return "", err
	}
	if post == nil {
		return "type-only", nil
	}

	return post.ID + ":" + post.Title, nil
}

func subjectSnapshot() *schemas.Text {
	return schemas.NewText(subjectDescription)
}

func subjectConformancePage() *filament.Page {
	existing := filament.NewSubject[subjectPost]().ResolveUsing(func(ctx *filament.Context) (*subjectPost, error) {
		switch ctx.Request().Header.Get("X-Subject-Access") {
		case "denied":
			return nil, web.Errorf(http.StatusForbidden, "Not authorized.")
		case "missing":
			return nil, web.Errorf(http.StatusNotFound, "Not found.")
		}

		return &subjectPost{ID: "0", Title: "Original", Secret: "not for the browser"}, nil
	})
	dependent := filament.NewSubject[subjectPost]().ResolveUsing(func(ctx *filament.Context) (*subjectPost, error) {
		parent, err := ctx.Subject[subjectPost]()
		if err != nil {
			return nil, err
		}

		return &subjectPost{ID: "child-" + parent.ID, Title: parent.Title}, nil
	})

	form := forms.NewForm("bound").Subject(existing).
		FillUsing(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Subject[subjectPost]()
			if err != nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title, "body": post.Body, "locked": "server", "members": []any{map[string]any{}, map[string]any{}}}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("headline").Required(func(ctx *filament.Context) (bool, error) {
				post, err := ctx.Subject[subjectPost]()

				return post != nil, err
			}).Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				label, err := subjectDescription(ctx)
				ctx.Set("seen", label)

				return err
			}),
			forms.NewTextInput("body").Default("fallback"),
			forms.NewTextInput("missing").Default(subjectDescription),
			forms.NewTextInput("locked").Disabled(true),
			forms.NewTextInput("seen"),
			subjectSnapshot(),
			schemas.NewSection("Inherited").StatePath("meta").Schema([]filament.Component{subjectSnapshot()}),
			schemas.NewSection("New child").Subject(filament.NewSubject[subjectPost]()).Schema([]filament.Component{subjectSnapshot()}),
			schemas.NewSection("Data").WithoutSubject().Schema([]filament.Component{subjectSnapshot()}),
			schemas.NewSection("Child").Subject(dependent).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				label, err := subjectDescription(ctx)

				return []filament.Component{schemas.NewText(label)}, err
			}),
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name").Default(subjectDescription)}),
			forms.NewForm("independent").Schema([]filament.Component{subjectSnapshot()}),
		}).
		SubmitUsing(func(ctx *filament.Context, input map[string]any) error {
			post, err := ctx.Subject[subjectPost]()
			if err != nil {
				return err
			}
			headline, _ := input["headline"].(string)
			if err := ctx.ReplaceSubject(&subjectPost{ID: post.ID, Title: headline}); err != nil {
				return err
			}
			if headline == "fail" {
				var invalid validation.Errors
				invalid.Add("headline", "Try another headline.")

				return &web.InputError{Fields: invalid}
			}
			if _, leaked := input["locked"]; leaked {
				return errors.New("locked field reached submission")
			}

			return nil
		})

	create := forms.NewForm("create").Subject(filament.NewSubject[subjectPost]()).
		FillUsing(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Subject[subjectPost]()
			if err != nil || post == nil {
				return nil, err
			}

			return map[string]any{"headline": post.Title}, nil
		}).
		Schema([]filament.Component{forms.NewTextInput("headline"), subjectSnapshot()}).
		SubmitUsing(func(ctx *filament.Context, input struct {
			Headline *string `json:"headline"`
		},
		) error {
			return ctx.ReplaceSubject(&subjectPost{ID: "created", Title: *input.Headline})
		})

	selected := filament.NewSubject[subjectPost]().ResolveUsing(func(ctx *filament.Context) (*subjectPost, error) {
		return &subjectPost{ID: ctx.String("headline"), Title: "Selected"}, nil
	})
	methods := forms.NewForm("methods").Subject(existing).Schema([]filament.Component{
		forms.NewTextInput("headline"), newSubjectProbe(), schemas.NewText(func(ctx *filament.Context) (string, error) {
			label, err := subjectDescription(ctx)
			return label + "|" + ctx.String("headline"), err
		}),
		forms.NewSelect("lookup").Searchable(true).Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
			if search == nil {
				return nil, nil
			}

			label, err := subjectDescription(ctx)

			return []forms.SelectOption{{Value: "0", Label: label}}, err
		}).GetOptionLabelsUsing(func(ctx *filament.Context, _ []string) ([]forms.SelectOption, error) {
			label, err := subjectDescription(ctx)
			return []forms.SelectOption{{Value: "0", Label: label}}, err
		}).DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
			expected, err := subjectDescription(ctx)
			return value != "0" || label != expected, err
		}),
		schemas.NewSection("Selected").Key("selected").Subject(selected).Schema([]filament.Component{subjectSnapshot()}),
	})

	return filament.NewPage("subjects").Content([]filament.Component{
		form, create, forms.NewForm("data").Schema([]filament.Component{subjectSnapshot()}), methods,
		forms.NewForm("nested").MaxItemsForProcessing(1).Schema([]filament.Component{
			forms.NewTextInput("headline"),
			schemas.NewSection("Parent").Key("parent").Subject(existing).Schema([]filament.Component{
				schemas.NewSection("Nested").Key("scope").Subject(existing).Schema([]filament.Component{newSubjectProbe(), subjectSnapshot()}),
			}),
			forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
		}),
		subjectRoles(),
		newSubjectProbe().Subject(filament.NewSubject[subjectPost]()),
	})
}

func subjectRoles() *forms.Form {
	shared := filament.NewSubject[subjectPost]()

	return forms.NewForm("roles").Schema([]filament.Component{
		forms.NewTextInput("headline"),
		schemas.NewSection("Dynamic").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return []filament.Component{
				schemas.NewSection("Role").Key(ctx.String("headline")).Schema([]filament.Component{
					schemas.NewSection("Scope").Key("scope").Subject(shared).Schema([]filament.Component{newSubjectProbe(), subjectSnapshot()}),
				}),
			}, nil
		}),
	})
}
