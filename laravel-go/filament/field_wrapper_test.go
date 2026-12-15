package filament_test

import (
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestAFieldWithoutWrapperSettingsSendsNoneOfThem(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema([]filament.Component{
		forms.NewTextInput("plain").InlineLabel(false),
	}).InlineLabel(true)))

	response := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.0.schema")
	for _, prop := range []string{"hint", "hintIcon", "hintIconTooltip", "hintColor", "hiddenLabel", "inlineLabel", "autofocus", "markedAsRequired", "extraAttributes", "extraFieldWrapperAttributes"} {
		response.AssertPropMissing("page.schema.0.schema.0.props." + prop)
	}
}

func TestTextInAContentSlotRendersAsTextAndNilRemovesASlot(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").
			AfterLabel("Removed").
			AboveLabel("Above").
			AfterLabel([]filament.Component(nil)),
		schemas.NewText("Above"),
	}))

	page := client.WithHeader("X-Inertia", "true").Get(editPage).AssertOK().JSON[map[string]any]()["props"].(map[string]any)["page"].(map[string]any)
	form := page["schema"].([]any)[0].(map[string]any)["schema"].([]any)
	slots := form[0].(map[string]any)["schema"].([]any)
	if len(slots) != 1 || slots[0].(map[string]any)["key"] != "form.name.@aboveLabel" {
		t.Fatalf("got the slots %v, want only form.name.@aboveLabel", slots)
	}
	if diff := gocmp.Diff(form[1], slots[0].(map[string]any)["schema"].([]any)[0]); diff != "" {
		t.Fatalf("slot text differs from a Text component (-want +got):\n%s", diff)
	}
}

func TestAHintActionInsideARepeaterItemReadsTheItem(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("rows").Schema([]filament.Component{
			forms.NewTextInput("label").HintAction(actions.NewAction("which").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				return ctx.ItemKey() + ":" + ctx.String("label"), nil
			}))),
		}),
	}))

	client.PostJSON(methodsURL, call("form.rows.i1.label.@hintActions.which", "action", map[string]any{}, map[string]any{"rows": []any{"i1"}, "rows.i1.label": "First"})).
		AssertOK().AssertJSONPath("result", "i1:First")
}
