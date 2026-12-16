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
	client := newPage(t, forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("plain").InlineLabel(false),
	).InlineLabel(true)))

	response := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.0.schema")
	for _, prop := range []string{"hint", "hintIcon", "hintIconTooltip", "hintColor", "hiddenLabel", "inlineLabel", "autofocus", "markedAsRequired", "extraAttributes", "extraFieldWrapperAttributes"} {
		response.AssertPropMissing("page.schema.0.schema.0.props." + prop)
	}
}

func TestIDsReplaceEarlierSettingsAndApplyToCustomFieldsAndComponents(t *testing.T) {
	replaced := func(*filament.Context) (string, error) {
		t.Fatal("an overridden ID callback ran")
		return "", nil
	}
	client := newPage(t, forms.NewForm("form").ID(replaced).WithoutID().ID("billing").Schema([]filament.Component{
		newRating("score").ID(replaced).ID("\x00<>\"'`\x1f\x7f score-東京:\t1").ExtraAttributes(map[string]string{"id": "outer"}),
		newCard().ID("initial").ID(func(ctx *filament.Context) (string, error) { return "preview-" + ctx.String("name"), nil }),
		forms.NewTextInput("name").Default("Ada").ExtraInputAttributes(map[string]string{"id": "original"}).ID(replaced).WithoutID(),
		forms.NewTextInput("blank").ID(" <>\n"),
		newCard().ID(replaced).WithoutID(),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.extraAttributes.id", "billing").
		AssertProp("page.schema.0.schema.0.props.extraInputAttributes.id", "score-東京:1").
		AssertProp("page.schema.0.schema.0.props.extraAttributes.id", "outer").
		AssertProp("page.schema.0.schema.1.props.extraAttributes.id", "preview-Ada").
		AssertProp("page.schema.0.schema.2.props.extraInputAttributes.id", "original").
		AssertPropMissing("page.schema.0.schema.3.props.extraInputAttributes").
		AssertPropMissing("page.schema.0.schema.4.props.extraAttributes")
}

func TestAlignedSlotSchemasPreserveTheOriginalLayoutAndAcceptDynamicContent(t *testing.T) {
	shared := filament.Start("Original").Dense(true)
	centered := filament.Center(shared)
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").Default("Ada").
			AfterLabel(shared).
			BeforeContent(centered).
			BelowContent(func(ctx *filament.Context) (*filament.Schema, error) {
				return filament.End(ctx.String("name")), nil
			}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schemaLayout", map[string]any{"alignment": "start", "gap": "compact"}).
		AssertProp("page.schema.0.schema.0.schema.1.schemaLayout", map[string]any{"alignment": "center", "gap": "compact"}).
		AssertProp("page.schema.0.schema.0.schema.2.schemaLayout.alignment", "end").
		AssertProp("page.schema.0.schema.0.schema.2.schema.0.props.content", "Ada")
}

func TestTextInAContentSlotRendersAsTextAndAWithoutMethodRemovesASlot(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").
			AfterLabel("Removed").
			AboveLabel("Above").
			WithoutAfterLabel(),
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

func TestARepeaterSlotRestoresSiblingValuesWhileTheAddActionReadsTheCollection(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"team": map[string]any{"code": "Server", "members": map[string]any{"first": map[string]any{"name": "Ada", "_record": 17}}}}, nil
	}).Schema([]filament.Component{
		schemas.NewSection("Team").StatePath("team").Schema([]filament.Component{
			forms.NewRepeater("members").RecordIdentity(true).Schema([]filament.Component{forms.NewTextInput("name")}).
				BelowContent([]filament.Component{forms.NewTextInput("code").Disabled(true)}).
				HintAction(actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) { return ctx.Get("code"), nil }))).
				AddAction(func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
					return action.Label("Add after " + ctx.String("first.name")).Trigger(schemas.NewButton().Badge(func(ctx *filament.Context) (string, error) {
						return ctx.String("first.name"), nil
					})), nil
				}),
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.2.schema.0.props.label", "Add after Ada").
		AssertProp("page.schema.0.schema.0.schema.0.schema.2.schema.0.props.badge", "Ada")
	client.PostJSON(methodsURL, call("form.members.@hintActions.inspect", "action", nil, map[string]any{
		"team.code": "Edited", "team.members": []string{"first"}, "team.members.first.name": "Ada", "team.members.first._record": 17,
	})).AssertOK().AssertJSONPath("result", "Server")
}

func TestASlotEditBubblesWhenAnEarlierChangeEnabledItsOwnerAfterItsDirectHookWasSkipped(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").Disabled(filament.State("enabled").IsBlank()).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("log", ctx.String("log")+"name;")

			return nil
		}).BelowContent([]filament.Component{forms.NewTextInput("alias")}),
		forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("enabled", "yes")

			return nil
		}),
		forms.NewTextInput("enabled"),
		forms.NewTextInput("log"),
	}))
	request := update("name", map[string]any{"name": "Ada", "trigger": "enable", "alias": "A", "enabled": "", "log": ""})
	request["updated"] = []string{"name", "trigger", "alias"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.log", "name;")
}

func TestASlotEditDoesNotRepeatTheOwnerHookWhenItAddsAnEarlierSibling(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Contact").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			var fields []filament.Component
			if ctx.String("log") != "" {
				fields = append(fields, schemas.NewText("Edited"))
			}
			owner := forms.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("log", ctx.String("log")+"name;")

				return nil
			}).BelowContent([]filament.Component{forms.NewTextInput("alias")})

			return append(fields, owner), nil
		}),
		forms.NewTextInput("log"),
	}))
	request := update("name", map[string]any{"name": "Ada", "alias": "A", "log": ""})
	request["updated"] = []string{"name", "alias"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.log", "name;")
}

func TestASlotCannotOptBackIntoSubmissionOrValidationWhenItsOwnerIsSkipped(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("locked").Disabled(true).BelowContent([]filament.Component{
			forms.NewTextInput("code").SubmittedWhenDisabled(true).Default("Trusted"),
		}),
		forms.NewTextInput("hidden").Hidden(true).AfterLabel([]filament.Component{
			forms.NewTextInput("secret").SubmittedWhenHidden(true).Default("Hidden"),
		}),
		forms.NewTextInput("draft").Submitted(false).Validated(false).BelowContent([]filament.Component{
			forms.NewTextInput("alias").Required(true),
		}),
		forms.NewTextInput("title"),
	}))
	assertSubmitted(t, submit(client, map[string]any{"code": "Edited", "secret": "Edited", "alias": "", "title": "Published"}))
	assertJSONEqual(t, submitted, map[string]any{"title": "Published"})
}

func TestASlotWriteRunsTheOwnerHookSeparatelyFromADirectEdit(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("log", ctx.String("log")+ctx.String("name")+";")

			return nil
		}).BelowContent([]filament.Component{
			forms.NewTextInput("alias"),
			actions.NewAction("copy").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Set("name", ctx.Get("alias"))

				return nil, nil
			})),
		}),
		forms.NewTextInput("log"),
	}))
	request := call("form.name.@belowContent.copy", "action", nil, map[string]any{"name": "Ada", "alias": "A", "log": ""})
	request["updated"] = []string{"name", "alias"}
	request["old"] = map[string]any{"name": "", "alias": ""}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.log", "Ada;A;")
}

func TestSlotWritesRejectAChangedRowIdentityAfterPendingHooks(t *testing.T) {
	copyName := filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		ctx.Set("name", ctx.Get("alias"))

		return nil, nil
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").RecordIdentity(true).Schema([]filament.Component{
			forms.NewTextInput("name").BelowContent([]filament.Component{
				forms.NewTextInput("alias").AfterStateUpdated(func(ctx *filament.Context) error { ctx.Set("_record", 42); return nil }),
				newConformanceNode("tool", "tool", map[string]filament.Method{"copy": copyName}),
				actions.NewAction("copy").Action(copyName),
			}),
		}),
	}))
	for component, method := range map[string]string{"tool": "copy", "copy": "action"} {
		request := call("form.members.same.name.@belowContent."+component, method, nil, map[string]any{
			"members": []string{"same"}, "members.same._record": 17, "members.same.name": "Ada", "members.same.alias": "A",
		})
		request["updated"] = []string{"members.same.alias"}
		request["old"] = map[string]any{"members.same.alias": ""}
		client.PostJSON(methodsURL, request).AssertUnprocessable().AssertInvalid("arguments")
	}
}
