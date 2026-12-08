package app

import (
	"fmt"
	"strconv"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func posts() *filamentlaravel.Page {
	return filamentlaravel.NewPage("posts").Title("Post editor").Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Your post").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			user := models.CurrentUser(ctx)
			continuation := "post_editor." + strconv.FormatInt(user.ID, 10)
			persistence := filamentlaravel.NewPersistence[models.Post]().
				Attribute("headline", "title").
				Attribute("body", "body").
				Value("user_id", func(ctx *filamentlaravel.Context) (any, error) { return models.CurrentUser(ctx).ID, nil }).
				HasMany("notes", "notes", filamentlaravel.NewPersistence[models.PostNote]().
					Attribute("body", "body").
					AuthorizeUsing(func(ctx *filamentlaravel.Context, _ filamentlaravel.Operation) error {
						post, err := ctx.ParentRecord[models.Post]()
						if err != nil {
							return err
						}
						return auth.Authorize(ctx, models.UpdatePost(post))
					})).
				AuthorizeUsing(func(ctx *filamentlaravel.Context, operation filamentlaravel.Operation) error {
					post, err := ctx.Record[models.Post]()
					if err != nil {
						return err
					}
					if operation == filamentlaravel.OperationCreate {
						return auth.Allow(models.CurrentUser(ctx) != nil)
					}

					return auth.Authorize(ctx, models.UpdatePost(post))
				}).
				AfterSave(func(ctx *filamentlaravel.Context) error {
					post, err := ctx.Record[models.Post]()
					if err != nil {
						return err
					}
					ctx.Request().Session().Put(continuation, post.ID)

					return nil
				})
			if selected := ctx.Request().Session().Get(continuation); selected != nil {
				persistence.RecordUsing(func(ctx *filamentlaravel.Context) (*models.Post, error) {
					post, err := model.Query[models.Post]().Where("user_id", "=", models.CurrentUser(ctx).ID).Find(ctx, selected)
					if err != nil {
						return nil, err
					}
					return &post, nil
				})
			}

			return []filamentlaravel.Component{
				filamentlaravel.NewForm("post").Persistence(persistence).
					SubmitLabel("Save post").
					Schema([]filamentlaravel.Component{
						filamentlaravel.NewTextInput("headline").Required(true).MaxLength(255),
						filamentlaravel.NewTextInput("body"),
						filamentlaravel.NewText("New post").Content(func(ctx *filamentlaravel.Context) (string, error) {
							post, err := ctx.Record[models.Post]()
							if err != nil || post == nil {
								return "No post has been created yet.", err
							}

							return fmt.Sprintf("Editing post %d", post.ID), nil
						}),
						filamentlaravel.NewRepeater("notes").RecordIdentity(true).Schema([]filamentlaravel.Component{
							filamentlaravel.NewTextInput("body").Label("Note").Required(true),
						}),
					}),
			}, nil
		}),
	})
}
