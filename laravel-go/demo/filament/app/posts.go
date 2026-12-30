package app

import (
	"fmt"
	"net/url"
	"path"
	"regexp"
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/model"

	"app/models"
)

var postImageID = regexp.MustCompile(`^[A-Z2-7]{26,}\.(jpg|png)$`)

func posts() *filament.Page {
	return filament.NewPage("posts").Title("Post editor").Content([]filament.Component{
		schemas.NewSection("Your post").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			userID := strconv.FormatInt(models.CurrentUser(ctx).ID, 10)
			continuation := "post_editor." + userID
			directory := "post-images/" + userID
			content := forms.NewRichContent().CustomTextColors(true).
				CustomBlocks([]forms.RichContentCustomBlock{forms.NewCustomBlock(QuoteBlock{}).Group("Editorial")}).
				MergeTags([]forms.MergeTagValue{
					forms.NewMergeTagValue("author", func() string { return models.CurrentUser(ctx).Name }),
					forms.NewMergeTagValue("year", func() string { return date.Now(ctx).Format("2006") }),
				}).
				MergeTagLabels([]forms.MergeTag{{ID: "author", Label: "Author name"}, {ID: "year", Label: "Current year"}}).
				Mentions([]*forms.MentionProvider{
					forms.NewMentionProvider("@").Items([]forms.MentionItem{
						{ID: "ada", Label: "Ada Brooks"}, {ID: "lin", Label: "Lin Chen"}, {ID: "sam", Label: "Sam Rivera"},
					}),
				}).
				Upload(filament.NewUpload("post-images").
					Disk("local").Directory(directory).MaxSize(2048).
					ResolveExistingUsing(func(_ *filament.Context, reference string) (string, error) {
						if !postImageID.MatchString(reference) {
							return "", nil
						}

						return directory + "/" + reference, nil
					}).
					PreviewURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
						link, err := file.Disk.TemporaryURL(ctx, file.Path, 5*time.Minute)
						if err != nil {
							return "", err
						}
						preview, err := url.Parse(link)
						if err != nil {
							return "", err
						}

						return preview.RequestURI(), nil
					}))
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
						forms.NewRichEditor("body").
							RichContent(content).
							SaveUploadedFileAttachmentUsing(func(ctx *filament.Context, reference string) (string, error) {
								stored, err := ctx.CurrentUpload().Store(reference)
								if err != nil {
									return "", err
								}

								return path.Base(stored), nil
							}).
							ResizableImages(true).
							SearchableCustomBlocks(true).
							Placeholder("Write your post…").
							StickyToolbar(true).
							ToolbarButtons(forms.ToolbarButtons{
								forms.NewToolbarButtonGroup("Paragraph style").Buttons([]string{"paragraph", "h2", "h3", "h4"}).TextualButtons(true),
								forms.Buttons("bold", "italic", "underline", "textColor", "link"),
								forms.Buttons("alignStart", "alignCenter", "alignEnd"),
								forms.Buttons("blockquote", "bulletList", "orderedList"),
								forms.Buttons("details", "grid", "table", "attachFiles", "customBlocks", "mergeTags"),
								forms.Buttons("undo", "redo"),
							}),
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
						infolists.NewTextEntry("savedBody").Label("Saved post").
							State(func(ctx *filament.Context) (any, error) {
								post, err := ctx.Subject[models.Post]()
								if err != nil || post == nil {
									return nil, err
								}

								return post.Body, nil
							}).RichContent(content),
					}),
			}, nil
		}),
	})
}
