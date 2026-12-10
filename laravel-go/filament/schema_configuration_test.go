package filament_test

import (
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
)

func TestSchemaColumnsRejectNonPositiveCounts(t *testing.T) {
	for _, count := range []int{0, -1} {
		t.Run(strconv.Itoa(count), func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered == nil {
					t.Fatal("got no panic for non-positive columns")
				}
			}()
			filament.NewSchema(nil).Columns(count)
		})
	}
}

func TestSchemaAssignmentsSnapshotConfigurationWithoutCloningComponents(t *testing.T) {
	text := filament.NewText("Original")
	components := []filament.Component{text}
	schema := filament.NewSchema(components).Columns(2)
	components[0] = filament.NewText("Replaced in source slice")
	section := filament.NewSection("Section").Schema(schema)
	form := filament.NewForm("form").Schema(schema)
	repeater := filament.NewRepeater("rows").Schema(schema)
	page := filament.NewPage("edit").Schema(schema)
	schema.Components([]filament.Component{filament.NewText("Replaced in schema")}).Columns(4)
	text.Content("Shared component")

	client := newClient(t, filament.NewPanel("admin").Pages(page))
	client.Get(editPage).AssertOK().
		AssertProp("page.schemaColumns", 2).
		AssertProp("page.schema.0.props.content", "Shared component")
	client = newPage(t, section, form, filament.NewForm("collection").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": map[string]any{"i1": map[string]any{}}}, nil
		}).Schema([]filament.Component{repeater}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaColumns", 2).
		AssertProp("page.schema.0.schema.0.props.content", "Shared component").
		AssertProp("page.schema.1.schemaColumns", 2).
		AssertProp("page.schema.1.schema.0.props.content", "Shared component").
		AssertProp("page.schema.2.schema.0.schema.0.schemaColumns", 2).
		AssertProp("page.schema.2.schema.0.schema.0.schema.0.props.content", "Shared component")
}

func TestSchemaCallbacksAreDeferredAndLastAssignmentWins(t *testing.T) {
	calls := 0
	callback := func(*filament.Context) (*filament.Schema, error) {
		calls++
		return filament.NewSchema([]filament.Component{filament.NewText("Dynamic")}).Columns(3), nil
	}
	section := filament.NewSection("Dynamic").Schema([]filament.Component{filament.NewText("Old")}).Schema(callback)
	replaced := filament.NewSection("Fixed").Schema(callback).Schema([]filament.Component{filament.NewText("Fixed")})
	panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema([]filament.Component{section, replaced}))
	client := newClient(t, panel)
	if calls != 0 {
		t.Fatalf("got %d startup callback calls, want 0", calls)
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaColumns", 3).
		AssertProp("page.schema.0.schema.0.props.content", "Dynamic").
		AssertProp("page.schema.1.schema.0.props.content", "Fixed")
	if calls != 1 {
		t.Fatalf("got %d callback calls, want 1 resolution and no rendering call", calls)
	}
}

func TestSchemaContainersRetainFixedStartupChecks(t *testing.T) {
	panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema(filament.NewSchema([]filament.Component{
		filament.NewForm("form").Schema(filament.NewSchema([]filament.Component{
			filament.NewSection("Fixed").Schema(filament.NewSchema([]filament.Component{
				filament.NewTextInput("name"), filament.NewTextInput("name"),
			}).Columns(2)),
		}).Columns(2)),
	}).Columns(2)))
	if err := startupError(panel); err == nil {
		t.Fatal("got no startup error for duplicate fixed keys")
	}
}
