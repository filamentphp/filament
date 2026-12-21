package filament_test

import (
	"errors"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestFlexShortcutsReplaceCallbacksAndExpressions(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*schemas.Flex) *schemas.Flex
		alignment string
		vertical  string
	}{
		{"start", (*schemas.Flex).AlignStart, "start", "start"},
		{"center", (*schemas.Flex).AlignCenter, "center", "start"},
		{"end", (*schemas.Flex).AlignEnd, "end", "start"},
		{"between", (*schemas.Flex).AlignBetween, "between", "start"},
		{"justify", (*schemas.Flex).AlignJustify, "justify", "start"},
		{"left", (*schemas.Flex).AlignLeft, "left", "start"},
		{"right", (*schemas.Flex).AlignRight, "right", "start"},
		{"vertical center", (*schemas.Flex).VerticallyAlignCenter, "start", "center"},
		{"vertical end", (*schemas.Flex).VerticallyAlignEnd, "start", "end"},
	} {
		t.Run(test.name, func(t *testing.T) {
			flex := schemas.NewFlex([]string{"Project"}).
				From(func(*filament.Context) (filament.Breakpoint, error) { return "", errors.New("replaced callback") }).WithoutFrom().
				Alignment(filament.When(filament.State("mode").IsFilled(), filament.AlignmentEnd, filament.AlignmentCenter)).AlignStart().
				VerticalAlignment(func(*filament.Context) (filament.VerticalAlignment, error) {
					return "", errors.New("replaced callback")
				}).VerticallyAlignStart()
			newPage(t, test.configure(flex)).Get(editPage).AssertOK().
				AssertProp("page.schema.0.type", "flex").
				AssertProp("page.schema.0.props", map[string]any{"from": "default", "alignment": test.alignment, "verticalAlignment": test.vertical}).
				AssertPropMissing("page.schema.0.expressions").
				AssertProp("page.schema.0.schema.0.props.content", "Project")
		})
	}
}

func TestGrowthBasesRetainNativeFluentTypesAndOmitRemovedSettings(t *testing.T) {
	removed := func(*filament.Context) (bool, error) { return false, errors.New("replaced callback") }
	client := newPage(t,
		newCard().Grow(removed).WithoutGrow().Grow(false).Key("custom"),
		newRating("rating").Grow(removed).WithoutGrow().Grow(true).Required(true),
		infolists.NewTextEntry("status").Grow(removed).WithoutGrow().Grow(false).State("Active"),
		forms.NewForm("form").Grow(removed).WithoutGrow().Grow(false).Schema([]filament.Component{
			forms.NewTextInput("name").Grow(false).WithoutGrow(),
		}),
		schemas.NewText("Inherited").Grow(true).WithoutGrow(),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.grow", false).
		AssertProp("page.schema.1.grow", true).
		AssertProp("page.schema.2.grow", false).
		AssertProp("page.schema.3.grow", false).
		AssertPropMissing("page.schema.3.schema.0.grow").
		AssertPropMissing("page.schema.4.grow").
		AssertPropMissing("page.schema.4.growWhen").
		AssertPropMissing("page.schema.0.props.grow")
}

func TestFlexTypedExpressionsCallbacksAndSchemasUseTheChildStateScope(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewFlex(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("/details.mode") != "wide" {
				return []filament.Component{forms.NewTextInput("mode").Default("wide")}, nil
			}

			return []filament.Component{forms.NewTextInput("mode").Default("wide"), newCard().Grow(func(ctx *filament.Context) (bool, error) {
				return ctx.String("mode") == "wide", nil
			})}, nil
		}).StatePath("details").
			From(func(ctx *filament.Context) (filament.Breakpoint, error) {
				if ctx.String("details.mode") == "wide" {
					return filament.BreakpointMd, nil
				}

				return filament.BreakpointXl, nil
			}).
			Alignment(filament.When(filament.State("details.mode").Is("wide"), filament.AlignmentBetween, filament.AlignmentEnd)).
			VerticalAlignment(filament.When(filament.State("details.mode").Is("wide"), filament.VerticalAlignmentCenter, filament.VerticalAlignmentEnd)).
			Grow(filament.State("details.mode").Is("wide")),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.from", "md").
		AssertProp("page.schema.0.schema.0.props.alignment", "between").
		AssertProp("page.schema.0.schema.0.props.verticalAlignment", "center").
		AssertProp("page.schema.0.schema.0.grow", true).
		AssertProp("page.schema.0.schema.0.growWhen.eq.0.state", "details.mode").
		AssertProp("page.schema.0.schema.0.schema.1.grow", true)
}

func TestFlexLocalItemsKeepExpressionsButNotServerCallbacks(t *testing.T) {
	for _, setting := range []string{"fixed", "expression", "from callback", "alignment callback", "vertical callback", "field growth callback", "component growth callback"} {
		t.Run(setting, func(t *testing.T) {
			field := forms.NewTextInput("name").Grow(filament.State("name").IsFilled())
			section := schemas.NewSection("Project")
			flex := schemas.NewFlex([]filament.Component{field, section})
			switch setting {
			case "expression":
				flex.From(filament.When(filament.State("name").IsFilled(), filament.BreakpointMd, filament.BreakpointXl))
			case "from callback":
				flex.From(func(*filament.Context) (filament.Breakpoint, error) { return filament.BreakpointMd, nil })
			case "alignment callback":
				flex.Alignment(func(*filament.Context) (filament.Alignment, error) { return filament.AlignmentCenter, nil })
			case "vertical callback":
				flex.VerticalAlignment(func(*filament.Context) (filament.VerticalAlignment, error) { return filament.VerticalAlignmentEnd, nil })
			case "field growth callback":
				field.Grow(func(*filament.Context) (bool, error) { return true, nil })
			case "component growth callback":
				section.Grow(func(*filament.Context) (bool, error) { return true, nil })
			}
			response := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewRepeater("projects").DefaultItems(0).Schema([]filament.Component{flex}),
			})).Get(editPage).AssertOK()
			mode := "existing"
			if setting == "fixed" || setting == "expression" {
				mode = "create"
				response.AssertProp("page.schema.0.props.localItems.schema.0.schema.0.schema.0.schema.0.growWhen.filled.state", "projects.__fi__.name")
			}
			response.AssertProp("page.schema.0.props.localItems.fields.projects.mode", mode)
		})
	}
}

func TestFlexRejectsInvalidTypedChoicesIncludingUnusedExpressionBranches(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*schemas.Flex) *schemas.Flex
	}{
		{"breakpoint", func(flex *schemas.Flex) *schemas.Flex { return flex.From(filament.Breakpoint("xs")) }},
		{"alignment", func(flex *schemas.Flex) *schemas.Flex { return flex.Alignment(filament.Alignment("invalid")) }},
		{"vertical alignment", func(flex *schemas.Flex) *schemas.Flex {
			return flex.VerticalAlignment(filament.VerticalAlignment("invalid"))
		}},
		{"breakpoint callback", func(flex *schemas.Flex) *schemas.Flex {
			return flex.From(func(*filament.Context) (filament.Breakpoint, error) { return "xs", nil })
		}},
		{"unused breakpoint branch", func(flex *schemas.Flex) *schemas.Flex {
			return flex.From(filament.When(filament.Value(true).IsTrue(), filament.BreakpointMd, filament.Breakpoint("xs")))
		}},
		{"unused alignment branch", func(flex *schemas.Flex) *schemas.Flex {
			return flex.Alignment(filament.When(filament.Value(true).IsTrue(), filament.AlignmentStart, filament.Alignment("invalid")))
		}},
		{"unused vertical branch", func(flex *schemas.Flex) *schemas.Flex {
			return flex.VerticalAlignment(filament.When(filament.Value(true).IsTrue(), filament.VerticalAlignmentStart, filament.VerticalAlignment("invalid")))
		}},
	} {
		t.Run(test.name, func(t *testing.T) {
			newPage(t, test.configure(schemas.NewFlex([]string{}))).Get(editPage).AssertInternalServerError()
		})
	}
}

func TestFlexBreakpointsSerializeNamedConstants(t *testing.T) {
	for _, test := range []struct {
		breakpoint filament.Breakpoint
		want       string
	}{
		{filament.BreakpointDefault, "default"},
		{filament.BreakpointSm, "sm"},
		{filament.BreakpointMd, "md"},
		{filament.BreakpointLg, "lg"},
		{filament.BreakpointXl, "xl"},
		{filament.BreakpointTwoXl, "2xl"},
	} {
		t.Run(test.want, func(t *testing.T) {
			newPage(t, schemas.NewFlex([]string{"Project"}).From(test.breakpoint)).
				Get(editPage).AssertOK().AssertProp("page.schema.0.props.from", test.want)
		})
	}
}
