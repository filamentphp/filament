package pages

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"app/models"
)

func Projects() *filament.Page {
	return filament.NewPage("projects").Title("Projects").Content([]filament.Component{
		schemas.NewSection("Your project").
			Description("Create a project and its tasks. Changes are saved to the database for this browser session.").
			Schema(projectForm),
	})
}

func projectForm(ctx *filament.Context) ([]filament.Component, error) {
	session := ctx.Request().Session()
	owner, ok := session.Get("project-owner").(string)
	if !ok {
		owner = str.Random(40)
		session.Put("project-owner", owner)
	}
	persistence := filament.NewModelPersistence[models.Project]().
		Value("owner", owner).
		AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return err
			}

			return auth.Allow(project == nil || project.Owner == owner)
		}).
		AfterSave(func(ctx *filament.Context) error {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return err
			}
			ctx.Request().Session().Put("project-id", project.ID)

			return nil
		})
	subject := filament.NewSubject[models.Project]()
	if selected := session.Get("project-id"); selected != nil {
		subject.ResolveUsing(func(ctx *filament.Context) (*models.Project, error) {
			project, err := model.Query[models.Project]().Where("owner", "=", owner).Find(ctx, selected)
			if err != nil {
				return nil, err
			}

			return &project, nil
		})
	}

	return []filament.Component{
		forms.NewForm("project").Subject(subject).Persistence(persistence).SubmitActionLabel("Save project").Schema([]filament.Component{
			forms.NewTextInput("name").Label("Project name").Required(true).MaxLength(100),
			forms.NewRepeater("tasks").
				Relationship[models.Project, models.Task]("Tasks").OrderColumn("position").
				Table([]schemas.TableColumn{schemas.NewTableColumn("Task name").MarkAsRequired(true)}).
				Compact(true).
				Cloneable(true).
				ReorderableWithButtons(true).
				AddActionLabel("Add task").MaxItemsForProcessing(20).
				Schema([]filament.Component{forms.NewTextInput("name").Label("Task name").Required(true).MaxLength(100)}),
			projectBrief(),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				project, err := ctx.Subject[models.Project]()
				if err != nil || project == nil {
					return "No project saved yet.", err
				}

				return fmt.Sprintf("Editing project %d", project.ID), nil
			}),
		}),
	}, nil
}

func projectBrief() *schemas.Section {
	persistence := filament.NewModelPersistence[models.ProjectBrief]().
		AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
			brief, err := ctx.Subject[models.ProjectBrief]()
			if err != nil {
				return err
			}

			return auth.Allow(operation != filament.PersistenceOperationDelete || brief == nil || !brief.IsLocked)
		})

	return schemas.NewSection("Project brief").
		Description("Optional. Clear the summary and save to remove the brief.").
		StatePath("brief").Relationship[models.Project, models.ProjectBrief]("Brief").RelationshipPersistence(persistence).
		RelationshipCondition(filament.State("brief.summary").IsFilled()).
		Schema([]filament.Component{
			forms.NewTextInput("summary").Label("Brief summary").MaxLength(255),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				brief, err := ctx.Subject[models.ProjectBrief]()
				if err != nil {
					return "", err
				}
				if brief != nil && brief.IsLocked {
					return "This brief is locked against deletion.", nil
				}

				return "Only your project can load or change this brief.", nil
			}),
		})
}
