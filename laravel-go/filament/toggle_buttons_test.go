package filament_test

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/lang"
)

type togglePriority int

const (
	togglePriorityLow togglePriority = iota
	togglePriorityHigh
	togglePriorityUrgent
)

func (p togglePriority) Label() string {
	return [...]string{"Low", "High", "Urgent!"}[p]
}

func (p togglePriority) Color() filament.Color {
	if p == togglePriorityLow {
		return filament.ColorGray
	}

	return filament.ColorDanger
}

func (p togglePriority) Icon() string {
	if p == togglePriorityUrgent {
		return filament.HeroiconOutlinedFire
	}

	return ""
}

func TestToggleButtonsSubmitFalseZeroAndEnumConstantsFromSingleAndMultipleChoicesWithTheirOwnTypes(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"liked": false, "tags": []any{0, "php"}, "priorities": []any{togglePriorityLow}}, nil
	}).Schema([]filament.Component{
		forms.NewToggleButtons("liked").Boolean().Required(true),
		forms.NewToggleButtons("level").Options([][2]string{{"0", "Normal"}, {"1", "High"}}).Default("0"),
		forms.NewToggleButtons("tags").Multiple(true).Options([]forms.SelectOption{
			forms.NewSelectOption(0, "None"), forms.NewSelectOption("php", "PHP"), forms.NewSelectOption("go", "Go"),
		}),
		forms.NewToggleButtons("priorities").Multiple(true).Options(forms.SelectOptions(togglePriorityLow, togglePriorityHigh, togglePriorityUrgent)),
		forms.NewToggleButtons("optional").Multiple(true).Options([][2]string{{"a", "A"}}),
		forms.NewToggleButtons("picked").Multiple(true).Options([][2]string{{"a", "A"}, {"b", "B"}}).Default([]string{"b"}),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"liked": "0", "level": "0", "tags": []string{"0", "php"}, "priorities": []string{"0"}, "optional": []string{}, "picked": []string{"b"}}).
		AssertProp("page.schema.0.schema.0.type", "toggle-buttons").
		AssertProp("page.schema.0.schema.0.props.multiple", false).
		AssertProp("page.schema.0.schema.2.props.multiple", true)

	assertSubmitted(t, submit(client, map[string]any{"liked": "0", "level": "0", "tags": []string{"go", "0"}, "priorities": []string{"2", "0"}, "optional": []string{}, "picked": []string{"b", "a"}}))
	want := map[string]any{
		"liked":      false,
		"level":      "0",
		"tags":       []any{"go", 0},
		"priorities": []any{togglePriorityUrgent, togglePriorityLow},
		"optional":   []any{},
		"picked":     []any{"b", "a"},
	}
	if diff := gocmp.Diff(want, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestToggleButtonsRejectValuesThatAreNotEnabledOptionsEvenWithStylingOrAMissingButton(t *testing.T) {
	rust := forms.NewSelectOption("rust", "Rust")
	rust.Disabled = true
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("plan").Default("free"),
		forms.NewToggleButtons("status").
			Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
				if ctx.String("plan") == "free" {
					return []forms.SelectOption{forms.NewSelectOption("draft", "Draft")}, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("published", "Published"), forms.NewSelectOption("archived", "Archived")}, nil
			}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "archived", nil }).
			Colors(map[string]filament.Color{"secret": filament.ColorDanger}).
			Tooltips(map[string]string{"archived": "Archived posts can’t be chosen."}),
		forms.NewToggleButtons("tags").Multiple(true).Options([]forms.SelectOption{forms.NewSelectOption("php", "PHP"), forms.NewSelectOption("go", "Go"), rust}),
	}))

	for _, state := range []map[string]any{
		{"status": "published", "tags": []string{}},
		{"status": "archived", "tags": []string{}},
		{"status": "secret", "tags": []string{}},
		{"status": []string{"draft"}, "tags": []string{}},
		{"status": nil, "tags": []string{"php", "php"}},
		{"status": nil, "tags": []string{"rust"}},
		{"status": nil, "tags": "php"},
		{"status": nil, "tags": []string{"php", "go", "unknown"}},
	} {
		key := "tags"
		if state["status"] != nil {
			key = "status"
		}
		state["plan"] = "free"
		errors := assertErrors(t, submit(client, state), key)
		if want := "The selected " + key + " is invalid."; errors[key] != want {
			t.Errorf("got %v for %v, want %q", errors[key], state, want)
		}
	}
	assertSubmitted(t, submit(client, map[string]any{"plan": "pro", "status": "published", "tags": []string{"go", "php"}}))
}

func TestARequiredMultipleToggleButtonsChoiceMayBeEmptyWhileEditingButFailsOnSubmit(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewToggleButtons("tags").Multiple(true).Required(true).Options([][2]string{{"php", "PHP"}, {"go", "Go"}}).Live(true),
		forms.NewToggleButtons("status").Required(true).Options([][2]string{{"draft", "Draft"}}),
	}))
	state := map[string]any{"tags": []string{}, "status": nil}

	client.PostJSON(methodsURL, update("tags", state)).AssertOK().AssertJSONMissingPath("errors")
	errors := assertErrors(t, submit(client, state), "tags", "status")
	if diff := gocmp.Diff(map[string]any{"tags": "The tags field is required.", "status": "The status field is required."}, errors); diff != "" {
		t.Errorf("errors (-want +got):\n%s", diff)
	}
}

func TestToggleButtonsSendColorsIconsAndLabelsFromEnumsAndBooleanWhichNonemptySettingsReplace(t *testing.T) {
	priorities := forms.SelectOptions(togglePriorityLow, togglePriorityHigh, togglePriorityUrgent)
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewToggleButtons("priority").Options(priorities),
		forms.NewToggleButtons("override").Options(priorities).
			Colors(map[string]filament.Color{"0": filament.ColorInfo}).
			Icons(func(*filament.Context) (map[string]string, error) {
				return map[string]string{"1": filament.HeroiconOutlinedArrowUp}, nil
			}),
		forms.NewToggleButtons("reset").Options(priorities).Colors(map[string]filament.Color{"0": filament.ColorInfo}).Colors(map[string]filament.Color{}),
		forms.NewToggleButtons("liked").Boolean().BooleanTrueLabel("Absolutely!"),
		forms.NewToggleButtons("feedback").Boolean().Colors(map[string]filament.Color{"1": filament.ColorPrimary}).Icons(map[string]string{}),
	}))

	const field = "page.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp(field+"0.props.options", []forms.SelectOption{forms.NewSelectOption("0", "Low"), forms.NewSelectOption("1", "High"), forms.NewSelectOption("2", "Urgent!")}).
		AssertProp(field+"0.props.colors", map[string]string{"0": "gray", "1": "danger", "2": "danger"}).
		AssertProp(field+"0.props.icons", map[string]string{"2": "heroicon-o-fire"}).
		AssertProp(field+"1.props.colors", map[string]string{"0": "info"}).
		AssertProp(field+"1.props.icons", map[string]string{"1": "heroicon-o-arrow-up"}).
		AssertProp(field+"3.props.options", []forms.SelectOption{forms.NewSelectOption("1", "Absolutely!"), forms.NewSelectOption("0", "No")}).
		AssertProp(field+"3.props.colors", map[string]string{"1": "success", "0": "danger"}).
		AssertProp(field+"3.props.icons", map[string]string{"1": "forms::components.toggle-buttons.boolean.true", "0": "forms::components.toggle-buttons.boolean.false"}).
		AssertProp(field+"4.props.colors", map[string]string{"1": "primary"}).
		AssertProp(field+"4.props.icons", map[string]string{}).
		AssertProp(field+"2.props.colors", map[string]string{"0": "gray", "1": "danger", "2": "danger"})

	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).Get(editPage).AssertOK().
		AssertProp(field+"4.props.options", []forms.SelectOption{forms.NewSelectOption("1", "نعم"), forms.NewSelectOption("0", "لا")})
}

func TestToggleButtonsSendLayoutSizeAndTooltipSettingsAndTheirDefaults(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewToggleButtons("plain").Options([][2]string{{"a", "A"}}),
		forms.NewToggleButtons("styled").Options([][2]string{{"a", "A"}, {"b", "B"}}).
			Grouped(true).
			Inline(true).
			FullWidth(true).
			HiddenButtonLabels(true).
			Size(filament.SizeSmall).
			Tooltips(map[string]string{"b": "Second", "a": ""}).
			Columns(filament.Columns{"default": 1, "md": 2}).
			GridDirection(filament.GridDirectionRow),
		forms.NewToggleButtons("reset").Options([][2]string{{"a", "A"}}).Size(filament.SizeLarge).Size(filament.SizeMedium).Grouped(true).Grouped(false),
	}))

	const field = "page.schema.0.schema."
	response := client.Get(editPage).AssertOK()
	for name, value := range map[string]any{
		"multiple": false, "inline": false, "grouped": false, "fullWidth": false, "hiddenButtonLabels": false,
		"size": "md", "colors": map[string]string{}, "icons": map[string]string{}, "tooltips": map[string]string{},
	} {
		response.AssertProp(field+"0.props."+name, value)
	}
	response.AssertPropMissing(field + "0.props.columns").AssertPropMissing(field + "0.props.gridDirection")
	for name, value := range map[string]any{
		"inline": true, "grouped": true, "fullWidth": true, "hiddenButtonLabels": true, "size": "sm",
		"tooltips": map[string]string{"b": "Second"}, "columns": map[string]int{"default": 1, "md": 2}, "gridDirection": "row",
	} {
		response.AssertProp(field+"1.props."+name, value)
	}
	response.AssertProp(field+"2.props.size", "md").AssertProp(field+"2.props.grouped", false)
}

func TestToggleButtonsDisableChoicesMadeInSiblingRepeaterItems(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"roles": []any{"lead"}}, map[string]any{"roles": []any{}}}}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("members").Schema(filament.NewSchema(
			forms.NewToggleButtons("roles").Multiple(true).Options([][2]string{{"lead", "Lead"}, {"reviewer", "Reviewer"}}).DisableOptionsWhenSelectedInSiblingRepeaterItems(),
		)),
	}))

	lead, reviewer := forms.NewSelectOption("lead", "Lead"), forms.NewSelectOption("reviewer", "Reviewer")
	disabled := lead
	disabled.Disabled = true
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.options", []forms.SelectOption{lead, reviewer}).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.options", []forms.SelectOption{disabled, reviewer})
}

func TestToggleButtonsKeepTheFirstChoiceWhenMultipleTurnsOffOrOnAndGiveNewRepeaterItemsAListDefault(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"mode": "one", "tags": []any{"go", "php"}, "members": []any{}}, nil
	}).Schema([]filament.Component{
		forms.NewTextInput("mode").Live(true),
		forms.NewToggleButtons("tags").
			Multiple(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "many", nil }).
			Options([][2]string{{"php", "PHP"}, {"go", "Go"}}),
		forms.NewRepeater("members").Schema(filament.NewSchema(
			forms.NewToggleButtons("picked").Multiple(true).Options([][2]string{{"a", "A"}, {"b", "B"}}).Default([]string{"b"}),
		)),
	}))

	response := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", "go")
	if items, _ := json.Marshal(response.Prop[any]("page.schema.0.props.localItems")); !strings.Contains(string(items), `"members.__fi__.picked":["b"]`) {
		t.Fatalf("got local items %s, want a list default for new items", items)
	}

	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "many", "tags": "go", "members": []any{}})).AssertOK().
		AssertJSONPath("state.tags", []string{"go"})
	client.PostJSON(methodsURL, update("mode", map[string]any{"mode": "one", "tags": []string{"php", "go"}, "members": []any{}})).AssertOK().
		AssertJSONPath("state.tags", "php")
}

func TestAMultipleToggleButtonsChoiceRejectsAnEmptyText(t *testing.T) {
	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewToggleButtons("tags").Multiple(true).Options([][2]string{{"php", "PHP"}}),
		forms.NewToggleButtons("status").Options([][2]string{{"draft", "Draft"}}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"tags": "", "status": ""}), "tags")
	if errors["tags"] != "The selected tags is invalid." {
		t.Errorf("got %v, want the invalid message", errors["tags"])
	}
}
