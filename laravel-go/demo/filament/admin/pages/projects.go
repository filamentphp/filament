package pages

import (
	"fmt"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"app/models"
)

func Projects(shared int, projectResource *filament.Resource[models.Project]) []filament.Component {
	var content []filament.Component
	if shared > 0 {
		content = append(content, schemas.NewSection("Shared project").Key("summary").
			Subject(filament.NewSubject[models.Project]().ResolveUsing(func(ctx *filament.Context) (*models.Project, error) {
				project, err := model.Query[models.Project]().WhereNull("organization_id").Find(db.Writer(ctx), shared)
				if db.IsNotFound(err) {
					// A missing summary must not block the session's own project form.
					return &models.Project{}, nil
				}

				return &project, err
			})).
			Visible(func(ctx *filament.Context) (bool, error) {
				project, err := ctx.Subject[models.Project]()

				return project != nil && project.ID != 0, err
			}).
			Realtime(true).
			Schema([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) {
				project, err := ctx.Subject[models.Project]()
				if err != nil {
					return "", err
				}

				return project.Name, nil
			})}))
	}

	return append(content, schemas.NewSection("Your project").
		Description("Create a project and its tasks. Changes are saved to the database for this browser session.").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return projectForm(ctx, shared, projectResource)
		}))
}

func projectForm(ctx *filament.Context, shared int, projectResource *filament.Resource[models.Project]) ([]filament.Component, error) {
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

			return auth.Allow(project == nil || project.OrganizationID == nil && project.Owner == owner)
		}).
		AfterSave(func(ctx *filament.Context) error {
			project, err := ctx.Subject[models.Project]()
			if err != nil {
				return err
			}
			ctx.Request().Session().Put("project-id", project.ID)

			return nil
		}).
		AfterCreate(func(ctx *filament.Context, _ map[string]any, project *models.Project) error {
			return filament.NewNotification().
				Title("New project").
				Icon(filament.HeroiconOutlinedFolder).
				Body(project.Name+" is ready for its tasks.").
				Actions(
					actions.NewAction("view").
						URL("/admin/projects"),
				).
				SendToDatabase(ctx, models.CurrentUser(ctx))
		})
	selected := session.Get("project-id")
	owned := model.Query[models.Project]().WhereNull("organization_id").WhereEq("owner", owner)
	if selected == nil {
		ids, err := owned.Limit(2).Pluck[int64](ctx, "id")
		if err != nil {
			return nil, err
		}
		if len(ids) > 1 {
			return nil, auth.DenyAsNotFound()
		}
		if len(ids) == 1 {
			selected = ids[0]
		}
	}
	subject := filament.NewSubject[models.Project]()
	if selected != nil {
		subject.ResolveUsing(func(ctx *filament.Context) (*models.Project, error) {
			project, err := owned.Find(db.Writer(ctx), selected)
			if err != nil {
				return nil, err
			}

			return &project, nil
		})
	}

	return []filament.Component{
		forms.NewForm("project").Subject(subject).Persistence(persistence).ProtectAgainstConflicts(true).
			Realtime(func(ctx *filament.Context) (bool, error) {
				project, err := ctx.Subject[models.Project]()

				return shared > 0 && project != nil && project.ID == int64(shared), err
			}).SubmitAction(false).Schema([]filament.Component{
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
			}).Key("savedProject").Poll(10 * time.Second),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				project, err := ctx.Subject[models.Project]()
				if err != nil {
					return "", err
				}
				if project == nil {
					return "Saved tasks: 0", nil
				}
				count, err := model.Related[models.Task](project, "tasks").Count(ctx)

				return fmt.Sprintf("Saved tasks: %d", count), err
			}).Key("savedTasks").Poll(10 * time.Second),
			actions.NewActionGroup("actions").WithoutDropdown().Actions([]filament.Component{
				actions.NewAction("save").Label("Save project").Submit(),
				actions.NewAction("refresh").Label("Refresh").Icon(filament.HeroiconArrowPath).Color(filament.ColorGray).
					Hidden(func(ctx *filament.Context) (bool, error) {
						project, err := ctx.Subject[models.Project]()

						return project == nil, err
					}).Refresh(),
			}),
			schemas.NewTimeline().Sources([]filament.TimelineSource{history.Record(projectResource).RecoveryAction("rename")}),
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
