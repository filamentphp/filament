package pages

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

func Discussions() *filament.Page {
	participate := func(_ *filament.Context, participant *models.User) error {
		return auth.Allow(participant.IsAdmin)
	}
	search := func(ctx *filament.Context, participant *models.User, search string) ([]models.User, error) {
		query, err := ctx.NewQuery[models.User]()
		if err != nil {
			return nil, err
		}

		return query.WhereEq("is_admin", true).Where("id", "!=", participant.ID).
			WhereLike("name", "%"+search+"%", false).OrderBy("name").Limit(20).Get(ctx)
	}
	template := filament.NewSubject[models.ProjectTemplate]().ResolveUsing(func(ctx *filament.Context) (*models.ProjectTemplate, error) {
		query, err := ctx.NewQuery[models.ProjectTemplate]()
		if err != nil {
			return nil, err
		}
		record, err := query.WhereEq("name", "Product launch").First(ctx)

		return &record, err
	})

	return filament.NewPage("discussions").Content([]filament.Component{
		schemas.NewSection("Project planning").
			Description("Discuss priorities across all projects.").
			Schema([]filament.Component{
				schemas.NewTimeline().Key("planning").Sources([]filament.TimelineSource{
					collaboration.ForPage[models.User]().AuthorizeUsing(participate).MentionableUsersUsing(search),
				}),
			}),
		schemas.NewSection(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[models.ProjectTemplate]()
			if err != nil || record == nil {
				return "", err
			}

			return record.Name, nil
		}).Subject(template).
			Description("Discuss this project template alongside its activity.").
			Schema([]filament.Component{
				schemas.NewTimeline().Key("template").Sources([]filament.TimelineSource{
					collaboration.ForRecord[models.User]().AuthorizeUsing(participate).MentionableUsersUsing(search),
					TemplateActivity{},
				}),
			}),
	})
}
