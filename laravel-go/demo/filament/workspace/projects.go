package workspace

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"app/models"
)

func projects(projectList *filament.Resource[models.Project], templates *filament.Resource[models.ProjectTemplate]) *filament.Page {
	return filament.NewPage("projects").Content([]filament.Component{
		schemas.NewSection(func(ctx *filament.Context) (string, error) {
			return str.UpperFirst(filament.Tenant[models.Organization](ctx).Slug), nil
		}).Description("Only this organization can see the project and its brief.").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			return projectForm(ctx, projectList)
		}),
		schemas.NewSection("Shared templates").
			Description("These templates are available to every organization.").
			Schema([]filament.Component{
				schemas.NewText(func(ctx *filament.Context) (string, error) {
					page, err := templates.Paginate(ctx)
					if err != nil {
						return "", err
					}
					var names []string
					for _, template := range page.Items() {
						names = append(names, template.Attributes["name"].(string))
					}

					return strings.Join(names, " · "), nil
				}),
			}),
	})
}

func projectForm(ctx *filament.Context, projectList *filament.Resource[models.Project]) ([]filament.Component, error) {
	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return nil, err
	}

	var project models.Project
	parameters := ctx.Request().URL.Query()
	if parameters.Has("project") {
		project, err = query.WhereEq("owner", auth.ID(ctx)).Find(ctx, parameters.Get("project"))
	} else {
		project, err = query.OrderBy("id").First(ctx)
	}

	subject := filament.NewSubject[models.Project]()
	if err == nil {
		subject.ResolveUsing(func(*filament.Context) (*models.Project, error) { return &project, nil })
	} else if parameters.Has("project") || !db.IsNotFound(err) {
		return nil, err
	}
	persistence := filament.NewModelPersistence[models.Project]().
		AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
			record, err := ctx.Subject[models.Project]()
			if err != nil {
				return err
			}

			if record == nil {
				return projectList.AuthorizeCreate(ctx)
			}

			return auth.Allow(record.Owner == auth.ID(ctx))
		}).Value("owner", auth.ID(ctx))

	return []filament.Component{
		forms.NewForm("project").Subject(subject).Persistence(persistence).SubmitActionLabel("Save project").Schema(projectList.GetForm()),
	}, nil
}

func projectFields() *filament.Schema {
	return filament.NewSchema(
		forms.NewTextInput("name").Label("Project name").Required(true).MaxLength(100),
		briefSection(),
		forms.NewCheckboxListFromAttribute(ProjectLabels).
			HelperText(func(ctx *filament.Context) (string, error) {
				return lang.Get(ctx, "Urgent is set by the on-call team."), nil
			}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "urgent", nil }).
			Searchable(true).
			BulkToggleable(true).
			Columns(4),
		forms.NewCheckboxList("templates").
			Label(func(ctx *filament.Context) (string, error) { return lang.Get(ctx, "Templates"), nil }).
			Relationship[models.Project, models.ProjectTemplate]("Templates", "name").
			// Every template is shared across workspaces.
			AuthorizeOptionUsing(func(*filament.Context, *models.ProjectTemplate) error { return nil }).
			Columns(filament.Columns{"md": 3}),
	)
}

func briefSection() *schemas.Section {
	return schemas.NewSection("").StatePath("brief").Relationship[models.Project, models.ProjectBrief]("Brief").Contained(false).
		Schema([]filament.Component{
			forms.NewTextInput("summary").Label("Brief summary").Required(true).MaxLength(255),
		})
}

func briefSummary(ctx *filament.Context) (string, error) {
	project, err := ctx.Subject[models.Project]()
	if err != nil {
		return "", err
	}
	brief, err := model.Query[models.ProjectBrief]().WhereEq("project_id", project.ID).First(ctx)
	if db.IsNotFound(err) {
		return "This project has no brief yet.", nil
	}

	return brief.Summary, err
}

func projectPageURL(projectList *filament.Resource[models.Project], page string) func(*filament.Context) (string, error) {
	return func(ctx *filament.Context) (string, error) {
		project, err := ctx.Subject[models.Project]()
		if err != nil {
			return "", err
		}

		return projectList.URL().Page(page).Record(project).Build(ctx)
	}
}
