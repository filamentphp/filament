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
	"go.laravel.com/pagination"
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

type tableProject struct{ key, name, status string }

var projects = []tableProject{
	{"p1", "Oak", "open"},
	{"p2", "Ash", "closed"},
	{"p3", "Elm", "open"},
	{"p4", "Fir", "closed"},
	{"p7", "Oak", "open"},
}

func Tables() *filament.Page {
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
			Columns(tables.NewTextColumn("name").Sortable(true), newStatusColumn("status")).
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			}).
			DefaultSort("name").
			Paginated(2, 5).
			Records(loadProjects).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/admin/tables?project=" + url.QueryEscape(record.Key.(string)), nil
			}),
		schemas.NewSection("Your saved project").Schema([]filament.Component{
			tables.NewTable().Resource("projects").List("saved"),
		}),
	))
}

func loadProjects(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
	matches := slices.DeleteFunc(slices.Clone(projects), func(project tableProject) bool {
		return options.Filters["status"] != nil && options.Filters["status"] != project.status
	})
	slices.SortFunc(matches, func(left, right tableProject) int {
		order := cmp.Or(strings.Compare(left.name, right.name), strings.Compare(left.key, right.key))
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
		rows = append(rows, filament.Record{Key: project.key, Attributes: map[string]any{"name": project.name, "status": project.status}})
	}

	return pagination.New(rows, len(matches), page), nil
}
