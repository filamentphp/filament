package filament_test

import (
	"context"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestRelatedWritesUseOnlyNestedRoutesAndTheChildReadIdentifier(t *testing.T) {
	for _, name := range []string{"Reports", "Members"} {
		t.Run(name, func(t *testing.T) {
			teams := filament.NewResource[linkTeam]().Slug("teams")
			members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship(name)).Slug("members").Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
				ReadIdentifierUsing(func(_ context.Context, member *linkMember) (string, error) { return member.Name, nil }).
				Actions(actions.NewCreateAction().MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
					data["name"] = strings.ToUpper(data["name"].(string))
					return data, nil
				}), actions.NewEditAction().RequiresReadIdentifier(true), actions.NewDeleteAction()).
				API(filament.NewAPI().Create(true).Update(true).Delete(true))
			client := newClient(t, filament.NewPanel("staff").Resources(members, teams)).ActingAs(&projectUser{ID: 1})
			if err := db.Table("link_teams").Insert(client.Context(), db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
				t.Fatal(err)
			}
			const flat = "/api/staff/members"
			const path = "/api/staff/teams/7/members"
			const other = "/api/staff/teams/12/members"
			const create = `{"data":{"type":"members","attributes":{"name":"Ada"}}}`
			client.Do(writeRequest("POST", flat, create)).AssertNotFound()
			teams.AuthorizeRecordUsing(func(context.Context, *linkTeam) error { return auth.Allow(false) })
			client.Do(writeRequest("POST", path, create)).AssertForbidden()
			teams.AuthorizeRecordUsing(func(context.Context, *linkTeam) error { return nil })
			created := client.Do(writeRequest("POST", path, create)).AssertCreated().AssertJSONPath("data.attributes.name", "ADA")
			id := created.JSON[map[string]any]()["data"].(map[string]any)["id"].(string)
			if found, err := model.Related[linkMember](&linkTeam{ID: 7}, db.ColumnName(name)).Sole(client.Context()); err != nil || found.Name != "ADA" {
				t.Fatalf("got %+v, %v, want a linked member", found, err)
			}
			client.Do(writeRequest("GET", flat+"/"+id, "")).AssertNotFound()
			client.Do(writeRequest("GET", other+"/"+id, "")).AssertNotFound()
			read := client.Do(writeRequest("GET", path+"/"+id, "")).AssertOK().JSON[map[string]any]()
			identifier := read["data"].(map[string]any)["meta"].(map[string]any)["readIdentifier"].(string)
			edit := `{"data":{"type":"members","id":"` + id + `","attributes":{"name":"Bea"}},"meta":{"readIdentifier":"` + identifier + `"}}`
			client.Do(writeRequest("PATCH", flat+"/"+id, edit)).AssertNotFound()
			client.Do(writeRequest("PATCH", other+"/"+id, edit)).AssertNotFound()
			client.Do(writeRequest("PATCH", path+"/"+id, edit)).AssertOK().AssertJSONPath("data.attributes.name", "Bea")
			client.Do(writeRequest("PATCH", path+"/"+id, edit)).AssertStatus(409)
			client.Do(writeRequest("PATCH", other+"/"+id, edit)).AssertNotFound()
			stale := `{"meta":{"readIdentifier":"` + identifier + `"}}`
			client.Do(writeRequest("DELETE", path+"/"+id, stale)).AssertStatus(409)
			client.Do(writeRequest("DELETE", other+"/"+id, stale)).AssertNotFound()
			client.Do(writeRequest("DELETE", flat+"/"+id, "")).AssertNotFound()
			client.Do(writeRequest("DELETE", other+"/"+id, "")).AssertNotFound()
			client.Do(writeRequest("DELETE", path+"/"+id, "")).AssertOK()
			client.Do(writeRequest("PATCH", path+"/"+id, edit)).AssertNotFound()
			client.Do(writeRequest("DELETE", path+"/"+id, stale)).AssertNotFound()
			client.AssertDatabaseCount("link_members", 0)
			// Agent tools read and write the same records under the team that they name.
			ctx := auth.WithUser(client.Context(), &projectUser{ID: 1})
			tools, err := agents.NewResourceTools().Resource("members", "list", "update").Tools(ctx, "staff")
			if err != nil {
				t.Fatal(err)
			}
			output, _ := newToolRunner(client).run(ctx, t, tools, "members_list", map[string]any{"link_team": "7"})
			if diff := gocmp.Diff(client.WithHeader("Accept", apiMediaType).Get(path).JSON[map[string]any](), output); diff != "" {
				t.Errorf("members_list (-api +tool):\n%s", diff)
			}
		})
	}
}

func TestRelatedWriteReceiptsAreScopedToTheTenantAndParent(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams").ScopeToTenant(false)
	allowed := true
	guard := func(context.Context, *linkMember, filament.ActionRequest[map[string]any]) error {
		return auth.Allow(allowed)
	}
	creates, deletes := 0, 0
	add := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(guard).Using(func(ctx *filament.Context, member *linkMember) error {
		creates++
		if filament.ActionReceiptID(ctx) == "" {
			t.Fatal("missing create receipt")
		}

		return model.Create(ctx, member)
	})
	remove := actions.NewDeleteAction().Retryable(true).AuthorizeResultUsing(guard).Before(func(ctx *filament.Context) error {
		deletes++
		if filament.ActionReceiptID(ctx) == "" {
			t.Fatal("missing delete receipt")
		}

		return nil
	})
	members := filament.NewResource[linkMember]().ParentResource(teams.AsParent().Relationship("Members")).Slug("members").Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Actions(add, actions.NewEditAction(), remove).
		API(filament.NewAPI().Create(true).Update(true).Delete(true))
	client := newClient(t, filament.NewPanel("staff").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(teams, members)).ActingAs(&tenantMember{ID: 1, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if err := db.Table("link_teams").Insert(client.Context(), db.Values{"id": 7}, db.Values{"id": 12}); err != nil {
		t.Fatal(err)
	}
	const north = "/api/staff/north/teams/7/members"
	const south = "/api/staff/south/teams/7/members"
	const other = "/api/staff/north/teams/12/members"
	const flat = "/api/staff/north/members"
	const create = `{"data":{"type":"members","attributes":{"name":"Ada"}},"meta":{"requestId":"new-member"}}`
	const deletion = `{"meta":{"requestId":"remove-member"}}`
	const createResult = "/actions/create/results/new-member"
	const deleteResult = "/actions/delete/results/remove-member"
	created := client.Do(writeRequest("POST", north, create)).AssertCreated()
	id := created.JSON[map[string]any]()["data"].(map[string]any)["id"].(string)
	client.Do(writeRequest("POST", north, create)).AssertOK().AssertJSONPath("meta.outcome", "success").AssertJSONMissingPath("data")
	client.Do(writeRequest("POST", north, strings.Replace(create, "Ada", "Bea", 1))).AssertStatus(409)
	client.Do(writeRequest("PATCH", south+"/"+id, `{"data":{"type":"members","id":"`+id+`","attributes":{"name":"Bea"}}}`)).AssertNotFound()
	client.Do(writeRequest("DELETE", south+"/"+id, deletion)).AssertNotFound()
	client.Do(writeRequest("DELETE", other+"/"+id, deletion)).AssertNotFound()
	client.AssertDatabaseCount("link_members", 1).AssertDatabaseCount("team_links", 1)
	for range 2 {
		client.Do(writeRequest("DELETE", north+"/"+id, deletion)).AssertOK().AssertJSONPath("meta.outcome", "success")
	}
	client.AssertDatabaseCount("link_members", 0)
	for _, result := range []string{createResult, deleteResult} {
		client.Do(writeRequest("GET", north+result, "")).AssertOK().AssertJSONPath("meta.outcome", "success")
		for _, path := range []string{south, other, flat} {
			client.Do(writeRequest("GET", path+result, "")).AssertNotFound()
		}
	}
	allowed = false
	client.Do(writeRequest("POST", north, create)).AssertForbidden()
	client.Do(writeRequest("DELETE", north+"/"+id, deletion)).AssertForbidden()
	client.Do(writeRequest("GET", north+createResult, "")).AssertForbidden()
	client.Do(writeRequest("GET", north+deleteResult, "")).AssertForbidden()
	allowed = true
	teams.AuthorizeRecordUsing(func(context.Context, *linkTeam) error { return auth.Allow(false) })
	client.Do(writeRequest("GET", north+createResult, "")).AssertForbidden()
	client.Do(writeRequest("GET", north+deleteResult, "")).AssertForbidden()
	if creates != 1 || deletes != 1 {
		t.Fatalf("got %d creates and %d deletes, want one of each", creates, deletes)
	}
}
