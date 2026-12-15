package filament_test

import (
	"net/http"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/web"
)

func persistenceConformancePage() *filament.Page {
	mapping := func() *filament.ModelPersistence[persistedArticle] {
		return filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
				if ctx.Request().Header.Get("X-Persistence-Access") == "denied" {
					return web.Errorf(http.StatusForbidden, "Not authorized.")
				}

				return nil
			}).
			// Shared cases cover custom-write and subject protocol semantics;
			// persistence_test.go exercises real native database writes.
			SaveUsing(func(ctx *filament.Context, input struct {
				Headline string `json:"headline"`
			},
			) (*persistedArticle, error) {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil {
					return nil, err
				}
				id := int64(10)
				if record != nil {
					id = record.ID
				}

				return &persistedArticle{ID: id, Title: input.Headline, Owner: "not for the browser"}, nil
			})
	}
	fields := func() []filament.Component {
		return []filament.Component{
			forms.NewTextInput("headline").Attribute("title").Required(true),
			schemas.NewText("").Content(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil || record == nil {
					return "new", err
				}

				return strconv.FormatInt(record.ID, 10), nil
			}),
		}
	}

	return filament.NewPage("persistence").Content([]filament.Component{
		forms.NewForm("create").Persistence(mapping()).Schema(fields()),
		forms.NewForm("edit").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
			return &persistedArticle{ID: 7, Title: "Original", Owner: "not for the browser"}, nil
		})).Persistence(mapping()).Schema(fields()),
	})
}
