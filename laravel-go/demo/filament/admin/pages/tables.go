package pages

import (
	"cmp"
	"net/url"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
	"go.laravel.com/pagination"

	"app/models"
)

type statusColumn struct {
	filament.ColumnBase[*statusColumn]
}

var _ filament.Column = (*statusColumn)(nil)

func newStatusColumn(name string) *statusColumn {
	column := &statusColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "status-column", name)

	return column
}

type tableProject struct{ key, name, status, team string }

var projects = []tableProject{
	{"p1", "Account migration", "open", "Platform"},
	{"p2", "Brand guidelines", "closed", "Design"},
	{"p3", "Customer portal", "open", "Product"},
	{"p4", "Design system", "open", "Design"},
	{"p5", "Email templates", "closed", "Marketing"},
	{"p6", "Help centre", "open", "Support"},
	{"p7", "Mobile checkout", "open", "Product"},
	{"p8", "Partner directory", "closed", "Marketing"},
	{"p9", "Mobile checkout", "open", "Platform"},
	{"p10", "Usage reports", "closed", "Platform"},
	{"p11", "Website refresh", "open", "Design"},
}

func Tables(projectResource *filament.Resource[models.Project]) *filament.Page {
	return filament.NewPage("tables").Title("Project tables").Content(filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			selected := ctx.Request().URL.Query().Get("project")
			for _, project := range projects {
				if project.key == selected {
					return "Selected project: " + project.name, nil
				}
			}

			return "Select a project to open it.", nil
		}),
		tables.NewTable().Key("recent").
			Columns(
				tables.NewTextColumn("name").Sortable(true).Searchable(true),
				newStatusColumn("status").Toggleable(true),
				tables.NewTextColumn("team").Toggleable(true).Searchable(true).SearchableIsIndividual(true),
			).
			ReorderableColumns(true).
			SearchPlaceholder("Search projects and teams").
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			}).
			Sort("team_then_name").
			DefaultSort("name").
			Paginated(5, 10, 25).
			DefaultPaginationPageOption(5).
			Records(loadProjects).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/admin/tables?project=" + url.QueryEscape(record.Key.(string)), nil
			}),
		schemas.NewSection("Your saved project").Contained(false).Schema([]filament.Component{
			projectResource.GetTableForList("saved"),
		}),
		schemas.NewSection("Project tasks").Contained(false).Schema([]filament.Component{
			tables.NewTable().Query[models.Task](func(ctx *filament.Context) (*model.Builder[models.Task], error) {
				session := ctx.Request().Session()
				project := model.Query[models.Project]().
					WhereEq("owner", session.Get("project-owner")).
					WhereEq("id", session.Get("project-id"))

				return model.Query[models.Task]().WhereIn("project_id", project.Select("id")), nil
			}).Key("tasks").
				Columns(tables.NewTextColumn("position"), tables.NewTextColumn("name").Sortable(true)).
				Filters([]filament.ListFilter{
					filters.NewQueryBuilder().Constraints(filters.NewTextConstraint("name").Nullable(true)),
				}).
				Reorderable("position").
				DefaultSort("position").
				EmptyStateHeading("No tasks yet"),
		}),
	))
}

func loadProjects(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
	matches := slices.DeleteFunc(slices.Clone(projects), func(project tableProject) bool {
		name, team := strings.ToLower(project.name), strings.ToLower(project.team)
		for _, word := range options.SearchWords {
			term := strings.ToLower(word)
			if !strings.Contains(name, term) && !strings.Contains(team, term) {
				return true
			}
		}
		for _, word := range options.ColumnSearchWords["team"] {
			if !strings.Contains(team, strings.ToLower(word)) {
				return true
			}
		}

		return options.Filters["status"] != nil && options.Filters["status"] != project.status
	})
	slices.SortFunc(matches, func(left, right tableProject) int {
		order := cmp.Or(strings.Compare(left.name, right.name), strings.Compare(left.key, right.key))
		if options.Sort == "team_then_name" {
			order = cmp.Or(strings.Compare(left.team, right.team), order)
		}
		if options.Direction == "desc" {
			return -order
		}

		return order
	})
	page := pagination.Page{Number: options.Page, Size: options.PerPage}
	start := min(len(matches), page.Offset())
	end := min(len(matches), start+options.PerPage)
	var rows []filament.Record
	for _, project := range matches[start:end] {
		rows = append(rows, filament.Record{Key: project.key, Attributes: map[string]any{"name": project.name, "status": project.status, "team": project.team}})
	}

	return pagination.New(rows, len(matches), page), nil
}
