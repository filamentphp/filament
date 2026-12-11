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

func TestSlotNamesRejectInvalidAddresses(t *testing.T) {
	for _, name := range []string{"", "1header", "header.note", "../header", "héader"} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered == nil {
					t.Fatal("got no panic for invalid slot name")
				}
			}()
			filament.NewSection("Billing").Slot(name, []filament.Component{})
		})
	}
}

func TestSlotsRetainStartupChecksWithoutEvaluatingCallbacks(t *testing.T) {
	section := filament.NewSection("Billing").Key("billing").
		Header([]filament.Component{filament.NewText("First").Key("same"), filament.NewText("Second").Key("same")}).
		Footer(func(*filament.Context) ([]filament.Component, error) {
			t.Fatal("slot callback ran at startup")
			return nil, nil
		})
	if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema([]filament.Component{section}))); err == nil {
		t.Fatal("got no startup error for duplicate slot child keys")
	}
}

func TestTextRejectsChildrenAndSchemaCallbacksWithoutRunningThem(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*filament.Text)
	}{
		{"components", func(text *filament.Text) {
			text.Schema([]filament.Component{filament.NewTextInput("unseen").Required(true)})
		}},
		{"schema", func(text *filament.Text) {
			text.Schema(filament.NewSchema([]filament.Component{filament.NewTextInput("unseen").Required(true)}))
		}},
		{"components callback", func(text *filament.Text) {
			text.Schema(func(*filament.Context) ([]filament.Component, error) {
				t.Error("a text schema callback ran")
				return nil, nil
			})
		}},
		{"schema callback", func(text *filament.Text) {
			text.Schema(func(*filament.Context) (*filament.Schema, error) {
				t.Error("a text schema callback ran")
				return filament.NewSchema(nil), nil
			})
		}},
		{"base components", func(text *filament.Text) {
			base := &text.ComponentBase
			base.Schema([]filament.Component{filament.NewTextInput("unseen").Required(true)})
		}},
		{"base callback", func(text *filament.Text) {
			base := &text.ComponentBase
			base.Schema(func(*filament.Context) ([]filament.Component, error) {
				t.Error("a text schema callback ran")
				return nil, nil
			})
		}},
		{"slot", func(text *filament.Text) {
			text.Slot("header", []filament.Component{filament.NewTextInput("unseen")})
		}},
	} {
		t.Run(test.name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered != "filament: text cannot contain a schema" {
					t.Fatalf("got panic %v, want text schema rejection", recovered)
				}
			}()
			text := filament.NewText("Leaf")
			test.configure(text)
			if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Schema([]filament.Component{text}))); err != nil {
				t.Fatalf("got startup error %v, want text schema rejection", err)
			}
		})
	}
}

func TestTextAcceptsEmptyFixedSchemas(t *testing.T) {
	text := filament.NewText("Base")
	base := &text.ComponentBase
	base.Schema(filament.NewSchema(nil))
	client := newPage(t,
		filament.NewText("Slice").Schema([]filament.Component{}),
		filament.NewText("Schema").Schema(filament.NewSchema(nil)),
		filament.NewText("Nil").Schema((*filament.Schema)(nil)),
		text,
	)
	client.Get(editPage).AssertOK().AssertProp("page.schema", []map[string]any{
		{"type": "text", "props": map[string]any{"content": "Slice", "color": "gray", "size": nil, "weight": nil, "badge": false}},
		{"type": "text", "props": map[string]any{"content": "Schema", "color": "gray", "size": nil, "weight": nil, "badge": false}},
		{"type": "text", "props": map[string]any{"content": "Nil", "color": "gray", "size": nil, "weight": nil, "badge": false}},
		{"type": "text", "props": map[string]any{"content": "Base", "color": "gray", "size": nil, "weight": nil, "badge": false}},
	})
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
