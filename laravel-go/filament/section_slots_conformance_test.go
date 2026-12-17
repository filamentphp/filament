package filament_test

import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func sectionLabelsConformancePage() *filament.Page {
	return filament.NewPage("section-labels").Content([]filament.Component{recordingConformanceForm("labels",
		forms.NewTextInput("mode"),
		schemas.NewSection("Absent").Key("absent").
			AfterLabel([]filament.Component{forms.NewTextInput("missing").Required(true)}).
			BeforeLabel([]filament.Component{forms.NewTextInput("kept").Default("Server").SubmittedWhenHidden(true)}),
		schemas.NewSection("Blank").Key("blank").Label("   ").
			BeforeLabel([]filament.Component{forms.NewTextInput("blank").Required(true)}).
			AboveContent([]filament.Component{forms.NewTextInput("other").Required(true)}),
		schemas.NewSection("Callback").Key("callback").StatePath("details").
			BeforeLabel([]filament.Component{forms.NewTextInput("name").Required(true)}).
			Label(func(ctx *filament.Context) (string, error) {
				if ctx.String("mode") == "show" {
					return "Name", nil
				}

				return "", nil
			}),
		schemas.NewSection("Expression").Key("expression").StatePath("shipping").
			Label(filament.When(filament.State("mode").Is("show"), "Address", " ")).
			AfterLabel([]filament.Component{forms.NewTextInput("street").Required(true)}),
		schemas.NewSection("Visible").Key("visible").Label("0").
			AfterLabel([]filament.Component{forms.NewTextInput("code").Required(true)}),
	)})
}

func sectionSlotsConformancePage() *filament.Page {
	tool := func() filament.Component {
		return newConformanceSlotTool()
	}

	return filament.NewPage("section-slots").Content([]filament.Component{recordingConformanceForm("slots",
		schemas.NewSection("Billing").Key("billing").StatePath("billing").
			AfterStateUpdated(func(ctx *filament.Context) error { ctx.Set("event", ctx.Get("billing.afterHeader.echo")); return nil }).
			AfterHeader(func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("replaced slot evaluated")
			}).
			AfterHeader(func(ctx *filament.Context) (*filament.Schema, error) {
				var children []filament.Component
				if ctx.String("mode") != "empty" {
					children = []filament.Component{
						forms.NewTextInput("note").Default("Header").Required(true).Live(true).PartiallyRenderAfterStateUpdated(true).
							AfterStateUpdated(func(ctx *filament.Context) error { ctx.Set("echo", "Seen "+ctx.String("note")); return nil }),
						forms.NewTextInput("echo"), tool(),
						schemas.NewText("Plan").Content(func(ctx *filament.Context) (string, error) { return "Plan: " + ctx.String("../mode"), nil }).Key("status"),
					}
				}

				return filament.NewSchema(children...).Columns(2), nil
			}).
			Footer([]filament.Component{forms.NewTextInput("note").Default("Footer").Required(true), tool()}).
			Schema([]filament.Component{forms.NewTextInput("mode").Default("monthly").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"afterHeader"})}),
		forms.NewTextInput("event"),
		forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{
			schemas.NewSection("Row").Key("card").
				AfterHeader(filament.Start([]filament.Component{
					forms.NewTextInput("note").Default("Row"),
					tool(),
					actions.NewAction("copy").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Set("../label", ctx.Get("note"))

						return nil, nil
					})),
				})).
				Footer(filament.Between([]filament.Component{
					schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("../label"), nil }),
					actions.NewActionGroup("tools").Actions([]filament.Component{
						actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) ([]any, error) {
							return []any{ctx.ItemKey(), ctx.ItemIndex(), ctx.Get("../label")}, nil
						})),
						actions.NewAction("save").Submit(),
					}),
				})).
				Schema([]filament.Component{forms.NewTextInput("label")}),
		}),
		schemas.NewSection("Hidden").Key("secret").Hidden(true).
			AfterHeader(func(*filament.Context) ([]filament.Component, error) { return nil, errors.New("hidden slot evaluated") }).Footer([]filament.Component{tool()}),
		newConformanceSlotCard().Key("custom").Slot("afterHeader", filament.Center([]filament.Component{
			schemas.NewText("Custom summary"), actions.NewAction("help").URL("/help"),
		})),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"rows": map[string]any{"i1": map[string]any{"label": "First"}}}, nil
	})})
}

type conformanceSlotTool struct {
	filament.ComponentBase[*conformanceSlotTool]
}

func newConformanceSlotTool() *conformanceSlotTool {
	component := &conformanceSlotTool{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component.Key("tool")
}

func (*conformanceSlotTool) Node() filament.Node { return filament.Node{Type: "tool"} }
func (*conformanceSlotTool) Methods() map[string]filament.Method {
	return map[string]filament.Method{"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return ctx.Get("note"), nil })}
}

type conformanceSlotCard struct {
	filament.ComponentBase[*conformanceSlotCard]
}

func newConformanceSlotCard() *conformanceSlotCard {
	component := &conformanceSlotCard{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (*conformanceSlotCard) Node() filament.Node {
	return filament.Node{Type: "section", Props: map[string]any{"heading": "Custom", "description": nil}}
}
