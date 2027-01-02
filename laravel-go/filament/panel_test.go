package filament_test

import (
	"errors"
	"net/http"
	"net/url"
	"strings"
	"testing"
	"testing/fstest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/middleware"
	"go.laravel.com/routing"
	"go.laravel.com/session"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestPopupsCrossARedirectWithoutReplayingOnReload(t *testing.T) {
	publish := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if request.Header.Get("X-Publish") != "" {
			if err := filament.NewNotification().ID("post").Title("Published").Persistent(true).Send(request); err != nil {
				return web.Fail(err)
			}
		}

		return next(request)
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(publish).NotificationDuration(8500))
	client.WithHeader("X-Publish", "1").WithoutRedirects().Get("/admin").AssertRedirect("/admin/dashboard")
	client.WithHeader("X-Inertia", "true").Get("/admin/dashboard").AssertOK().
		AssertJSONPath("props.panel.notifications.duration", 8500).
		AssertJSONPath("flash.filamentNotifications.0", map[string]any{"id": "post", "title": "Published", "persistent": true})
	client.WithHeader("X-Inertia", "true").Get("/admin/dashboard").AssertOK().AssertJSONMissingPath("flash.filamentNotifications")
}

func TestAMethodCallFromOlderAssetsReloadsThePageWithoutLosingFlashData(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin"), webRoutes(func(route *routing.Router) {
		route.Get("/publish", func(r *web.Request) *web.Response {
			inertia.Flash(r, "status", "Published")

			return web.Redirect("/admin/dashboard")
		})
	}))
	client.WithoutRedirects().Get("/publish")
	client.WithHeader("X-Inertia-Version", "old").PostJSON("/admin/dashboard", map[string]any{"component": "form", "method": "submit"}).
		AssertStatus(http.StatusConflict).
		AssertHeader("X-Inertia-Location", "http://example.com/admin/dashboard")
	client.WithHeader("X-Inertia", "true").Get("/admin/dashboard").AssertOK().AssertJSONPath("flash.status", "Published")
}

func TestAPanelRedirectsToItsFirstPage(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("posts"), filament.NewPage("users")))

	client.WithoutRedirects().Get("/admin").AssertRedirect("/admin/posts")
	client.Get("/admin/users").AssertOK()
}

func TestSimplePagesOnlyAppearInNavigationWhenEnabled(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewSimplePage("onboarding"),
		filament.NewPage("dashboard"),
		filament.NewSimplePage("welcome").RegisterNavigation(true),
	))

	client.WithoutRedirects().Get("/admin").AssertRedirect("/admin/dashboard")
	client.Get("/admin/dashboard").AssertPropMissing("page.simple").
		AssertProp("panel.navigation.0.items", []map[string]any{
			{"label": "Dashboard", "url": "/admin/dashboard", "active": true},
			{"label": "Welcome", "url": "/admin/welcome", "active": false},
		})
	client.Get("/admin/onboarding").AssertOK().AssertProp("page.simple", true)
	client.Get("/admin/welcome").AssertOK().AssertProp("page.simple", true)
}

func TestFormNotificationsDefaultToSavedAndTheLastSettingWins(t *testing.T) {
	profileSaved := map[string]any{"title": "Profile saved"}
	couldNotSave := map[string]any{"title": "Could not save your profile"}
	for _, direct := range []bool{false, true} {
		mode := "ordinary"
		if direct {
			mode = "direct"
		}
		for _, test := range []struct {
			name             string
			configure        func(*forms.Form) *forms.Form
			success, failure map[string]any
		}{
			{name: "unset", configure: func(form *forms.Form) *forms.Form { return form }},
			{name: "without", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotificationTitle("Replaced").WithoutSuccessNotification()
			}},
			{name: "empty", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotificationTitle("").FailureNotificationTitle("")
			}},
			{name: "whitespace", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotificationTitle(" \t\n").FailureNotificationTitle(" \t\n")
			}},
			{name: "callback", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotificationTitle(func(ctx *filament.Context) (string, error) { return ctx.String("feedback"), nil }).
					FailureNotificationTitle(func(ctx *filament.Context) (string, error) { return ctx.String("feedback"), nil })
			}},
			{name: "expression", configure: func(form *forms.Form) *forms.Form {
				title := filament.When(filament.State("feedback").Is(" \t\n"), " \t\n", "Unexpected")
				return form.SuccessNotificationTitle(title).FailureNotificationTitle(title)
			}},
			{name: "blank replaces callback", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotification(func(*filament.Context) (*filament.Notification, error) { panic("replaced callback ran") }).
					SuccessNotificationTitle("")
			}},
			{name: "title replaces notification", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotification(filament.NewNotification().Title("Replaced")).
					SuccessNotificationTitle("Profile saved").
					FailureNotificationTitle("Could not save your profile")
			}, success: profileSaved, failure: couldNotSave},
			{name: "notification replaces title", configure: func(form *forms.Form) *forms.Form {
				return form.SuccessNotificationTitle("Replaced").
					SuccessNotification(filament.NewNotification().ID("profile").Title("Profile saved").Body("Ada is up to date.").Info().Persistent(true)).
					FailureNotification(func(*filament.Context) (*filament.Notification, error) {
						return filament.NewNotification().Title("Could not save your profile"), nil
					})
			}, success: map[string]any{
				"title": "Profile saved", "body": "Ada is up to date.", "status": "info", "id": "profile", "persistent": true,
			}, failure: couldNotSave},
		} {
			t.Run(test.name+"/"+mode, func(t *testing.T) {
				form := test.configure(forms.NewForm("form").SubmitDirectly(direct).
					Schema(filament.NewSchema(forms.NewTextInput("feedback").Default(" \t\n"))))
				response := newPage(t, form).Get(editPage).AssertOK()
				success := test.success
				if test.name == "unset" && !direct {
					success = map[string]any{"title": "Saved"}
				}
				for path, want := range map[string]map[string]any{"successNotification": success, "failureNotification": test.failure} {
					if want == nil {
						response.AssertPropMissing("page.schema.0.props." + path)
					} else {
						response.AssertProp("page.schema.0.props."+path, want)
					}
				}
			})
		}
	}
}

func TestADirectFormKeepsThePageQueryAndLeavesSiblingMethodsAlone(t *testing.T) {
	var submissions []map[string]any
	form := forms.NewForm("invitation + café").SubmitDirectly(true).Schema(filament.NewSchema(forms.NewTextInput("code").Required(true).MinLength(5))).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			submissions = append(submissions, values)

			return nil
		})
	parse := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if err := request.ParseInput(); err != nil {
			return web.Fail(err)
		}

		return next(request)
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(parse).Pages(
		filament.NewPage("join").Content(filament.NewSchema(form, forms.NewForm("settings").SubmitDirectly(true).SubmitDirectly(false))),
		filament.NewSimplePage("welcome"),
	)).WithoutRedirects()

	const path = "/admin/join?project=harbour&tab=1"
	client.Get("/admin/welcome").AssertProp("page.methodsUrl", "/admin/welcome").AssertPropMissing("page.submitUrl")
	client.Get(path).AssertInertia("filament/Page").AssertProp("page.methodsUrl", path).
		AssertProp("page.schema.0.props.submitDirectly", true).AssertPropMissing("page.schema.1.props.submitDirectly").
		AssertPropMissing("page.submitUrl").AssertPropMissing("page.simple").AssertPropMissing("panel.userMenu")
	direct := client.WithHeader("X-Filament-Form", "invitation%20%2B%20caf%C3%A9")
	large := strings.Repeat("x", 260<<10)
	direct.Upload(path, url.Values{"code": {large}, "other": {large}}).AssertStatus(http.StatusRequestEntityTooLarge)
	direct.Post(path, url.Values{"code": {"no"}}).AssertInvalid("code").AssertSessionMissingInput("code")
	client.PostJSON(path, call("invitation + café", "submit", nil, map[string]any{"code": "nested"})).AssertNotFound()
	client.PostJSON(path, call("settings", "submit", nil, nil)).AssertOK()
	client.WithHeader("X-Filament-Form", "%").PostJSON(path, nil).AssertNotFound()
	direct.PostJSON(path, map[string]any{"code": "harbour", "component": "settings", "method": "submit"}).AssertRedirect(path)
	assertJSONEqual(t, submissions, []map[string]any{{"code": "harbour"}})
}

func TestAPanelPathIsNormalized(t *testing.T) {
	for path, want := range map[string]string{
		"":         "/",
		"/":        "/",
		"//":       "/",
		"app":      "/app",
		"/app/":    "/app",
		"team/app": "/team/app",
	} {
		t.Run(path, func(t *testing.T) {
			client := newClient(t, filament.NewPanel("admin").Path(path).Pages(filament.NewPage("posts")))

			url := want + "/posts"
			if want == "/" {
				url = "/posts"
			}

			client.WithoutRedirects().Get(want).AssertRedirect(url)
			client.Get(url).
				AssertOK().
				AssertProp("panel.path", want).
				AssertProp("panel.navigation.0.items.0.url", url)
		})
	}
}

func TestAPanelPageSendsThePanelAndItsNavigation(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").
		BrandName("Acme").
		Pages(filament.NewPage("dashboard"), filament.NewPage("settings")))

	client.Get("/admin/settings").
		AssertOK().
		AssertInertia("filament/Page").
		AssertProp("panel", map[string]any{
			"id":        "admin",
			"path":      "/admin",
			"brandName": "Acme",
			"navigation": []map[string]any{{"items": []map[string]any{
				{"label": "Dashboard", "url": "/admin/dashboard", "active": false},
				{"label": "Settings", "url": "/admin/settings", "active": true},
			}}},
		}).
		AssertProp("page", map[string]any{"title": "Settings", "heading": "Settings", "methodsUrl": "/admin/settings", "schema": []any{}})
}

func TestPagesSortGroupAndHideTheirNavigationItemsAndSendTheirHeadings(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("site-settings").NavigationGroup("Settings").NavigationIcon("heroicon-o-cog").ActiveNavigationIcon("heroicon-s-cog"),
		filament.NewPage("billing").NavigationGroup("Settings").NavigationSort(-2),
		filament.NewPage("reports").NavigationLabel("All reports").NavigationIcon(filament.HeroiconChartBar).NavigationSort(2),
		filament.NewPage("audit").RegisterNavigation(false),
		filament.NewPage("home").Title("Overview").Heading("Welcome back").Subheading("Here is what changed.").NavigationSort(1),
		filament.NewPage("help"),
	))

	client.Get("/admin/site-settings").
		AssertOK().
		AssertProp("page", map[string]any{"title": "Site Settings", "heading": "Site Settings", "methodsUrl": "/admin/site-settings", "schema": []any{}}).
		AssertProp("panel.navigation", []map[string]any{
			{"items": []map[string]any{
				{"label": "Help", "url": "/admin/help", "active": false},
				{"label": "Overview", "url": "/admin/home", "active": false},
				{"label": "All reports", "url": "/admin/reports", "icon": "heroicon-chart-bar", "active": false},
			}},
			{"label": "Settings", "items": []map[string]any{
				{"label": "Billing", "url": "/admin/billing", "active": false},
				{"label": "Site Settings", "url": "/admin/site-settings", "icon": "heroicon-s-cog", "active": true},
			}},
		})

	client.Get("/admin/home").
		AssertOK().
		AssertProp("page.title", "Overview").
		AssertProp("page.heading", "Welcome back").
		AssertProp("page.subheading", "Here is what changed.").
		AssertProp("panel.navigation.1.items.1.icon", "heroicon-o-cog")

	// A page left out of the navigation is still served, and the panel's path
	// redirects to the first navigation item.
	client.Get("/admin/audit").AssertOK().AssertProp("page.title", "Audit")
	client.WithoutRedirects().Get("/admin").AssertRedirect("/admin/help")
}

func TestAPanelRedirectsToItsFirstNavigationItemOrItsFirstPage(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("staff").Pages(filament.NewPage("audit").RegisterNavigation(false), filament.NewPage("reports")),
		filament.NewPanel("hidden").Pages(filament.NewPage("audit").RegisterNavigation(false)),
	)

	client.WithoutRedirects().Get("/staff").AssertRedirect("/staff/reports")
	client.WithoutRedirects().Get("/hidden").AssertRedirect("/hidden/audit")
}

func TestTwoPanelsWithTheSameIDStopTheApp(t *testing.T) {
	for name, panels := range map[string][]laravel.Package{
		"with pages":    {filament.NewPanel("admin"), filament.NewPanel("admin").Path("staff")},
		"without pages": {filament.NewPanel("admin").Pages(), filament.NewPanel("admin").Path("staff").Pages()},
	} {
		t.Run(name, func(t *testing.T) {
			_, err := laravel.New(laravel.Options{Config: laraveltest.Config(), Env: config.NewEnv(nil), Packages: panels})

			if want := wantStartupError(`panel "admin": another panel has the same ID`); err == nil || err.Error() != want {
				t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
			}
		})
	}
}

func TestRegisteredNavigationGroupsComeFirstWithTheirIcons(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin").
		NavigationGroups(filament.NewNavigationGroup("Settings").Icon(filament.HeroiconOutlinedCog6Tooth)).
		NavigationGroups(filament.NewNavigationGroup("Content")).
		Pages(
			filament.NewPage("archive").NavigationGroup("Archive").NavigationSort(-5),
			filament.NewPage("posts").NavigationGroup("Content"),
			filament.NewPage("billing").NavigationGroup("Settings"),
			filament.NewPage("help"),
			filament.NewPage("logs").NavigationGroup("Audit"),
		))

	client.Get("/admin/help").
		AssertOK().
		AssertProp("panel.navigation", []map[string]any{
			{"items": []map[string]any{{"label": "Help", "url": "/admin/help", "active": true}}},
			{"label": "Settings", "icon": "heroicon-o-cog-6-tooth", "items": []map[string]any{{"label": "Billing", "url": "/admin/billing", "active": false}}},
			{"label": "Content", "items": []map[string]any{{"label": "Posts", "url": "/admin/posts", "active": false}}},
			{"label": "Archive", "items": []map[string]any{{"label": "Archive", "url": "/admin/archive", "active": false}}},
			{"label": "Audit", "items": []map[string]any{{"label": "Logs", "url": "/admin/logs", "active": false}}},
		})
	client.WithoutRedirects().Get("/admin").AssertRedirect("/admin/help")
}

func TestNavigationSettingsResolvePerRequestAndRespectGroupOverrides(t *testing.T) {
	top := func(ctx *filament.Context) (bool, error) { return ctx.Request().URL.Query().Has("top"), nil }
	client := newClient(t, filament.NewPanel("admin").
		TopNavigation(true).TopNavigation(top).
		SidebarCollapsibleOnDesktop(top).SidebarCollapsibleOnDesktop(false).
		CollapsibleNavigationGroups(func(ctx *filament.Context) (bool, error) { return ctx.Request().URL.Query().Has("groups"), nil }).
		NavigationGroups(
			filament.NewNavigationGroup("Shop").Collapsible(true).Collapsed(false),
			filament.NewNavigationGroup("Settings").Collapsed(top),
			filament.NewNavigationGroup("Reports").Collapsed(true).Collapsible(top),
		).
		Pages(
			filament.NewPage("dashboard"),
			filament.NewPage("orders").NavigationGroup("Shop"),
			filament.NewPage("billing").NavigationGroup("Settings"),
			filament.NewPage("revenue").NavigationGroup("Reports"),
			filament.NewPage("posts").NavigationGroup("Blog"),
		))

	client.Get("/admin/dashboard?top").AssertOK().
		AssertProp("panel.topNavigation", true).
		AssertPropMissing("panel.sidebarCollapsibleOnDesktop").
		AssertPropMissing("panel.navigation.0.collapsible").
		AssertProp("panel.navigation.2.collapsed", true).
		AssertPropMissing("panel.navigation.2.collapsible").
		AssertPropMissing("panel.navigation.3.collapsible").
		AssertProp("panel.navigation.4.collapsible", false)
	client.Get("/admin/dashboard?groups").AssertOK().
		AssertPropMissing("panel.topNavigation").
		AssertProp("panel.navigation.1.collapsible", false).
		AssertPropMissing("panel.navigation.1.collapsed").
		AssertProp("panel.navigation.2.collapsible", false).
		AssertPropMissing("panel.navigation.2.collapsed").
		AssertProp("panel.navigation.3.collapsed", true).
		AssertProp("panel.navigation.3.collapsible", false).
		AssertPropMissing("panel.navigation.4.collapsible")
}

func TestNavigationCallbackErrorsOnlyFailPagesThatRenderThoseSettings(t *testing.T) {
	failure := errors.New("navigation preferences unavailable")
	fail := func(*filament.Context) (bool, error) { return false, failure }
	client := newClient(t,
		loginPanel("staff").CanAccessPanel(true).TopNavigation(fail),
		filament.NewPanel("admin").TopNavigation(fail).
			SidebarCollapsibleOnDesktop(fail).SidebarFullyCollapsibleOnDesktop(fail).
			CollapsibleNavigationGroups(fail).
			NavigationGroups(filament.NewNavigationGroup("Shop").Collapsed(fail).WithoutCollapsible()).
			Pages(
				filament.NewPage("orders").NavigationGroup("Shop"),
				filament.NewSimplePage("welcome").RegisterNavigation(true).NavigationGroup("Shop"),
			),
	).WithoutRedirects()

	client.Get("/staff/login").AssertOK().AssertPropMissing("panel.topNavigation")
	client.ActingAs(&panelUser{Membership: "staff"}).Get("/staff/dashboard").AssertInternalServerError().AssertError(failure)
	client.Get("/admin").AssertRedirect("/admin/orders")
	client.Get("/admin/welcome").AssertOK().AssertProp("panel.navigation.0.items.1.active", true)
	client.Get("/admin/orders").AssertInternalServerError().AssertError(failure)
}

func TestANewPanelHasADashboard(t *testing.T) {
	client := newClient(t, filament.NewPanel("admin"))

	client.Get("/admin/dashboard").
		AssertOK().
		AssertProp("panel.brandName", "Laravel").
		AssertProp("panel.navigation", []map[string]any{{"items": []map[string]any{
			{"label": "Dashboard", "url": "/admin/dashboard", "active": true},
		}}}).
		AssertProp("page", map[string]any{"title": "Dashboard", "heading": "Dashboard", "methodsUrl": "/admin/dashboard", "schema": []any{}})
}

func TestAPanelNamesItsRoutes(t *testing.T) {
	client := newPage(t, forms.NewForm("form"))

	for name, want := range map[string]string{
		"filament.admin.home":               "/admin",
		"filament.admin.pages.edit":         editPage,
		"filament.admin.pages.edit.methods": methodsURL,
	} {
		if url := client.Route(name); url != want && url != "http://localhost"+want {
			t.Errorf("route %q is %q, want %q", name, url, want)
		}
	}
}

type routedRecord struct {
	ID string
}

type routedPageQuery struct {
	Record string `json:"record"`
}

func TestAPanelPreservesPageQueryInputsForMethodRecordResolution(t *testing.T) {
	subject := filament.NewSubject[routedRecord]().ResolveUsing(func(ctx *filament.Context) (*routedRecord, error) {
		query, err := ctx.Request().Query[routedPageQuery]()
		return &routedRecord{ID: query.Record}, err
	})
	client := newClient(t, filament.NewPanel("admin").Path("staff").Pages(filament.NewPage("edit").Content([]filament.Component{
		forms.NewForm("form").Subject(subject).Schema([]filament.Component{
			forms.NewTextInput("title"),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[routedRecord]()
				if err != nil {
					return "", err
				}

				return record.ID, nil
			}),
		}),
	})))
	url := "/staff/edit?record=project%2F42&filters%5B%5D=open&filters%5B%5D=mine"
	client.Get(url).AssertOK().AssertProp("page.methodsUrl", url).AssertProp("page.schema.0.schema.1.props.content", "project/42")
	client.PostJSON(url, map[string]any{
		"component": "form", "method": "submit", "state": map[string]any{"title": "Changed", "record": "forged"},
		"arguments": map[string]any{"record": "forged"},
	}).AssertOK().AssertJSONPath("submitted.schema.1.props.content", "project/42")
}

func TestAPanelRunsItsMiddlewareOnEveryRoute(t *testing.T) {
	requireKey := web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		if r.Header.Get("X-Key") != "secret" {
			return web.Abort(http.StatusForbidden)
		}

		return next(r)
	})

	client := newClient(t, filament.NewPanel("admin").
		Middleware(requireKey).
		Pages(filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{forms.NewSelect("status").Live(true)})})))

	options := map[string]any{"component": "form", "method": "afterStateUpdated", "updated": []string{"status"}}

	client.Get("/admin").AssertForbidden()
	client.Get(editPage).AssertForbidden()
	client.PostJSON(methodsURL, options).AssertForbidden()

	allowed := client.WithHeader("X-Key", "secret")
	allowed.WithoutRedirects().Get("/admin").AssertRedirect(editPage)
	allowed.Get(editPage).AssertOK()
	allowed.PostJSON(methodsURL, options).AssertOK()
}

func TestAPanelReplacesOnlyItsBaseGroupAndRetainsAdditionsAndNativeProtections(t *testing.T) {
	trace := func(name string) web.Middleware {
		return web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
			order := request.Header.Get("X-Middleware-Trace")
			if order != "" {
				order += ","
			}
			request.Header.Set("X-Middleware-Trace", order+name)
			response := next(request)

			return response.WithHeader("X-Middleware-Trace", request.Header.Get("X-Middleware-Trace"))
		})
	}
	denyHost := web.MiddlewareFunc(func(*web.Request, web.Next) *web.Response {
		return web.Abort(http.StatusUnauthorized)
	})
	requirePass := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		if request.Header.Get("X-Pass") == "" {
			return web.Abort(http.StatusForbidden)
		}

		return next(request)
	})
	group := web.Stack{
		middleware.EncryptCookies{},
		middleware.StartSession{Store: session.NewMemoryStore(120 * time.Minute)},
		middleware.ValidateCSRFToken{},
		inertia.Middleware{},
		trace("base"),
	}
	panel := filament.NewPanel("staff").
		Middleware(trace("first"), requirePass).
		MiddlewareGroup(web.Stack{denyHost}).
		MiddlewareGroup(group).
		Middleware(trace("second")).
		Pages(filament.NewPage("settings").Content([]filament.Component{
			forms.NewForm("settings").
				FillUsing(func(ctx *filament.Context) (any, error) {
					name := ctx.Request().Session().Get("staff.name")
					if name == nil {
						name = "Initial"
					}

					return map[string]any{"name": name}, nil
				}).
				SubmitUsing(func(ctx *filament.Context, values map[string]any) error {
					ctx.Request().Session().Put("staff.name", values["name"])
					return nil
				}).
				Schema([]filament.Component{forms.NewTextInput("name")}),
		}))
	group[0] = denyHost
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{
			filament.NewPanel("admin"),
			panel,
			filament.NewPanel("bare").MiddlewareGroup(nil).Middleware(trace("bare")),
		},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Global.Append(trace("global"))
			stack.Web.Append(denyHost)
		},
		Views: fstest.MapFS{"app.html": {Data: []byte(rootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))

	client.WithoutRedirects().Get("/admin").AssertUnauthorized()
	client.Get("/admin/dashboard").AssertUnauthorized()
	client.PostJSON("/admin/dashboard", map[string]any{}).AssertUnauthorized()
	client.WithoutRedirects().Get("/bare").AssertRedirect("/bare/dashboard").
		AssertHeader("X-Middleware-Trace", "global,bare")
	client.Get("/staff").AssertForbidden()
	client.Get("/staff/settings").AssertForbidden()
	client.PostJSON("/staff/settings", map[string]any{}).AssertForbidden()

	allowed := client.WithHeader("X-Pass", "1")
	allowed.WithoutRedirects().Get("/staff").AssertRedirect("/staff/settings").
		AssertHeader("X-Middleware-Trace", "global,base,first,second")
	allowed.Get("/staff/settings").AssertOK().AssertInertia("filament/Page").
		AssertHeader("X-Middleware-Trace", "global,base,first,second").
		AssertProp("page.schema.0.props.state.name", "Initial")

	body := map[string]any{"component": "settings", "method": "submit", "state": map[string]any{"name": "North Studio"}}
	allowed.WithHeader("Sec-Fetch-Site", "cross-site").PostJSON("/staff/settings", body).AssertStatus(403)
	allowed.PostJSON("/staff/settings", body).AssertOK().AssertJSONPath("submitted.state.name", "North Studio").
		AssertHeader("X-Middleware-Trace", "global,base,first,second")
	allowed.Get("/staff/settings").AssertOK().AssertProp("page.schema.0.props.state.name", "North Studio")
	allowed.WithHeader("X-Inertia", "true").PostJSON("/staff/settings", body).AssertBadRequest()
	allowed.Post("/staff/settings", nil).AssertStatus(http.StatusUnsupportedMediaType)
	allowed.PostJSON("/staff/settings", map[string]any{"padding": strings.Repeat("x", 512*1024)}).AssertStatus(http.StatusRequestEntityTooLarge)
}

func TestPagesGetTheirErrorNotificationsByStatusCodeOutsideDebugMode(t *testing.T) {
	panels := []laravel.Package{
		filament.NewPanel("admin").
			RegisterErrorNotification("An error occurred", func(*filament.Context) (string, error) { return "Please try again.", nil }).
			RegisterErrorNotificationFor(404, "Record not found", "It may have been deleted.").
			HiddenErrorNotification(403).
			DisabledErrorNotification(503).
			Pages(
				filament.NewPage("dashboard"),
				filament.NewPage("reports").RegisterErrorNotificationFor(404, "Report missing", "").DisabledErrorNotification(403),
				filament.NewPage("audit").ErrorNotifications(false),
			),
		filament.NewPanel("office").ErrorNotifications(false),
	}
	client := laraveltest.New(t, laravel.Options{
		Packages: panels,
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Web.Append(inertia.Middleware{})
		},
		Views: fstest.MapFS{"app.html": {Data: []byte(rootView)}},
	}, laraveltest.Env(map[string]string{"APP_DEBUG": "false", "DATABASE_URL": ""})).WithHeader("X-Inertia", "true")

	client.Get("/admin/dashboard").AssertJSONPath("props.page.errorNotifications", map[string]any{
		"":    map[string]any{"title": "An error occurred", "body": "Please try again."},
		"403": map[string]any{"hidden": true},
		"404": map[string]any{"title": "Record not found", "body": "It may have been deleted."},
		"419": map[string]any{"title": "This page has expired", "body": "Reload the page to continue."},
		"503": map[string]any{"disabled": true},
	})
	client.Get("/admin/reports").
		AssertJSONPath("props.page.errorNotifications.404", map[string]any{"title": "Report missing"}).
		AssertJSONPath("props.page.errorNotifications.403", map[string]any{"disabled": true}).
		AssertJSONPath("props.page.errorNotifications.503", map[string]any{"disabled": true})
	client.Get("/admin/audit").AssertJSONMissingPath("props.page.errorNotifications")
	client.Get("/office/dashboard").AssertJSONMissingPath("props.page.errorNotifications")

	newClient(t, filament.NewPanel("admin")).WithHeader("X-Inertia", "true").
		Get("/admin/dashboard").AssertJSONMissingPath("props.page.errorNotifications")
}
