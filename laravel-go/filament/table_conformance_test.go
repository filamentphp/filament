package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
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

func liveTasksConformancePage() *filament.Page {
	return filament.NewPage("live-tasks").Content(filament.NewSchema(
		tables.NewTable().Key("tasks").SubjectKey("tasks.7").Realtime(true).
			Columns(tables.NewTextColumn("name")).Paginated(1).
			Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
				var records []filament.Record
				if options.Page == 1 {
					records = []filament.Record{{Key: "a", Attributes: map[string]any{"name": "Review"}}}
				}

				return pagination.New(records, 1, pagination.Page{Number: options.Page, Size: options.PerPage}), nil
			}),
	))
}

func tablesConformancePage() *filament.Page {
	return filament.NewPage("tables").Content(filament.NewSchema(
		tables.NewTable().Key("recent").
			Columns(
				tables.NewTextColumn("name").Label("Project"),
				newStatusColumn("status").Label(""),
				tables.NewTextColumn("owner.name").State("Ada"),
				tables.NewTextColumn("tasks_count").State(2),
			).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak", "status": "open"}}}, nil
			}).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/projects/" + record.Key.(string), nil
			}),
	))
}
