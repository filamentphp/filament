package filament_test

import (
	"context"
	"fmt"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

var colorColumnMigration = db.Migration{Name: "2027_01_01_000000_create_color_column_labels", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "labels", func(columns *schema.Blueprint) {
		columns.ID()
		columns.String("name")
		columns.String("color")
		columns.JSON("palette").Nullable()
	})
}}

type brandColor string

const (
	brandRed  brandColor = "#ef4444"
	brandTeal brandColor = "oklch(70% 0.1 200)"
)

func (c brandColor) Label() string {
	if c == brandRed {
		return "Red"
	}

	return "Teal"
}

type colorLabel struct {
	ID      int64
	Name    string
	Color   brandColor
	Palette db.JSON[[]string]
}

func (colorLabel) TableName() string { return "labels" }

type labelAttribute string

func (a labelAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Label("Label color").Sortable(true)
}

func TestColorColumnsBuiltFromAnAttributeReadEnumColorsJSONListsAndTheRecord(t *testing.T) {
	const color labelAttribute = "color"
	client := newPage(t, tables.NewTable().Key("labels").Query[colorLabel](model.Query[colorLabel]()).Columns(
		tables.NewTextColumn("name"),
		tables.NewColorColumnFromAttribute(color).
			Copyable(true).
			Requires("name").
			Tooltip(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%s: %s", ctx.ColumnRecord().Attributes["name"], ctx.ColumnState()), nil
			}),
		tables.NewColorColumn("palette").Placeholder("No palette"),
	))
	for _, label := range []colorLabel{
		{ID: 1, Name: "Bug", Color: brandRed, Palette: db.NewJSON([]string{string(brandRed), " ", string(brandTeal)})},
		{ID: 2, Name: "Idea", Color: brandTeal, Palette: db.NewJSON([]string{})},
	} {
		if err := model.Create(client.Context(), &label); err != nil {
			t.Fatal(err)
		}
	}

	client.PostJSON(methodsURL, call("labels", "getRecords", map[string]any{"sort": "color", "direction": "desc"}, nil)).AssertOK().
		AssertJSONPath("result.columns.1.label", "Label color").
		AssertJSONPath("result.records.0.cells.0.props.state", "Idea").
		AssertJSONPath("result.records.1.cells.1.props", map[string]any{"state": "#ef4444", "tooltip": "Bug: #ef4444", "copyable": true, "copyMessage": "Copied"}).
		AssertJSONPath("result.records.1.cells.2.props", map[string]any{"state": nil, "items": []any{map[string]any{"state": "#ef4444"}, map[string]any{"state": nil}, map[string]any{"state": "oklch(70% 0.1 200)"}}}).
		AssertJSONPath("result.records.0.cells.2.props", map[string]any{"state": nil, "placeholder": "No palette"})

	filamenttest.Page(t, client, editPage).AssertOK().Table("labels").
		AssertTableColumnStateSet("palette", []any{"#ef4444", nil, "oklch(70% 0.1 200)"}, 1).
		AssertTableColumnStateSet("color", "oklch(70% 0.1 200)", 2)
}
