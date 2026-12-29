package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestSchemaLayoutRejectsInvalidSettings(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func()
	}{
		{"zero columns", func() { filament.NewSchema().Columns(0) }},
		{"negative columns", func() { filament.NewSchema().Columns(-1) }},
		{"empty columns", func() { filament.NewSchema().Columns(filament.Columns{}) }},
		{"unknown breakpoint", func() { filament.NewSchema().Columns(filament.Columns{"xs": 1}) }},
		{"zero at breakpoint", func() { filament.NewSchema().Columns(filament.Columns{"sm": 2, "lg": 0}) }},
		{"zero section columns", func() { schemas.NewSection("Billing").Columns(0) }},
		{"empty item columns", func() { forms.NewRepeater("rows").DefaultItems(0).Columns(filament.Columns{}) }},
		{"zero span", func() { forms.NewForm("edit").ColumnSpan(0) }},
		{"negative span", func() { newRating("score").ColumnSpan(-1) }},
		{"empty spans", func() { newCard().ColumnSpan(filament.ColumnSpans{}) }},
		{"unknown span breakpoint", func() { newCard().ColumnSpan(filament.ColumnSpans{"xs": {Full: true}}) }},
		{"empty span", func() { newCard().ColumnSpan(filament.ColumnSpans{"default": {}}) }},
		{"conflicting span", func() { newCard().ColumnSpan(filament.ColumnSpans{"sm": {Count: 1, Full: true}}) }},
		{"zero start", func() { schemas.NewGrid().ColumnStart(0) }},
		{"invalid fallback", func() { forms.NewForm("profile").ColumnOrder(filament.Columns{"!@xs": -1}) }},
		{"invalid reset", func() { newRating("score").ColumnStart(filament.WithoutBreakpoint("@8xl")) }},
		{"nil grid callback", func() { schemas.NewGrid().Columns((func(*filament.Context) (int, error))(nil)) }},
		{"unused expression branch", func() {
			schemas.NewGrid().Columns(filament.When(filament.State("wide").IsTrue(), 0, 1))
		}},
		{"invalid switch case", func() {
			newRating("score").ColumnSpan(filament.Switch(filament.State("mode"), 1, filament.Case("wide", -2)))
		}},
	} {
		t.Run(test.name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered == nil {
					t.Fatal("got no panic for invalid layout")
				}
			}()
			test.configure()
		})
	}
}

func TestWithoutSurfaceRemovesOnlyTheNamedSurface(t *testing.T) {
	modal := schemas.NewModal()
	section := schemas.NewSection("Billing").Key("billing").Surface("details", modal).Surface("preview", modal).WithoutSurface("details")
	field := forms.NewTextInput("name").Surface("details", modal).Surface("preview", modal).WithoutSurface("details")
	form := forms.NewForm("edit").Surface("details", modal).Surface("preview", modal).WithoutSurface("details").Schema([]filament.Component{section, field})
	page := newPage(t, form).Get(editPage).AssertOK()
	for _, owner := range []string{"page.schema.0", "page.schema.0.schema.0", "page.schema.0.schema.1"} {
		page.AssertPropMissing(owner+".surfaces.details").AssertProp(owner+".surfaces.preview.key", "preview")
	}
}

func TestSurfaceRejectsNil(t *testing.T) {
	for name, modal := range map[string]filament.Surface{"nil": nil, "typed nil": (*schemas.Modal)(nil)} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered != "filament: a surface cannot be nil; use WithoutSurface" {
					t.Fatalf("unexpected panic: %v", recovered)
				}
			}()
			forms.NewForm("edit").Surface("details", modal)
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
			schemas.NewSection("Billing").Slot(name, []filament.Component{})
		})
	}
}

func TestSlotsRetainStartupChecksWithoutEvaluatingCallbacks(t *testing.T) {
	section := schemas.NewSection("Billing").Key("billing").
		AfterHeader([]filament.Component{schemas.NewText("First").Key("same"), schemas.NewText("Second").Key("same")}).
		Footer(func(*filament.Context) ([]filament.Component, error) {
			t.Fatal("slot callback ran at startup")
			return nil, nil
		})
	if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{section}))); err == nil {
		t.Fatal("got no startup error for duplicate slot child keys")
	}
}

func TestSectionSlotRemoversDropOnlyTheirOwnSlot(t *testing.T) {
	invalid := func() *schemas.Section {
		return schemas.NewSection("Billing").Key("billing").
			AfterLabel([]filament.Component{schemas.NewText("First").Key("same"), schemas.NewText("Second").Key("same")}).
			BelowContent([]filament.Component{schemas.NewText("Kept")})
	}
	page := func(section *schemas.Section) *filament.Panel {
		return filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{section}))
	}
	if err := startupError(page(invalid().WithoutBelowContent())); err == nil {
		t.Fatal("removing another slot dropped the invalid after-label slot")
	}
	if err := startupError(page(invalid().WithoutAfterLabel())); err != nil {
		t.Fatalf("the removed after-label slot still failed startup: %v", err)
	}
}

func TestEmptyStatesAndCalloutsOnlyAcceptComponentsInTheirSlots(t *testing.T) {
	fields := []filament.Component{forms.NewTextInput("note").Required(true)}
	for name, test := range map[string]struct {
		component filament.Component
		panic     string
	}{
		"empty state schema": {schemas.NewEmptyState("No results").Schema(fields), "filament: empty-state cannot contain a schema"},
		"empty state slot":   {schemas.NewEmptyState("No results").Footer("Try again").Slot("header", fields), "filament: empty-state cannot contain a schema"},
		"callout schema":     {schemas.NewCallout("Note").Schema(fields), "filament: callout cannot contain a schema"},
		"callout slot":       {schemas.NewCallout("Note").Footer("Try again").Controls("2 GB").Slot("header", fields), "filament: callout cannot contain a schema"},
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered != test.panic {
					t.Fatalf("got panic %v, want %q", recovered, test.panic)
				}
			}()
			newPage(t, test.component)
		})
	}
}

func TestTextRejectsChildrenAndSchemaCallbacksWithoutRunningThem(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*schemas.Text)
	}{
		{"components", func(text *schemas.Text) {
			text.Schema([]filament.Component{forms.NewTextInput("unseen").Required(true)})
		}},
		{"schema", func(text *schemas.Text) {
			text.Schema(filament.NewSchema(forms.NewTextInput("unseen").Required(true)))
		}},
		{"empty schema with columns", func(text *schemas.Text) { text.Schema(filament.NewSchema().Columns(2)) }},
		{"empty schema with gap", func(text *schemas.Text) { text.Schema(filament.NewSchema().Gap(false)) }},
		{"components callback", func(text *schemas.Text) {
			text.Schema(func(*filament.Context) ([]filament.Component, error) {
				t.Error("a text schema callback ran")
				return nil, nil
			})
		}},
		{"schema callback", func(text *schemas.Text) {
			text.Schema(func(*filament.Context) (*filament.Schema, error) {
				t.Error("a text schema callback ran")
				return filament.NewSchema(), nil
			})
		}},
		{"base components", func(text *schemas.Text) {
			base := &text.ComponentBase
			base.Schema([]filament.Component{forms.NewTextInput("unseen").Required(true)})
		}},
		{"base callback", func(text *schemas.Text) {
			base := &text.ComponentBase
			base.Schema(func(*filament.Context) ([]filament.Component, error) {
				t.Error("a text schema callback ran")
				return nil, nil
			})
		}},
		{"slot", func(text *schemas.Text) {
			text.Slot("header", []filament.Component{forms.NewTextInput("unseen")})
		}},
		{"columns", func(text *schemas.Text) { text.Columns(1) }},
		{"gap", func(text *schemas.Text) { text.Gap(true) }},
	} {
		t.Run(test.name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered != "filament: text cannot contain a schema" {
					t.Fatalf("got panic %v, want text schema rejection", recovered)
				}
			}()
			text := schemas.NewText("Leaf")
			test.configure(text)
			if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{text}))); err != nil {
				t.Fatalf("got startup error %v, want text schema rejection", err)
			}
		})
	}
}

func TestTextAcceptsEmptyFixedSchemas(t *testing.T) {
	text := schemas.NewText("Base")
	base := &text.ComponentBase
	base.Schema(filament.NewSchema().Gap(true).Dense(false))
	client := newPage(t,
		schemas.NewText("Slice").Schema([]filament.Component{}),
		schemas.NewText("Schema").Schema(filament.NewSchema()),
		schemas.NewText("Nil").Schema((*filament.Schema)(nil)),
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
	text := schemas.NewText("Original")
	components := []filament.Component{text}
	columns := filament.Columns{"default": 2, "sm": 1, "2xl": 4}
	schema := filament.NewSchema(components...).Columns(columns).Dense(true)
	columns["sm"] = 3
	components[0] = schemas.NewText("Replaced in source slice")
	section := schemas.NewSection("Section").Schema(schema)
	form := forms.NewForm("form").Schema(schema)
	repeater := forms.NewRepeater("rows").DefaultItems(0).Schema(schema)
	page := filament.NewPage("edit").Content(schema)
	schema.Components([]filament.Component{schemas.NewText("Replaced in schema")}).Columns(4).Gap(false)
	text.Content("Shared component")

	layout := map[string]any{"columns": map[string]int{"default": 2, "sm": 1, "2xl": 4}, "gap": "compact"}
	client := newClient(t, filament.NewPanel("admin").Pages(page))
	client.Get(editPage).AssertOK().
		AssertProp("page.schemaLayout", layout).
		AssertProp("page.schema.0.props.content", "Shared component")
	client = newPage(t, section, form, forms.NewForm("collection").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": map[string]any{"i1": map[string]any{}}}, nil
		}).Schema([]filament.Component{repeater}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout", layout).
		AssertProp("page.schema.0.schema.0.props.content", "Shared component").
		AssertProp("page.schema.1.schemaLayout", layout).
		AssertProp("page.schema.1.schema.0.props.content", "Shared component").
		AssertProp("page.schema.2.schema.0.schema.0.schemaLayout", layout).
		AssertProp("page.schema.2.schema.0.schema.0.schema.0.props.content", "Shared component")
}

func TestCenterOnlyAppliesItsLastWidthSetting(t *testing.T) {
	width := func(*filament.Context) (filament.Width, error) { return filament.WidthSmall, nil }
	expression := filament.When(filament.State("wide").Is(true), filament.WidthLarge, filament.WidthMedium)
	client := newPage(t,
		schemas.NewCenter().Schema([]string{"Welcome"}),
		schemas.NewCenter().MaxWidth(filament.WidthLarge).MaxWidth(width),
		schemas.NewCenter().MaxWidth(width).WithoutMaxWidth(),
		forms.NewForm("project").Schema(filament.NewSchema(
			forms.NewCheckbox("wide").Default(true),
			schemas.NewCenter().WithoutMaxWidth().MaxWidth(expression),
			schemas.NewCenter().MaxWidth(expression).MaxWidth(filament.WidthSmall),
		)),
	)
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.props.maxWidth").
		AssertProp("page.schema.0.schema.0.props.content", "Welcome").
		AssertProp("page.schema.1.props.maxWidth", "sm").
		AssertPropMissing("page.schema.2.props.maxWidth").
		AssertProp("page.schema.3.schema.1.props.maxWidth", "lg").
		AssertProp("page.schema.3.schema.1.expressions.maxWidth.if.0.eq.0.state", "wide").
		AssertProp("page.schema.3.schema.2.props.maxWidth", "sm").
		AssertPropMissing("page.schema.3.schema.2.expressions.maxWidth")
}

func TestFieldsetOnlyAppliesItsLastLabelAndContainmentSettings(t *testing.T) {
	label := func(*filament.Context) (string, error) { return "Contact", nil }
	contained := func(*filament.Context) (bool, error) { return false, nil }
	client := newPage(t,
		schemas.NewFieldset(label).Label("").Contained(contained).Contained(true),
		schemas.NewFieldset("Replaced").Label(label).Contained(false).Contained(contained),
		forms.NewForm("project").Schema([]filament.Component{
			forms.NewCheckbox("border").Default(true),
			schemas.NewFieldset(label).
				Label(filament.When(filament.State("border").Is(true), "Bordered", "Plain")).
				Contained(filament.State("border").Is(true)),
			schemas.NewFieldset(filament.When(filament.State("border").Is(true), "Bordered", "Plain")).
				Label("").Contained(filament.State("border").Is(true)).Contained(false),
		}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.label", nil).
		AssertPropMissing("page.schema.0.props.contained").
		AssertProp("page.schema.1.props.label", "Contact").
		AssertProp("page.schema.1.props.contained", false).
		AssertProp("page.schema.2.schema.1.props.label", "Bordered").
		AssertProp("page.schema.2.schema.1.props.contained", true).
		AssertProp("page.schema.2.schema.1.expressions.label.if.0.eq.0.state", "border").
		AssertProp("page.schema.2.schema.1.expressions.contained.eq.0.state", "border").
		AssertProp("page.schema.2.schema.2.props.label", nil).
		AssertProp("page.schema.2.schema.2.props.contained", false).
		AssertPropMissing("page.schema.2.schema.2.expressions")
}

func TestLayoutSettersMergeBreakpointsIndependentlyOfSpacing(t *testing.T) {
	spans := filament.ColumnSpans{"default": {Full: true}, "md": {Count: 1}, "2xl": {Count: 2}}
	card := newCard().ColumnSpan(3).ColumnSpan(spans).
		Schema(filament.NewSchema().Columns(3).Dense(true).Columns(1))
	clear(spans)
	client := newPage(t, card,
		forms.NewForm("edit").ColumnSpanFull().ColumnSpan(2).
			Schema(filament.NewSchema(
				newRating("score").ColumnSpan(2).ColumnSpanFull().Stars(3),
				newRating("bonus").ColumnSpanFull().ColumnSpan(1),
				forms.NewTextInput("private").ColumnSpanFull().Hidden(true),
			).Columns(3).Columns(filament.Columns{"xl": 1}).Gap(false).Gap(true)),
		schemas.NewSection("Reset").ColumnSpanFull().ColumnSpan(1).
			Schema(filament.NewSchema().Columns(filament.Columns{"sm": 2}).Columns(1)),
	)
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schemaLayout").
		AssertProp("page.schema.0.columnSpan", map[string]any{"default": "full", "md": 1, "lg": 3, "2xl": 2}).
		AssertProp("page.schema.0.schemaLayout", map[string]any{"columns": map[string]int{"lg": 1}, "gap": "compact"}).
		AssertProp("page.schema.1.columnSpan", map[string]int{"default": 1, "lg": 2}).
		AssertProp("page.schema.1.schemaLayout", map[string]any{"columns": map[string]int{"lg": 3, "xl": 1}}).
		AssertProp("page.schema.1.schema.0.columnSpan", map[string]any{"default": "full", "lg": 2}).
		AssertProp("page.schema.1.schema.1.columnSpan", map[string]int{"default": 1, "lg": 1}).
		AssertPropMissing("page.schema.1.schema.2.columnSpan").
		AssertProp("page.schema.2.columnSpan", map[string]int{"default": 1, "lg": 1}).
		AssertProp("page.schema.2.schemaLayout.columns", map[string]int{"sm": 2, "lg": 1})
}

func TestDirectLayoutOverridesOnlyTheCorrespondingSchemaSettingsInEitherOrder(t *testing.T) {
	schema := filament.NewSchema(schemas.NewText("Shared")).Columns(3).Dense(true)
	columns := filament.Columns{"md": 2}
	card := newCard().Columns(4).Columns(columns).Schema(schema)
	clear(columns)
	client := newPage(t,
		card,
		schemas.NewSection("Details").Schema(schema).Gap(false),
		forms.NewForm("edit").Gap(false).Gap(true).Dense(false).Schema(schema).Columns(2).Columns(1),
		schemas.NewSection("Original").Schema(schema),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout", map[string]any{"columns": map[string]int{"md": 2, "lg": 4}, "gap": "compact"}).
		AssertProp("page.schema.1.schemaLayout", map[string]any{"columns": map[string]int{"lg": 3}, "gap": "none"}).
		AssertProp("page.schema.2.schemaLayout.columns", map[string]int{"lg": 1}).
		AssertProp("page.schema.3.schemaLayout", map[string]any{"columns": map[string]int{"lg": 3}, "gap": "compact"})
}

func TestSchemaCallbacksAreDeferredAndLastAssignmentWins(t *testing.T) {
	calls := 0
	callback := func(*filament.Context) (*filament.Schema, error) {
		calls++
		return filament.NewSchema(schemas.NewText("Dynamic")).Columns(3).Dense(true), nil
	}
	section := schemas.NewSection("Dynamic").Schema([]filament.Component{schemas.NewText("Old")}).
		Gap(false).Schema(callback).Gap(true).Dense(false)
	replaced := schemas.NewSection("Fixed").Schema(callback).Schema([]filament.Component{schemas.NewText("Fixed")})
	panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{section, replaced}))
	client := newClient(t, panel)
	if calls != 0 {
		t.Fatalf("got %d startup callback calls, want 0", calls)
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schemaLayout", map[string]any{"columns": map[string]int{"lg": 3}}).
		AssertProp("page.schema.0.schema.0.props.content", "Dynamic").
		AssertProp("page.schema.1.schema.0.props.content", "Fixed")
	if calls != 1 {
		t.Fatalf("got %d callback calls, want 1 resolution and no rendering call", calls)
	}
}

func TestSchemaContainersRetainFixedStartupChecks(t *testing.T) {
	panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(
		forms.NewForm("form").Schema(filament.NewSchema(
			schemas.NewSection("Fixed").Schema(filament.NewSchema(
				forms.NewTextInput("name"), forms.NewTextInput("name"),
			).Columns(2)),
		).Columns(2)),
	).Columns(2)))
	if err := startupError(panel); err == nil {
		t.Fatal("got no startup error for duplicate fixed keys")
	}
}
