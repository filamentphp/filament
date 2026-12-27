package filament_test

import (
	"errors"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func TestAFilledIntegerIDReachesASelectAsAString(t *testing.T) {
	type project struct {
		Owner int64 `json:"owner"`
	}

	// 2^53 + 1 loses its last digit as a float64.
	const owner = "9007199254740993"

	var submitted map[string]any

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (project, error) { return project{Owner: 9007199254740993}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{forms.NewSelect("owner").Options([]forms.SelectOption{forms.NewSelectOption(owner, "Ada Lovelace")})}))

	response := client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"owner": owner}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{owner: "Ada Lovelace"})

	assertSubmitted(t, submit(client, response.Prop[map[string]any]("page.schema.0.props.state")))

	if submitted["owner"] != owner {
		t.Fatalf("submitted %v, want the owner %s", submitted, owner)
	}
}

func TestTypedFillCallbacksCanBeCleared(t *testing.T) {
	form := forms.NewForm("form").FillUsing(func(*filament.Context) (map[string]string, error) {
		return map[string]string{"name": "Loaded"}, nil
	}).FillUsing[map[string]string](nil)
	transform := func(*filament.Context, any) (string, error) { return "Updated", nil }
	newPage(t, form.Schema([]filament.Component{
		forms.NewTextInput("name").Default("Default").FillUsing(transform).FillUsing[string](nil),
		forms.NewTextInput("code").Default("Original").FillUsing(transform),
	})).Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"name": "Default", "code": "Updated"})
}

func fillForm(fill func(*filament.Context) (any, error)) *forms.Form {
	return forms.NewForm("form").FillUsing(fill).Schema([]filament.Component{
		forms.NewTextInput("name").Default("Untitled"),
		forms.NewTextInput("code"),
		forms.NewSelect("status").Default("draft").Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft")}),
		forms.NewSelect("tags").Multiple(true),
	})
}

func TestFieldsWithoutAFilledValueUseTheirDefaults(t *testing.T) {
	defaults := map[string]any{"name": "Untitled", "code": "", "status": "draft", "tags": []any{}}

	newPage(t, fillForm(nil)).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)

	newPage(t, fillForm(func(*filament.Context) (any, error) { return map[string]any{"other": "x"}, nil })).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)

	// A nil fill, such as a missing record, fills nothing.
	newPage(t, fillForm(func(*filament.Context) (any, error) { return nil, nil })).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)
}

func TestProtectedItemDefaultsReadTheSettledProtectedValuesBeforeHooks(t *testing.T) {
	for _, method := range []string{"afterStateUpdated", "submit"} {
		t.Run(method, func(t *testing.T) {
			var submitted map[string]any

			client := newPage(t, recordingForm(&submitted).
				FillUsing(func(*filament.Context) (any, error) {
					return map[string]any{"gate": "ready", "plan": "server"}, nil
				}).Schema([]filament.Component{
				forms.NewTextInput("gate").Hidden(true).SubmittedWhenHidden(true),
				forms.NewTextInput("plan").SubmittedWhenDisabled(true).Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.String("gate") == "ready", nil
				}),
				forms.NewTextInput("helper").Default(func(ctx *filament.Context) (string, error) {
					return ctx.String("plan"), nil
				}),
				forms.NewRepeater("items").DefaultItems(0).Schema([]filament.Component{
					forms.NewTextInput("code").Disabled(true).SubmittedWhenDisabled(true).
						Default(func(ctx *filament.Context) (string, error) {
							return "from-" + ctx.String("../../helper"), nil
						}).FillUsing(func(_ *filament.Context, value any) (any, error) {
						return value.(string) + "-filled", nil
					}),
				}),
				forms.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("seen", ctx.String("items.n1.code"))

					return nil
				}),
				forms.NewTextInput("seen"),
			}))

			response := client.PostJSON(methodsURL, map[string]any{
				"component": "form",
				"method":    method,
				"updated":   []string{"trigger"},
				"state":     map[string]any{"gate": "forged", "plan": "forged", "trigger": "go", "items": []string{"n1"}},
			}).AssertOK().
				AssertJSONPath("state", map[string]any{"helper": "server", "items.n1.code": "from-server-filled", "seen": "from-server-filled"})

			if method == "submit" {
				assertSubmitted(t, response)
				assertJSONEqual(t, submitted, map[string]any{
					"gate": "ready", "plan": "server", "helper": "server", "trigger": "go", "seen": "from-server-filled",
					"items": []any{map[string]any{"code": "from-server-filled"}},
				})
			}
		})
	}
}

func TestAFilledNullStaysNullExceptForAMultipleSelect(t *testing.T) {
	client := newPage(t, fillForm(func(*filament.Context) (any, error) {
		return map[string]any{"name": nil, "status": nil, "tags": nil}, nil
	}))

	response := client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"name": nil, "code": "", "status": nil, "tags": []any{}})

	// The unchanged values submit, so a record with no tags can be saved as it is.
	assertSubmitted(t, submit(client, response.Prop[map[string]any]("page.schema.0.props.state")))
}

func TestAFillThatIsntAnObjectFailsThePage(t *testing.T) {
	for name, value := range map[string]any{"list": []string{"a"}, "text": "a", "number": 1} {
		t.Run(name, func(t *testing.T) {
			newPage(t, fillForm(func(*filament.Context) (any, error) { return value, nil })).
				Get(editPage).AssertInternalServerError()
		})
	}

	newPage(t, fillForm(func(*filament.Context) (any, error) { return nil, errors.New("the database is down") })).
		Get(editPage).AssertInternalServerError()
}

func TestFilledValuesBecomeTheTypesTheFrontendSends(t *testing.T) {
	type record struct {
		Name   int64   `json:"name"`
		Code   bool    `json:"code"`
		Status float64 `json:"status"`
		Tags   []any   `json:"tags"`
	}

	newPage(t, fillForm(func(*filament.Context) (any, error) {
		return record{Name: 42, Code: true, Status: 1.5, Tags: []any{7, true, "news", nil}}, nil
	})).
		Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{
			"name":   "42",
			"code":   "true",
			"status": "1.5",
			"tags":   []any{"7", "true", "news", nil},
		})
}
