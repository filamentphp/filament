package filamentlaravel_test

import (
	"errors"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestAFilledIntegerIDReachesASelectAsAString(t *testing.T) {
	type project struct {
		Owner int64 `json:"owner"`
	}

	// 2^53 + 1 loses its last digit as a float64.
	const owner = "9007199254740993"

	var submitted filamentlaravel.FormState

	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) { return project{Owner: 9007199254740993}, nil }).
		SubmitUsing(func(_ *filamentlaravel.Context, values filamentlaravel.FormState) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewSelect("owner").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption(owner, "Ada Lovelace")})}))

	response := client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"owner": owner}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{owner: "Ada Lovelace"})

	assertSubmitted(t, submit(client, response.Prop[map[string]any]("page.schema.0.props.state")))

	if submitted.String("owner") != owner {
		t.Fatalf("submitted %v, want the owner %s", submitted, owner)
	}
}

func fillForm(fill func(*filamentlaravel.Context) (any, error)) *filamentlaravel.Form {
	return filamentlaravel.NewForm("form").FillUsing(fill).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("name").Default("Untitled"),
		filamentlaravel.NewTextInput("code"),
		filamentlaravel.NewSelect("status").Default("draft").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("draft", "Draft")}),
		filamentlaravel.NewSelect("tags").Multiple(true),
	})
}

func TestFieldsWithoutAFilledValueUseTheirDefaults(t *testing.T) {
	defaults := map[string]any{"name": "Untitled", "code": "", "status": "draft", "tags": []any{}}

	newPage(t, fillForm(nil)).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)

	newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) { return map[string]any{"other": "x"}, nil })).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)

	// A nil fill, such as a missing record, fills nothing.
	newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) { return nil, nil })).
		Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", defaults)
}

func TestAFilledNullStaysNullExceptForAMultipleSelect(t *testing.T) {
	client := newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) {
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
			newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) { return value, nil })).
				Get(editPage).AssertInternalServerError()
		})
	}

	newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) { return nil, errors.New("the database is down") })).
		Get(editPage).AssertInternalServerError()
}

func TestFilledValuesBecomeTheTypesTheFrontendSends(t *testing.T) {
	type record struct {
		Name   int64   `json:"name"`
		Code   bool    `json:"code"`
		Status float64 `json:"status"`
		Tags   []any   `json:"tags"`
	}

	newPage(t, fillForm(func(*filamentlaravel.Context) (any, error) {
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
