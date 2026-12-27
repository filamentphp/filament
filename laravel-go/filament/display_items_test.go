package filament_test

import (
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type directory struct {
	filament.ComponentBase[*directory]
	path string
}

var _ filament.DisplayItemComponent = (*directory)(nil)

func newDirectory(path string) *directory {
	component := &directory{path: path}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (d *directory) Node() filament.Node { return filament.Node{Type: "directory"} }

func (d *directory) ItemType() string { return "directory-row" }

func (d *directory) DisplayItems(ctx *filament.Context) (filament.DisplayItems, error) {
	if d.path != "" {
		return ctx.DisplayItemsFromState(d.path)
	}

	return filament.NewDisplayItems(map[string]map[string]any{"secret.key": {"name": "Ada", "token": "secret"}})
}

func TestCustomDisplayItemsUsePrivateScopedSubjectsAndReadOnlyChildren(t *testing.T) {
	component := newDirectory("").Key("staff").Columns(2).Schema([]filament.Component{
		infolists.NewTextEntry("name").Key("name"),
	})
	page := newPage(t, component).Get(editPage).AssertOK().AssertDontSee("secret").
		AssertProp("page.schema.0.schema.0.type", "directory-row").
		AssertProp("page.schema.0.schema.0.props", map[string]any{}).
		AssertProp("page.schema.0.schema.0.schemaLayout.columns.lg", 2).
		AssertProp("page.schema.0.schema.0.schema.0.props.state", "Ada")
	key := page.Prop[string]("page.schema.0.schema.0.key")
	page.AssertProp("page.schema.0.schema.0.schema.0.key", key+".name")

	invalid := newDirectory("").Schema([]filament.Component{newGreeter("greeting")})
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{invalid})))
	if err == nil || !strings.Contains(err.Error(), "methods") {
		t.Fatalf("got %v, want an error about methods", err)
	}
	invalid.Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{forms.NewTextInput("name")}, nil
	})
	newPage(t, invalid).Get(editPage).AssertInternalServerError()
}

func TestCustomDisplayItemsRefreshScopedPreviewsOnStructuralChanges(t *testing.T) {
	preview := func(ctx *filament.Context) ([]filament.Component, error) {
		return []filament.Component{
			infolists.NewTextEntry("name").Label(fmt.Sprintf("%s:%s:%d", ctx.String("../../heading"), ctx.ItemKey(), ctx.ItemIndex())),
			infolists.NewTextEntry("private"),
		}, nil
	}
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("heading"),
		schemas.NewSection("Account").StatePath("account").Schema([]filament.Component{
			forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
				forms.NewTextInput("name"), forms.NewTextInput("private").Default("secret").Hidden(true),
			}),
		}),
		schemas.NewSection("Preview").StatePath("preview").Schema([]filament.Component{
			newDirectory("../account.members").Schema(preview),
			newDirectory("/account.members").Schema(preview),
		}),
	}))
	state := map[string]any{
		"heading": "Member", "account.members": []string{"a", "b"},
		"account.members.a.name": "Ada", "account.members.b.name": "Grace",
	}
	response := client.PostJSON(methodsURL, call("form.members", "reorder", map[string]any{"items": []string{"b", "a"}}, state)).
		AssertOK().AssertDontSee("secret")
	for index := range 2 {
		path := fmt.Sprintf("schema.2.schema.%d.schema.0.schema.", index)
		response.AssertJSONPath(path+"0.props.label", "Member:b:0").
			AssertJSONPath(path+"0.props.state", "Grace").
			AssertJSONPath(path+"0.expressions.state", stateEntryRule("account.members.b.name", nil)).
			AssertJSONPath(path+"1.props.state", nil)
	}
}
