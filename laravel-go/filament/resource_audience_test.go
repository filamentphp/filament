package filament_test

import (
	"fmt"
	"strings"
	"testing"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestResourceAudienceSharesEachNamedRecordAudienceAcrossResourcesAndCustomPagesInThePanel(t *testing.T) {
	components := func(subject *filament.Subject) []filament.Component {
		return []filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{
				collaboration.ForRecord[panelUser]().MentionableUsersUsing(func(*filament.Context, *panelUser, string) ([]panelUser, error) {
					return []panelUser{{ID: 2}}, nil
				}),
				collaboration.ForRecord[panelUser]().Name("private"),
			}),
			schemas.PresenceForRecord().Subject(subject),
			schemas.PresenceForRecord().Key("private").Name("private").Subject(subject),
		}
	}
	subject := filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) {
		return &tenantProject{ID: 42}, nil
	})
	content := components(subject)
	projects := filament.NewResource[tenantProject]().Slug("projects").
		AuthorizeParticipantUsing(func(ctx *filament.Context, participant *panelUser) error {
			record, err := ctx.Subject[tenantProject]()
			if err != nil {
				return err
			}

			return auth.Allow(participant.Name != "" && participant.Membership != "denied" && record.ID == 42)
		}).Pages(map[string]*filament.Page{
		"activity": filament.NewResourcePage("activity").Content(content),
		"other": filament.NewResourcePage("other").Content(components(filament.NewSubject[panelUser]().ResolveUsing(func(*filament.Context) (*panelUser, error) {
			return &panelUser{ID: 1}, nil
		}))),
		"unsaved": filament.NewResourcePage("unsaved").Content(components(filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) {
			return &tenantProject{}, nil
		}))),
		"missing": filament.NewResourcePage("missing").Content(components(filament.NewSubject[tenantProject]())),
	})
	archive := filament.NewResource[tenantProject]().Slug("archive").
		AuthorizeNamedParticipantUsing("private", func(_ *filament.Context, participant *panelUser) error {
			return auth.Allow(participant.Membership == "denied")
		}).Pages(map[string]*filament.Page{"activity": filament.NewResourcePage("activity").Content(content)})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](func(user *panelUser) bool { return user.Membership != "blocked" }).
		Resources(projects, archive).Pages(filament.NewPage("outside").Content(content))
	other := filament.NewPanel("other").CanAccessPanel[panelUser](true).Pages(filament.NewPage("outside").Content(content))
	client := newClient(t, panel, other)
	seedDiscussion(t, client)
	alice, bob := client.ActingAs(&panelUser{ID: 1}), client.NewBrowser().ActingAs(&panelUser{ID: 2})
	const path = "/admin/projects/activity"
	page := alice.Get(path).AssertOK().AssertPropCount("page.schema.0.props.sources", 1).
		AssertProp("page.schema.0.props.sources.0.key", "discussion").
		AssertPropMissing("page.schema.2.props.subscription")
	scope := page.Prop[string]("page.schema.0.props.sources.0.props.scope")
	presenceScope := page.Prop[string]("page.schema.1.props.subscription.scope")
	mentions := func() *webtest.Response {
		return alice.PostJSON(path, call("timeline", "discussion:searchMentions", map[string]any{"scope": scope, "search": "Bo"}, nil))
	}
	heartbeat := func(scope string) map[string]any {
		return call("presence", "filament:presence", map[string]any{"scope": scope, "tab": presenceTab}, nil)
	}
	bobScope := bob.Get(path).AssertOK().Prop[string]("page.schema.1.props.subscription.scope")
	bob.PostJSON(path, heartbeat(bobScope)).AssertOK()
	alice.PostJSON(path, heartbeat(presenceScope)).AssertOK().AssertJSONPath("result.0.name", "Bob")
	mentions().AssertOK().AssertJSONCount("result", 1).AssertJSONPath("result.0.name", "Bob")
	for _, membership := range []string{"denied", "blocked"} {
		if _, err := db.Table("panel_users").WhereEq("id", 2).Update(client.Context(), db.Values{"membership": membership}); err != nil {
			t.Fatal(err)
		}
		mentions().AssertOK().AssertJSONCount("result", 0)
		alice.PostJSON(path, heartbeat(presenceScope)).AssertOK().AssertJSONCount("result", 0)
	}
	// Other models, unsaved or missing records and other panels have no registered audience.
	for _, url := range []string{"/admin/projects/other", "/admin/projects/unsaved", "/admin/projects/missing", "/other/outside"} {
		alice.Get(url).AssertOK().AssertPropCount("page.schema.0.props.sources", 0).
			AssertPropMissing("page.schema.1.props.subscription")
	}
	for _, url := range []string{"/admin/outside", "/admin/archive/activity"} {
		alice.Get(url).AssertOK().AssertPropCount("page.schema.0.props.sources", 1).
			AssertProp("page.schema.0.props.sources.0.key", "discussion").
			AssertPropMissing("page.schema.2.props.subscription")
	}
	if _, err := db.Table("panel_users").WhereEq("id", 1).Update(client.Context(), db.Values{"membership": "denied"}); err != nil {
		t.Fatal(err)
	}
	for _, url := range []string{path, "/admin/outside", "/admin/archive/activity"} {
		alice.Get(url).AssertOK().AssertPropCount("page.schema.0.props.sources", 1).
			AssertProp("page.schema.0.props.sources.0.key", "private").
			AssertPropMissing("page.schema.1.props.subscription")
	}
	mentions().AssertNotFound()
	alice.PostJSON(path, heartbeat(presenceScope)).AssertForbidden()
}

func TestResourceAudienceRejectsCompetingParticipantChecks(t *testing.T) {
	allow := func(*filament.Context, *panelUser) error { return nil }
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Resources(
		filament.NewResource[tenantProject]().Slug("projects").AuthorizeNamedParticipantUsing("staff", allow),
		filament.NewResource[tenantProject]().Slug("archive").AuthorizeNamedParticipantUsing("staff", allow).AuthorizeParticipantUsing(allow),
	)
	err := startupError(panel)
	if err == nil || !strings.Contains(err.Error(), `more than one participant check`) || !strings.Contains(err.Error(), `audience "staff"`) {
		t.Fatalf("got %v, want a competing participant check problem", err)
	}
	// Removing the competing check leaves one owner per audience.
	resources := []*filament.Resource[tenantProject]{
		filament.NewResource[tenantProject]().Slug("projects").AuthorizeNamedParticipantUsing("staff", allow),
		filament.NewResource[tenantProject]().Slug("archive").AuthorizeNamedParticipantUsing("staff", allow).WithoutAuthorizeNamedParticipantUsing("staff"),
	}
	if err := startupError(filament.NewPanel("admin").CanAccessPanel[panelUser](true).Resources(resources[0], resources[1])); err != nil {
		t.Fatalf("got %v after removing the competing check", err)
	}
}

func TestComponentAudienceRejectsALocalOverrideOfARegisteredCheckAndKeepsOtherLocalChecks(t *testing.T) {
	subject := filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) {
		return &tenantProject{ID: 42}, nil
	})
	allow := func(*filament.Context, *panelUser) error { return nil }
	deny := func(*filament.Context, *panelUser) error {
		t.Error("the registered check ran instead of the rejection")

		return auth.Allow(false)
	}
	projects := filament.NewResource[tenantProject]().Slug("projects").AuthorizeParticipantUsing(deny).
		AuthorizeNamedParticipantUsing("other", func(*filament.Context, *projectAccess) error { return nil })
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Resources(projects).Pages(
		filament.NewPage("discussion").Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{collaboration.ForRecord[panelUser]().AuthorizeUsing(allow)}),
		}),
		filament.NewPage("presence").Content([]filament.Component{schemas.PresenceForRecord().Subject(subject).AuthorizeUsing(allow)}),
		filament.NewPage("mismatch").Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{collaboration.ForRecord[projectAccess]()}),
		}),
		filament.NewPage("presence-mismatch").Content([]filament.Component{schemas.PresenceForRecord().Name("other").Subject(subject)}),
		filament.NewPage("local").Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{collaboration.ForRecord[panelUser]().Name("staff").AuthorizeUsing(allow)}),
			schemas.PresenceForRecord().Name("staff").Subject(subject).AuthorizeUsing(allow),
		}),
	)
	client := newClient(t, panel)
	seedDiscussion(t, client)
	alice := client.ActingAs(&panelUser{ID: 1})
	for _, url := range []string{"/admin/discussion", "/admin/presence"} {
		response := alice.Get(url).AssertStatus(500)
		if !strings.Contains(fmt.Sprint(response.Cause), "already has a participant check") {
			t.Fatalf("%s failed with %v, want the registered check rejection", url, response.Cause)
		}
	}
	for _, url := range []string{"/admin/mismatch", "/admin/presence-mismatch"} {
		if response := alice.Get(url).AssertStatus(500); !strings.Contains(fmt.Sprint(response.Cause), "expects") {
			t.Fatalf("got %v, want a participant type error", response.Cause)
		}
	}
	local := alice.Get("/admin/local").AssertOK().AssertPropCount("page.schema.0.props.sources", 1).
		AssertProp("page.schema.0.props.sources.0.key", "staff")
	if local.Prop[string]("page.schema.1.props.subscription.scope") == "" {
		t.Fatal("the local presence check for an unregistered audience did not create a subscription")
	}
}

func TestPageCollaborationStillRequiresExplicitAuthorization(t *testing.T) {
	if _, err := collaboration.ForPage[panelUser]().Page(nil, nil, nil); err == nil {
		t.Fatal("page discussion accepted missing authorization")
	}
	if err := schemas.PresenceForPage().Validate(); err == nil {
		t.Fatal("page presence accepted missing authorization")
	}
	if err := schemas.PresenceForRecord().Key("").Validate(); err == nil {
		t.Fatal("record presence accepted a missing key")
	}
}
