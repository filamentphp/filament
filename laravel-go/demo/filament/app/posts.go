package app

import (
	"fmt"
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func posts() *filament.Page {
	return filament.NewPage("posts").Title("Post editor").Content([]filament.Component{
		schemas.NewSection("Your post").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			user := models.CurrentUser(ctx)
			continuation := "post_editor." + strconv.FormatInt(user.ID, 10)
			persistence := filament.NewModelPersistence[models.Post]().
				Value("user_id", func(ctx *filament.Context) (any, error) { return models.CurrentUser(ctx).ID, nil }).
				AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
					post, err := ctx.Subject[models.Post]()
					if err != nil {
						return err
					}
					if operation == filament.PersistenceOperationCreate {
						return auth.Allow(models.CurrentUser(ctx) != nil)
					}

					return auth.Authorize(ctx, models.UpdatePost(post))
				}).
				AfterSave(func(ctx *filament.Context) error {
					post, err := ctx.Subject[models.Post]()
					if err != nil {
						return err
					}
					ctx.Request().Session().Put(continuation, post.ID)

					return nil
				})
			subject := filament.NewSubject[models.Post]()
			if selected := ctx.Request().Session().Get(continuation); selected != nil {
				subject.ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
					post, err := model.Query[models.Post]().Where("user_id", "=", models.CurrentUser(ctx).ID).Find(ctx, selected)
					if err != nil {
						return nil, err
					}

					return &post, nil
				})
			}

			return []filament.Component{
				forms.NewForm("post").Subject(subject).Persistence(persistence).
					SubmitActionLabel("Save post").
					Schema([]filament.Component{
						forms.NewTextInput("headline").Attribute("title").Required(true).MaxLength(255),
						forms.NewTextInput("body"),
						schemas.NewText("New post").Content(func(ctx *filament.Context) (string, error) {
							post, err := ctx.Subject[models.Post]()
							if err != nil || post == nil {
								return "No post has been created yet.", err
							}

							return fmt.Sprintf("Editing post %d", post.ID), nil
						}),
						forms.NewRepeater("notes").
							Relationship[models.Post, models.PostNote]("Notes").OrderColumn("position").
							Schema([]filament.Component{
								forms.NewTextInput("body").Label("Note").Required(true),
							}),
					}),
			}, nil
		}),
	})
}
