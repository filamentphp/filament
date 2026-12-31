package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestSchemaTabsNeedAKeyWhenTheirLabelCannotSupplyOne(t *testing.T) {
	for _, tab := range []*schemas.Tab{
		schemas.NewTab(),
		schemas.NewTab("!!!"),
		schemas.NewTab("Billing").WithoutLabel(),
		schemas.NewTab("Billing").Label(func(*filament.Context) (string, error) { panic("label ran at startup") }),
		schemas.NewTab().Label(filament.HTMLString("<strong>Billing</strong>")),
	} {
		tabs := schemas.NewTabs().Tabs([]*schemas.Tab{tab})
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{tabs})))
		if err == nil || !strings.Contains(err.Error(), "a tab needs Key() or a fixed label") {
			t.Errorf("got %v, want a missing tab key error", err)
		}
	}
}

func TestSchemaTabsKeepScopedExpressionsAndKeysWhenBuiltByACallback(t *testing.T) {
	filled := filament.State("name").IsFilled()
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewTabs("Old").StatePath("account").Label("User's settings").
			PersistTabInQueryStringKey("old").PersistTabInQueryStringHistory(true).PersistTabInQueryString().
			Tabs(func(ctx *filament.Context) ([]*schemas.Tab, error) {
				return []*schemas.Tab{
					schemas.NewTab("Résumé").Schema([]filament.Component{forms.NewTextInput("name").Default("Ada")}),
					schemas.NewTab().Key("review").Label(filament.When(filled, "Review", "Draft")).
						Badge(filament.When(filled, 2, 0)).BadgeColor(filament.When(filled, filament.ColorSuccess, filament.ColorWarning)),
				}, nil
			}),
	}))
	const group = "page.schema.0.schema.0"
	const tab = group + ".schema.1"
	client.Get(editPage).AssertOK().
		AssertProp(group+".key", "form.users-settings::account::tabs").
		AssertProp(group+".props.tabQueryStringKey", "tab").
		AssertPropMissing(group+".props.tabQueryStringHistory").
		AssertProp(group+".schema.0.key", "form.users-settings::account::tabs.resume::tab").
		AssertProp(tab+".key", "form.users-settings::account::tabs.review").
		AssertProp(tab+".props", map[string]any{"label": "Review", "badge": 2, "badgeColor": "success"}).
		AssertProp(tab+".expressions.label.if.0.filled.state", "account.name").
		AssertProp(tab+".expressions.badge.if.0.filled.state", "account.name").
		AssertProp(tab+".expressions.badgeColor.if.0.filled.state", "account.name")
}

func TestSchemaTabsKeepDottedRelativeKeysAndSeparatePanelIDsFromHeaders(t *testing.T) {
	client := newPage(t, schemas.NewTabs().Tabs([]*schemas.Tab{
		schemas.NewTab("Home").Key("home.address").ExtraAttributes(map[string]string{"id": "home-header"}).
			ID(func(*filament.Context) (string, error) { return " <home-panel> ", nil }),
		schemas.NewTab("Work").Key("work.address").ID("work-panel").WithoutID().
			ExtraAttributes(map[string]string{"id": "work-header"}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.tabKey", "home.address").
		AssertProp("page.schema.0.schema.0.props.extraPanelAttributes.id", "home-panel").
		AssertProp("page.schema.0.schema.0.props.extraAttributes.id", "home-header").
		AssertProp("page.schema.0.schema.1.props.tabKey", "work.address").
		AssertPropMissing("page.schema.0.schema.1.props.extraPanelAttributes").
		AssertProp("page.schema.0.schema.1.props.extraAttributes.id", "work-header")
}

func TestSchemaTabsDiscardReplacedSettingsAndCallbacks(t *testing.T) {
	removed := func(*filament.Context) (string, error) { panic("removed callback ran") }
	tabs := schemas.NewTabs().Label(removed).WithoutLabel().
		PersistTabInQueryStringKey(removed).PersistTabInQueryStringHistory(true).WithoutTabInQueryString().
		Vertical(true).Vertical(false).Scrollable(false).Scrollable(true).Contained(false).Contained(true).
		ActivateTabOnFocus(true).ActivateTabOnFocus(false).PersistTab(true).PersistTab(false).ActiveTab(2).ActiveTab(1).
		Tabs([]*schemas.Tab{
			schemas.NewTab().Key("review").HiddenLabel(true).HiddenLabel(false).
				Icon(removed).WithoutIcon().IconPosition(filament.IconPositionAfter).WithoutIconPosition().
				Badge(removed).WithoutBadge().BadgeTooltip(removed).LazyLoadedBadge(true).LazyLoadedBadge(false),
			schemas.NewTab("Invoices").Badge(2.5).BadgeColor(filament.ColorWarning).WithoutBadgeColor().
				BadgeIcon(removed).WithoutBadgeIcon().BadgeIconPosition(filament.IconPositionAfter).WithoutBadgeIconPosition().
				BadgeTooltip(removed).WithoutBadgeTooltip(),
		})
	client := newPage(t, tabs)
	client.Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.key").
		AssertProp("page.schema.0.props", map[string]any{"label": nil}).
		AssertProp("page.schema.0.schema.0.props", map[string]any{"label": nil}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{"label": "Invoices", "badge": 2.5})
	client.PostJSON(methodsURL, call("review", "getBadge", nil, nil)).AssertNotFound()
}

func TestSchemaTabsRecheckLazyLoadingAndResolveTheBadgeOnceForAllDecorations(t *testing.T) {
	lazy, reads := true, 0
	tab := schemas.NewTab("Projects").
		LazyLoadedBadge(func(*filament.Context) (bool, error) { return lazy, nil }).
		Badge(func(*filament.Context) (int, error) {
			reads++

			return 0, nil
		}).
		BadgeColor(func(ctx *filament.Context, badge *string) (filament.Color, error) {
			*badge = "changed"

			return filament.ColorSuccess, nil
		}).
		BadgeIcon(func(ctx *filament.Context, badge string) (string, error) { return "status-" + badge, nil }).
		BadgeIconPosition(func(ctx *filament.Context, badge string) (filament.IconPosition, error) {
			if badge == "0" {
				return filament.IconPositionAfter, nil
			}

			return filament.IconPositionBefore, nil
		}).
		BadgeTooltip(func(ctx *filament.Context, badge *string) (filament.HTMLString, error) {
			return filament.HTMLString("<strong>" + *badge + "</strong> projects"), nil
		})
	client := newPage(t, schemas.NewTabs().Tabs([]*schemas.Tab{tab}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.lazyLoadedBadge", true)
	if reads != 0 {
		t.Fatalf("got %d reads before loading, want 0", reads)
	}

	request := call("projects::tab", "getBadge", nil, nil)
	client.PostJSON(methodsURL, request).AssertOK().
		AssertJSONMissingPath("result.expressions").
		AssertJSONPath("result.props.badge", 0).
		AssertJSONPath("result.props.badgeIcon", "status-0").
		AssertJSONPath("result.props.badgeIconPosition", "after").
		AssertJSONPath("result.props.badgeTooltip", "0 projects")
	lazy = false
	client.PostJSON(methodsURL, request).AssertNotFound()
	if reads != 1 {
		t.Fatalf("got %d reads after loading, want 1", reads)
	}
}

type customTabBadge struct {
	filament.ComponentBase[*customTabBadge]
}

func (*customTabBadge) Node() filament.Node { return filament.Node{Type: "custom-tab-badge"} }

func (*customTabBadge) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"getBadge": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (map[string]any, error) {
			return filament.PrepareProps(ctx, map[string]any{
				"badge": filament.NewProp[string](func(ctx *filament.Context) (string, error) {
					return ctx.String("name"), nil
				}),
				"badgeTooltip": filament.NewProp[string](filament.When(filament.State("name").IsFilled(), "Assigned", "Unassigned")),
			})
		}),
	}
}

func TestSchemaTabsAndCustomMethodsCanPrepareBadgePropsInTheirStateScope(t *testing.T) {
	badge := &customTabBadge{}
	badge.ComponentBase = filament.NewComponentBase(badge)
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("name"),
		schemas.NewSection("Owner").Key("owner").StatePath("account").Schema([]filament.Component{
			forms.NewTextInput("name"),
			badge.Key("status"),
			schemas.NewTabs().Tabs([]*schemas.Tab{
				schemas.NewTab("Projects").Key("projects").LazyLoadedBadge(true).
					Badge(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }).
					BadgeTooltip(filament.When(filament.State("name").IsFilled(), "Assigned", "Unassigned")),
			}),
		}),
	}))
	for _, key := range []string{"form.owner.status", "form.owner.projects"} {
		request := call(key, "getBadge", nil, map[string]any{"name": "", "account.name": "Grace"})
		client.PostJSON(methodsURL, request).AssertOK().
			AssertJSONPath("result.props.badge", "Grace").
			AssertJSONPath("result.props.badgeTooltip", "Assigned").
			AssertJSONMissingPath("result.expressions.badge").
			AssertJSONPath("result.expressions.badgeTooltip.if.0.filled.state", "account.name")
	}
}
