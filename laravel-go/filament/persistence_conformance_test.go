package filamentlaravel_test

import (
	"net/http"
	"strconv"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

func persistenceConformancePage() *filamentlaravel.Page {
	mapping := func() *filamentlaravel.Persistence[persistedArticle] {
		return filamentlaravel.NewPersistence[persistedArticle]().
			Attribute("headline", "title").
			AuthorizeUsing(func(ctx *filamentlaravel.Context, _ filamentlaravel.Operation) error {
				if ctx.Request().Header.Get("X-Persistence-Access") == "denied" {
					return web.Errorf(http.StatusForbidden, "Not authorized.")
				}

				return nil
			}).
			// Shared cases cover custom-write and binding protocol semantics;
			// persistence_test.go exercises real native database writes.
			Save(func(ctx *filamentlaravel.Context, input struct {
				Headline string `json:"headline"`
			}) (*persistedArticle, error) {
				record, err := ctx.Record[persistedArticle]()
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
	fields := func() []filamentlaravel.Component {
		return []filamentlaravel.Component{
			filamentlaravel.NewTextInput("headline").Required(true),
			filamentlaravel.NewText("").Content(func(ctx *filamentlaravel.Context) (string, error) {
				record, err := ctx.Record[persistedArticle]()
				if err != nil || record == nil {
					return "new", err
				}

				return strconv.FormatInt(record.ID, 10), nil
			}),
		}
	}

	return filamentlaravel.NewPage("persistence").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("create").Persistence(mapping()).Schema(fields()),
		filamentlaravel.NewForm("edit").Persistence(mapping().RecordUsing(func(*filamentlaravel.Context) (*persistedArticle, error) {
			return &persistedArticle{ID: 7, Title: "Original", Owner: "not for the browser"}, nil
		})).Schema(fields()),
	})
}
