package filament_test

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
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

func tablesConformancePage() *filament.Page {
	return filament.NewPage("tables").Content(filament.NewSchema(
		tables.NewTable().Key("recent").
			Columns(tables.NewTextColumn("name"), newStatusColumn("status")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak", "status": "open"}}}, nil
			}).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/projects/" + record.Key.(string), nil
			}),
	))
}
