package filament_test

import (
	"errors"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/web"
)

type brandPalette struct{ *infolists.ColorEntry }

var (
	_ filament.Component = (*brandPalette)(nil)
	_ filament.Renderer  = (*brandPalette)(nil)
)

func (p *brandPalette) Node() filament.Node { return filament.Node{Type: "brand-palette"} }

func (p *brandPalette) Render(ctx *filament.Context) (filament.Node, error) {
	node, err := p.ColorEntry.Render(ctx)
	node.Type = p.Node().Type

	return node, err
}

func TestACustomColorEntryKeepsTypedSwatchesAndOneLinkForThePalette(t *testing.T) {
	const accent localizedStatus = " #123ABC "
	entry := infolists.NewColorEntryFromAttribute(invoiceStatus).
		Subject(filament.NewMapSubject(map[string]any{"status": []any{new(accent), (*string)(nil), new(" "), entryStatus("var(--color)")}})).
		URL(func(ctx *filament.Context) (string, error) {
			colors, ok := ctx.EntryState().([]any)
			if !ok || len(colors) != 4 || colors[0] != accent || colors[1] != nil || colors[2] != " " {
				return "", errors.New("expected the whole palette")
			}

			return "/theme", nil
		}).
		Copyable(func(ctx *filament.Context) (bool, error) { return ctx.EntryState() == accent, nil }).
		CopyableState(func(ctx *filament.Context) (string, error) { return string(ctx.EntryState().(localizedStatus)), nil }).
		CopyMessage(func(ctx *filament.Context) (string, error) {
			return "Copied" + string(ctx.EntryState().(localizedStatus)), nil
		})
	newPage(t, &brandPalette{entry}).Get(editPage).AssertOK().
		AssertProp("page.schema.0.type", "brand-palette").
		AssertProp("page.schema.0.props.label", "Payment status").
		AssertProp("page.schema.0.props.url", "/theme").
		AssertProp("page.schema.0.props.items.0.state", string(accent)).
		AssertProp("page.schema.0.props.items.0.copyableState", string(accent)).
		AssertProp("page.schema.0.props.items.0.copyMessage", "Copied"+string(accent)).
		AssertProp("page.schema.0.props.items.3.state", "var(--color)").
		AssertPropMissing("page.schema.0.props.items.3.copyableState").
		AssertPropMissing("page.schema.0.props.items.3.copyMessage")
}

func TestColorEntriesRestoreLiveDefaultsAndLocalizeCopyExpressionsPerRequest(t *testing.T) {
	filled := filament.State("color").IsFilled()
	unused := func(*filament.Context) (string, error) { return "", errors.New("removed callback") }
	page := filament.NewPage("edit").Content(filament.NewSchema(forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("color"),
		infolists.NewColorEntry("color").Default([]string{"#fff"}).Default("#111").Separator(unused).Separator("").
			Copyable(filled).CopyableState(unused).WithoutCopyableState().CopyMessage(filament.When(filled, "Done", " ")),
		infolists.NewColorEntry("color").Default([1]string{"#fff"}).Copyable(true).CopyableState("").
			Action(actions.NewAction("edit")),
		infolists.NewColorEntry("color").State(filament.When(filled, "#333", "#111|#222")).
			Separator(func(*filament.Context) (string, error) { return "|", nil }),
		infolists.NewColorEntry("color").Separator("|"),
	).FromState(true))))
	client := newClient(t, filament.NewPanel("admin").Middleware(web.MiddlewareFunc(requestLocale)).Pages(page))
	const schema = "page.schema.0.schema."
	for _, test := range []struct{ locale, copied string }{{"ar", "تم النسخ"}, {"en", "Copied"}} {
		client.WithHeader("X-Locale", test.locale).Get(editPage).AssertOK().
			AssertProp(schema+"1.expressions.state", stateEntryRule("color", "#111")).
			AssertProp(schema+"1.props.copyMessage", test.copied).
			AssertProp(schema+"1.expressions.copyMessage.if.2.value", test.copied).
			AssertPropMissing(schema+"1.props.copyableState").
			AssertPropMissing(schema+"2.expressions.state").
			AssertProp(schema+"2.props.items.0.copyableState", "").
			AssertProp(schema+"2.props.items.0.copyMessage", test.copied).
			AssertProp(schema+"2.schema.0.schema.0.key", "form.color.@action.edit").
			AssertProp(schema+"3.props.items.1.state", "#222").
			AssertPropMissing(schema + "3.expressions.state").
			AssertPropMissing(schema + "4.expressions.state")
	}
}
