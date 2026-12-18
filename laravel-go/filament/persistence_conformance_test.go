package filament_test

import (
	"net/http"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

func manualEditConformancePage() *filament.Page {
	type Project struct {
		Headline string `json:"headline"`
		Summary  string `json:"summary"`
	}
	project := Project{Headline: "Original", Summary: "Initial"}

	return filament.NewPage("manual-edit").Content([]filament.Component{
		forms.NewForm("project").
			Subject(filament.NewSubject[Project]().ResolveUsing(func(*filament.Context) (*Project, error) {
				return new(project), nil
			})).
			SubjectKey("project:1").
			ProtectAgainstConflicts(true).
			FillUsing(func(ctx *filament.Context) (*Project, error) { return ctx.Subject[Project]() }).
			Schema([]filament.Component{forms.NewTextInput("headline"), forms.NewTextInput("summary")}).
			SubmitUsing(func(_ *filament.Context, input Project) error {
				project = input

				return nil
			}),
	})
}

func persistenceConformancePage() *filament.Page {
	mapping := func() *filament.ModelPersistence[persistedArticle] {
		return filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
				if ctx.Request().Header.Get("X-Persistence-Access") == "denied" {
					return web.Errorf(http.StatusForbidden, "Not authorized.")
				}

				return nil
			}).
			SaveUsing(func(ctx *filament.Context, input struct {
				Headline string `json:"headline"`
			},
			) (*persistedArticle, error) {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil {
					return nil, err
				}
				if record == nil {
					record = &persistedArticle{ID: 10, Title: input.Headline, Owner: "not for the browser"}

					return record, model.Create(ctx, record)
				}
				record.Title = input.Headline

				return record, model.Save(ctx, record)
			})
	}
	fields := func() []filament.Component {
		return []filament.Component{
			forms.NewTextInput("headline").Attribute("title").Required(true),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil || record == nil {
					return "new", err
				}

				return strconv.FormatInt(record.ID, 10), nil
			}),
		}
	}

	article := filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, 7)

		return &record, err
	})

	return filament.NewPage("persistence").Content([]filament.Component{
		forms.NewForm("create").Persistence(mapping()).Schema(fields()),
		forms.NewForm("edit").Subject(article).Persistence(mapping()).ProtectAgainstConflicts(true).Schema(fields()),
		forms.NewForm("details").Subject(article).Persistence(mapping()).ProtectAgainstConflicts(true).Schema([]filament.Component{
			forms.NewTextInput("mode").Submitted(false),
			forms.NewTextInput("confirmation").Required(true).Live(true).Submitted(false),
			schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") != "edit" {
					return nil, nil
				}

				return []filament.Component{forms.NewTextInput("headline").Attribute("title")}, nil
			}),
		}),
		forms.NewForm("direct").SubmitDirectly(true).Persistence(mapping()).Schema(fields()),
	})
}
