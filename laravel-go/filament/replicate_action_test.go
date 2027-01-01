package filament_test

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type replicaProject struct {
	ID          int64
	Name        string
	Slug        *string
	Status      string
	CompletedAt *string
	ClientID    *int64
	Metadata    db.JSON[map[string]any]
	Tasks       []replicaTask    `model:"has_many,foreign_key=project_id"`
	Comments    []replicaComment `model:"has_many,foreign_key=project_id"`
	Tags        []replicaTag     `model:"belongs_to_many,table=replica_project_tags,parent_column=project_id,related_column=tag_id"`
	Client      *replicaClient   `model:"belongs_to"`
}

type replicaTask struct {
	ID         int64
	ProjectID  int64
	Name       string
	AssigneeID *int64
	Assignee   *replicaClient `model:"belongs_to"`
}

type replicaComment struct {
	ID        int64
	ProjectID int64
	Body      string
}

type replicaTag struct {
	ID      int64
	Name    string
	Allowed bool
}

type replicaClient struct {
	ID   int64
	Name string
}

var replicaMigration = db.Migration{Name: "2026_12_31_000000_create_replica_tables", Run: func(ctx context.Context) error {
	for _, create := range []struct {
		table   string
		columns func(*schema.Blueprint)
	}{
		{"replica_clients", func(table *schema.Blueprint) { table.String("name") }},
		{"replica_projects", func(table *schema.Blueprint) {
			table.String("name")
			table.String("slug").Nullable().Unique()
			table.String("status").Default("")
			table.String("completed_at").Nullable()
			table.Integer("client_id").Nullable()
			table.JSON("metadata").Nullable()
		}},
		{"replica_tasks", func(table *schema.Blueprint) {
			table.Integer("project_id")
			table.String("name")
			table.Integer("assignee_id").Nullable()
		}},
		{"replica_comments", func(table *schema.Blueprint) {
			table.Integer("project_id")
			table.String("body")
		}},
		{"replica_tags", func(table *schema.Blueprint) {
			table.String("name")
			table.Boolean("allowed")
		}},
		{"replica_project_tags", func(table *schema.Blueprint) {
			table.Integer("project_id")
			table.Integer("tag_id")
		}},
	} {
		if err := schema.Create(ctx, create.table, func(table *schema.Blueprint) {
			table.ID()
			create.columns(table)
		}); err != nil {
			return err
		}
	}

	return nil
}}

type replicaCase struct {
	Label, Heading, Submit, Fill, Notification, Failure string
	Denied                                              int
	Source, Replica                                     struct {
		Name, Status    string
		CompletedAt     *string `json:"completed_at"`
		Tasks, Comments []string
	}
	Cases []struct {
		Name, Outcome, Message string
		Count                  int
	}
}

func replicaExample(t *testing.T) replicaCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/replicate-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var example replicaCase
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func seedReplicaProject(t *testing.T, client *laraveltest.Client, tasks ...string) replicaProject {
	t.Helper()
	ctx := client.Context()
	project := replicaProject{Name: "Atlas", Slug: new("atlas"), Status: "active", CompletedAt: new("2026-12-01")}
	if err := model.Create(ctx, &project); err != nil {
		t.Fatal(err)
	}
	for _, name := range tasks {
		if err := model.Create(ctx, &replicaTask{ProjectID: project.ID, Name: name}); err != nil {
			t.Fatal(err)
		}
	}

	return project
}

const replicaPath = "/studio/projects"

func replicaTable(t *testing.T, replicate *filament.Action) *laraveltest.Client {
	t.Helper()
	page := filament.NewPage("projects").Content(filament.NewSchema(
		tables.NewTable().Key("table").Query[replicaProject](model.Query[replicaProject]()).Columns(tables.NewTextColumn("name")).RecordActions(replicate),
	))

	return newClient(t, filament.NewPanel("studio").Pages(page)).ActingAs(&projectUser{ID: 7})
}

func replicaRow(t *testing.T, client *laraveltest.Client, path string) map[string]any {
	t.Helper()
	component := "table"
	if path != replicaPath {
		component = "replica-projects"
	}
	records := client.PostJSON(path, call(component, "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
	if len(records) == 0 {
		t.Fatal("got no rows, want the source project")
	}
	row := records[0].(map[string]any)
	row["component"] = component

	return row
}

func replicaAction(row map[string]any) map[string]any {
	return row["recordActions"].([]any)[0].(map[string]any)
}

func openReplica(row map[string]any) map[string]any {
	request := call(replicaAction(row)["key"].(string), "prepareSurface", map[string]any{"surface": "modal"}, nil)
	request["table"] = map[string]any{"component": row["component"], "key": row["key"]}

	return request
}

func submitReplica(row map[string]any, state map[string]any) map[string]any {
	request := call(replicaAction(row)["key"].(string), "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
	request["table"] = map[string]any{"component": row["component"], "key": row["key"]}

	return request
}

func openedReplicaState(t *testing.T, response *webtest.Response) map[string]any {
	t.Helper()
	body := response.AssertOK().JSON[map[string]any]()

	return body["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["props"].(map[string]any)["state"].(map[string]any)
}

func replicaProjects(t *testing.T, client *laraveltest.Client) []replicaProject {
	t.Helper()
	projects, err := model.Query[replicaProject]().With("tasks", "comments", "tags").OrderBy("id").Get(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	return projects
}

func TestReplicateActionCopiesARecordWithoutAFormLeavingOutExcludedAttributesAndRelatedRecords(t *testing.T) {
	replicate := actions.NewReplicateAction().RequiresConfirmation(true).ExcludeAttributes([]string{"completed_at"}).
		BeforeReplicaSaved(func(ctx *filament.Context, replica *replicaProject) error {
			source, err := ctx.Subject[replicaProject]()
			if err != nil {
				return err
			}
			replica.Slug = new(*source.Slug + "-copy")

			return nil
		})
	client := replicaTable(t, replicate)
	seedReplicaProject(t, client, "Plan")
	row := replicaRow(t, client, replicaPath)
	modal := replicaAction(row)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)
	if diff := gocmp.Diff(map[string]any{"heading": "Replicate Replica Project", "description": "Are you sure you would like to do this?", "submitActionLabel": "Replicate", "cancelActionLabel": "Cancel"}, modal); diff != "" {
		t.Fatalf("modal (-want +got):\n%s", diff)
	}
	client.PostJSON(replicaPath, submitReplica(row, map[string]any{})).AssertOK().AssertJSONPath("notifications.0.title", "Replicated").
		AssertJSONMissingPath("result.actionSuccess.redirectUrl")

	projects := replicaProjects(t, client)
	if len(projects) != 2 {
		t.Fatalf("got %d projects, want the source and its copy", len(projects))
	}
	replica := projects[1]
	if replica.Name != "Atlas" || *replica.Slug != "atlas-copy" || replica.Status != "active" || replica.CompletedAt != nil || len(replica.Tasks) != 0 {
		t.Fatalf("got %+v, want a copy without its completion date or tasks", replica)
	}
	if *projects[0].Slug != "atlas" || len(projects[0].Tasks) != 1 {
		t.Fatalf("got %+v, want the source unchanged", projects[0])
	}
}

func TestReplicateActionUsesMutateRecordDataUsingToChangeTheCopyWithoutAForm(t *testing.T) {
	for _, emptySchema := range []bool{false, true} {
		t.Run(strconv.FormatBool(emptySchema), func(t *testing.T) {
			replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}).MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
				data["slug"], data["status"] = "atlas-2", "draft"

				return data, nil
			})
			if emptySchema {
				replicate.Schema(filament.NewSchema())
			}
			client := replicaTable(t, replicate)
			seedReplicaProject(t, client)
			client.PostJSON(replicaPath, submitReplica(replicaRow(t, client, replicaPath), map[string]any{})).AssertOK()

			replica := replicaProjects(t, client)[1]
			if replica.Slug == nil || *replica.Slug != "atlas-2" || replica.Status != "draft" || replica.CompletedAt == nil || *replica.CompletedAt != "2026-12-01" {
				t.Fatalf("got %+v, want only the changed values on the copy", replica)
			}
		})
	}
}

func TestReplicateActionPreservesInPlaceNestedJSONMutationsWithoutAForm(t *testing.T) {
	for _, emptySchema := range []bool{false, true} {
		t.Run(strconv.FormatBool(emptySchema), func(t *testing.T) {
			replicate := actions.NewReplicateAction().MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
				metadata := data["metadata"].(map[string]any)
				metadata["settings"].(map[string]any)["theme"] = "dark"
				metadata["labels"].([]any)[0] = "copy"

				return data, nil
			})
			if emptySchema {
				replicate.Schema(filament.NewSchema())
			}
			client := replicaTable(t, replicate)
			original := map[string]any{"settings": map[string]any{"theme": "light"}, "labels": []any{"source", "shared"}}
			project := replicaProject{Name: "Atlas", Metadata: db.NewJSON(original)}
			if err := model.Create(client.Context(), &project); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(replicaPath, submitReplica(replicaRow(t, client, replicaPath), map[string]any{})).AssertOK().
				AssertJSONPath("notifications.0.title", "Replicated")

			projects := replicaProjects(t, client)
			if len(projects) != 2 {
				t.Fatalf("got %d projects, want the source and its copy", len(projects))
			}
			changed := map[string]any{"settings": map[string]any{"theme": "dark"}, "labels": []any{"copy", "shared"}}
			if diff := gocmp.Diff(changed, projects[1].Metadata.V); diff != "" {
				t.Fatalf("copy metadata (-want +got):\n%s", diff)
			}
			if diff := gocmp.Diff(original, projects[0].Metadata.V); diff != "" {
				t.Fatalf("source metadata (-want +got):\n%s", diff)
			}
		})
	}
}

func TestReplicateActionFillsTheFormFromTheSourceAndCopiesTheOwnedRecordsItLists(t *testing.T) {
	var seen []int64
	replicate := actions.NewReplicateAction().Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewTextInput("slug").Required(true),
		forms.NewRepeater("tasks").Relationship[replicaProject, replicaTask]("tasks").Schema([]filament.Component{forms.NewTextInput("name")}),
	)).ExcludeAttributes([]string{"slug"}).
		MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = data["name"].(string) + " (copy)"

			return data, nil
		}).
		After(func(ctx *filament.Context) error {
			replica, err := ctx.Subject[replicaProject]()
			if err != nil {
				return err
			}
			source, err := filament.ReplicaSource[replicaProject](ctx)
			if err != nil {
				return err
			}
			if parent, err := ctx.ParentSubject[replicaProject](); err != nil || parent != nil {
				t.Fatalf("got parent %+v, %v, want no relationship owner", parent, err)
			}
			seen = append(seen, replica.ID, source.ID)

			return nil
		}).
		SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
			replica, err := ctx.Subject[replicaProject]()
			if err != nil {
				return "", err
			}
			source, err := filament.ReplicaSource[replicaProject](ctx)
			if err != nil {
				return "", err
			}

			return "/studio/projects/" + strconv.FormatInt(replica.ID, 10) + "?from=" + strconv.FormatInt(source.ID, 10), nil
		}).
		SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
			source, err := filament.ReplicaSource[replicaProject](ctx)
			if err != nil {
				return "", err
			}

			return "Copied " + source.Name, nil
		})
	client := replicaTable(t, replicate)
	seedReplicaProject(t, client, "Plan")
	source := replicaProjects(t, client)[0]
	row := replicaRow(t, client, replicaPath)
	state := openedReplicaState(t, client.PostJSON(replicaPath, openReplica(row)))
	if diff := gocmp.Diff(map[string]any{"name": "Atlas (copy)", "slug": nil, "tasks": []any{"0"}, "tasks.0._record": nil, "tasks.0.name": "Plan"}, state); diff != "" {
		t.Fatalf("state (-want +got):\n%s", diff)
	}

	client.PostJSON(replicaPath, submitReplica(row, state)).AssertOK().AssertJSONPathWhere("result.errors.slug", func(message string) bool { return message != "" })
	client.AssertDatabaseCount("replica_projects", 1)

	state["slug"] = "atlas-copy"
	response := client.PostJSON(replicaPath, submitReplica(row, state)).AssertOK().AssertJSONPath("notifications.0.title", "Copied Atlas")
	client.AssertDatabaseCount("replica_projects", 2)
	projects := replicaProjects(t, client)
	replica := projects[1]
	response.AssertJSONPath("result.actionSuccess.redirectUrl", "/studio/projects/"+strconv.FormatInt(replica.ID, 10)+"?from="+strconv.FormatInt(source.ID, 10))
	// After reads the copy and its source.
	if diff := gocmp.Diff([]int64{replica.ID, source.ID}, seen); diff != "" {
		t.Fatalf("After saw (-want +got):\n%s", diff)
	}
	if replica.Name != "Atlas (copy)" || *replica.Slug != "atlas-copy" || replica.Status != "active" ||
		len(replica.Tasks) != 1 || replica.Tasks[0].ID == source.Tasks[0].ID || replica.Tasks[0].ProjectID != replica.ID || replica.Tasks[0].Name != "Plan" {
		t.Fatalf("got %+v, want a copy with a new task", replica)
	}
	if diff := gocmp.Diff(source.Tasks, projects[0].Tasks); diff != "" {
		t.Fatalf("source tasks (-want +got):\n%s", diff)
	}

	// A forged selector can't move the source's task to the copy.
	state["slug"], state["tasks.0._record"] = "atlas-forged", source.Tasks[0].ID
	client.PostJSON(replicaPath, submitReplica(row, state)).AssertOK().AssertJSONMissingPath("notifications")
	client.AssertDatabaseCount("replica_projects", 2).AssertDatabaseHas("replica_tasks", db.Values{"id": source.Tasks[0].ID, "project_id": source.ID})
}

func TestReplicateActionClearsExcludedRootAttributesAtAliasedAndNestedStatePaths(t *testing.T) {
	for _, changed := range []bool{false, true} {
		t.Run(strconv.FormatBool(changed), func(t *testing.T) {
			replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug", "completed_at", "name"}).Schema(filament.NewSchema(
				forms.NewTextInput("permalink").Attribute("slug"),
				schemas.NewSection("Details").StatePath("details").Schema([]filament.Component{
					forms.NewTextInput("completed").Attribute("completed_at"),
				}),
				forms.NewRepeater("tasks").Relationship[replicaProject, replicaTask]("tasks").Schema([]filament.Component{forms.NewTextInput("name")}),
			))
			client := replicaTable(t, replicate)
			seedReplicaProject(t, client, "Plan")
			row := replicaRow(t, client, replicaPath)
			state := openedReplicaState(t, client.PostJSON(replicaPath, openReplica(row)))
			if diff := gocmp.Diff(map[string]any{"permalink": nil, "details.completed": nil, "tasks": []any{"0"}, "tasks.0._record": nil, "tasks.0.name": "Plan"}, state); diff != "" {
				t.Fatalf("state (-want +got):\n%s", diff)
			}
			var slug, completedAt *string
			if changed {
				slug, completedAt = new("atlas-copy"), new("2027-01-01")
				state["permalink"], state["details.completed"] = *slug, *completedAt
			}
			client.PostJSON(replicaPath, submitReplica(row, state)).AssertOK().AssertJSONMissingPath("result.errors").AssertJSONPath("notifications.0.title", "Replicated")

			projects := replicaProjects(t, client)
			if len(projects) != 2 {
				t.Fatalf("got %d projects, want the source and its copy", len(projects))
			}
			replica := projects[1]
			if diff := gocmp.Diff([]*string{slug, completedAt}, []*string{replica.Slug, replica.CompletedAt}); diff != "" {
				t.Fatalf("excluded attributes (-want +got):\n%s", diff)
			}
			if replica.Name != "" || len(replica.Tasks) != 1 || replica.Tasks[0].Name != "Plan" || len(projects[0].Tasks) != 1 || replica.Tasks[0].ID == projects[0].Tasks[0].ID {
				t.Fatalf("got %+v, want the root name excluded but its task copied unchanged", replica)
			}
			if source := projects[0]; source.Name != "Atlas" || source.Slug == nil || *source.Slug != "atlas" || source.CompletedAt == nil || *source.CompletedAt != "2026-12-01" || len(source.Tasks) != 1 || source.Tasks[0].Name != "Plan" {
				t.Fatalf("got %+v, want the source unchanged", source)
			}
		})
	}
}

func TestReplicateActionLinksTheCopyOnlyToTheRelatedRecordsTheUserMayStillChoose(t *testing.T) {
	replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}).Schema(filament.NewSchema(
		forms.NewSelect("tags").Multiple(true).Relationship[replicaProject, replicaTag]("tags", "name").
			AuthorizeOptionUsing(func(_ *filament.Context, record *replicaTag) error { return auth.Allow(record.Allowed) }),
	))
	client := replicaTable(t, replicate)
	project := seedReplicaProject(t, client)
	ctx := client.Context()
	tags := []replicaTag{{Name: "Design", Allowed: true}, {Name: "Legacy"}}
	for index := range tags {
		tag := &tags[index]
		if err := model.Create(ctx, tag); err != nil {
			t.Fatal(err)
		}
		if err := db.Table("replica_project_tags").Insert(ctx, db.Values{"project_id": project.ID, "tag_id": tag.ID}); err != nil {
			t.Fatal(err)
		}
	}
	row := replicaRow(t, client, replicaPath)
	state := openedReplicaState(t, client.PostJSON(replicaPath, openReplica(row)))
	if diff := gocmp.Diff([]any{strconv.FormatInt(tags[0].ID, 10)}, state["tags"]); diff != "" {
		t.Fatalf("tags (-want +got):\n%s", diff)
	}
	client.PostJSON(replicaPath, submitReplica(row, map[string]any{"tags": []any{strconv.FormatInt(tags[0].ID, 10), strconv.FormatInt(tags[1].ID, 10)}})).AssertOK().AssertJSONPathWhere("result.errors.tags", func(message string) bool { return message != "" })
	client.PostJSON(replicaPath, submitReplica(row, state)).AssertOK().AssertJSONMissingPath("result.errors").AssertJSONPath("notifications.0.title", "Replicated")

	projects := replicaProjects(t, client)
	if len(projects[1].Tags) != 1 || projects[1].Tags[0].Name != "Design" || len(projects[0].Tags) != 2 {
		t.Fatalf("got %+v, want the copy linked only to Design and the source unchanged", projects)
	}
}

func TestReplicateActionKeepsALinkedRecordInsteadOfCopyingIt(t *testing.T) {
	linked := filament.NewSchema(
		schemas.NewSection("Client").Relationship[replicaProject, replicaClient]("client").RelationshipPersistence(linkedPolicy[replicaClient]()).
			Schema([]filament.Component{forms.NewTextInput("name")}),
	)
	rejected := func(err error) bool { return err != nil && strings.Contains(err.Error(), "linked [client] record") }
	// A fixed form is rejected when a resource registers the action or a panel places it.
	func() {
		defer func() {
			if recovered, _ := recover().(error); !rejected(recovered) {
				t.Fatalf("got %v, want the form rejected when the resource registers the action", recovered)
			}
		}()
		filament.NewResource[replicaProject]().Actions(actions.NewReplicateAction().Schema(linked))
	}()
	page := filament.NewPage("projects").Content(filament.NewSchema(
		tables.NewTable().Key("table").Query[replicaProject](model.Query[replicaProject]()).RecordActions(actions.NewReplicateAction().Schema(linked)),
	))
	if err := startupError(filament.NewPanel("studio").Pages(page)); !rejected(err) {
		t.Fatalf("got %v, want the form rejected when the panel starts", err)
	}

	// A section's dynamic schema is checked when the form opens and on submit.
	client := replicaTable(t, actions.NewReplicateAction().Schema(filament.NewSchema(
		schemas.NewSection("Details").Schema(func(*filament.Context) (*filament.Schema, error) { return linked, nil }),
	)))
	project := seedReplicaProject(t, client)
	ctx := client.Context()
	owner := replicaClient{Name: "Acme"}
	if err := model.Create(ctx, &owner); err != nil {
		t.Fatal(err)
	}
	if err := model.Update(ctx, &project, db.Values{"client_id": owner.ID}); err != nil {
		t.Fatal(err)
	}
	row := replicaRow(t, client, replicaPath)
	if response := client.PostJSON(replicaPath, openReplica(row)); !slices.ContainsFunc(response.Reported, rejected) {
		t.Fatalf("opening got %d %v, want the linked layout rejected", response.Status, response.Reported)
	}
	if response := client.PostJSON(replicaPath, submitReplica(row, map[string]any{"client.name": "Changed"})); !slices.ContainsFunc(response.Reported, rejected) {
		t.Fatalf("submitting got %d %v, want the linked layout rejected", response.Status, response.Reported)
	}
	client.AssertDatabaseCount("replica_projects", 1).AssertDatabaseHas("replica_clients", db.Values{"id": owner.ID, "name": "Acme"})
}

func TestReplicateActionRejectsALinkedLayoutRevealedByMutateRecordDataUsing(t *testing.T) {
	for _, reveal := range []bool{false, true} {
		t.Run(strconv.FormatBool(reveal), func(t *testing.T) {
			mutated := false
			replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}).Schema(filament.NewSchema(
				forms.NewTextInput("status"),
				schemas.NewSection("Details").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					if ctx.String("status") != "draft" {
						return filament.NewSchema(), nil
					}

					return filament.NewSchema(
						schemas.NewSection("Client").Relationship[replicaProject, replicaClient]("client").RelationshipPersistence(linkedPolicy[replicaClient]()).
							Schema([]filament.Component{forms.NewTextInput("name")}),
					), nil
				}),
			)).MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
				mutated = true
				if reveal {
					data["status"] = "draft"
				}

				return data, nil
			})
			client := replicaTable(t, replicate)
			project := seedReplicaProject(t, client)
			owner := replicaClient{Name: "Acme"}
			if err := model.Create(client.Context(), &owner); err != nil {
				t.Fatal(err)
			}
			if err := model.Update(client.Context(), &project, db.Values{"client_id": owner.ID}); err != nil {
				t.Fatal(err)
			}

			response := client.PostJSON(replicaPath, openReplica(replicaRow(t, client, replicaPath)))
			if !mutated {
				t.Fatal("got no mutation, want the callback to run before the final schema is checked")
			}
			if reveal {
				rejected := func(err error) bool { return err != nil && strings.Contains(err.Error(), "linked [client] record") }
				if !slices.ContainsFunc(response.Reported, rejected) {
					t.Fatalf("opening got %d %v, want the linked layout revealed by mutation rejected", response.Status, response.Reported)
				}
			} else if state := openedReplicaState(t, response); state["status"] != "active" {
				t.Fatalf("got %v, want the source status in the allowed form", state)
			}
			client.AssertDatabaseCount("replica_projects", 1).
				AssertDatabaseHas("replica_projects", db.Values{"id": project.ID, "status": "active", "client_id": owner.ID}).
				AssertDatabaseHas("replica_clients", db.Values{"id": owner.ID, "name": "Acme"})
		})
	}
}

func TestReplicateActionRejectsALinkedRecordNestedInACopiedRepeaterItem(t *testing.T) {
	items := []filament.Component{
		forms.NewTextInput("name"),
		schemas.NewSection("Assignee").Key("assignee").StatePath("assignee").Relationship[replicaTask, replicaClient]("assignee").RelationshipPersistence(linkedPolicy[replicaClient]()).
			Schema([]filament.Component{forms.NewTextInput("name")}),
	}
	rejected := func(err error) bool { return err != nil && strings.Contains(err.Error(), "linked [assignee] record") }
	// Without rows, nothing loads the nested layout, so only the form's declaration reveals it.
	fixed := filament.NewPage("projects").Content(filament.NewSchema(
		tables.NewTable().Key("table").Query[replicaProject](model.Query[replicaProject]()).RecordActions(actions.NewReplicateAction().Schema(filament.NewSchema(
			forms.NewRepeater("tasks").Relationship[replicaProject, replicaTask]("tasks").Schema(items),
		))),
	))
	if err := startupError(filament.NewPanel("studio").Pages(fixed)); !rejected(err) {
		t.Fatalf("got %v, want the nested linked layout rejected when the panel starts", err)
	}

	// A dynamic item schema is checked when the form opens and on submit.
	client := replicaTable(t, actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}).Schema(filament.NewSchema(
		forms.NewRepeater("tasks").Relationship[replicaProject, replicaTask]("tasks").Schema(func(*filament.Context) ([]filament.Component, error) { return items, nil }),
	)))
	seedReplicaProject(t, client, "Plan")
	row := replicaRow(t, client, replicaPath)
	if response := client.PostJSON(replicaPath, openReplica(row)); !slices.ContainsFunc(response.Reported, rejected) {
		t.Fatalf("opening got %d %v, want the nested linked layout rejected", response.Status, response.Reported)
	}
	state := map[string]any{"tasks": []any{"0"}, "tasks.0._record": nil, "tasks.0.name": "Plan", "tasks.0.assignee.name": "Acme"}
	if response := client.PostJSON(replicaPath, submitReplica(row, state)); !slices.ContainsFunc(response.Reported, rejected) {
		t.Fatalf("submitting got %d %v, want the nested linked layout rejected", response.Status, response.Reported)
	}
	client.AssertDatabaseCount("replica_projects", 1).AssertDatabaseCount("replica_clients", 0)
}

func TestReplicateActionChecksViewCreateAndReplicateAccessToTheSourceOnTheServer(t *testing.T) {
	for _, denied := range []string{"", "view", "create", "replicate"} {
		t.Run(cmp.Or(denied, "allowed"), func(t *testing.T) {
			deny := ""
			projects := filament.NewResource[replicaProject]().
				AuthorizeRecordUsing(func(context.Context, *replicaProject) error { return auth.Allow(deny != "view") }).
				AuthorizeCreateUsing(func(context.Context) error { return auth.Allow(deny != "create") }).
				AuthorizeReplicateUsing(func(context.Context, *replicaProject) error { return auth.Allow(deny != "replicate") }).
				Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}))).
				Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})
			client := newClient(t, filament.NewPanel("studio").Resources(projects)).ActingAs(&projectUser{ID: 7})
			seedReplicaProject(t, client)
			const path = "/studio/replica-projects"
			row := replicaRow(t, client, path)
			deny = denied

			fresh := replicaRow(t, client, path)
			if offered := fresh["recordActions"] != nil && replicaAction(fresh)["hidden"] != true; offered != (denied == "") {
				t.Fatalf("got the action offered %v, want %v", offered, denied == "")
			}
			status := http.StatusOK
			if denied != "" {
				status = http.StatusNotFound
			}
			client.PostJSON(path, openReplica(row)).AssertStatus(status)
			client.PostJSON(path, submitReplica(row, map[string]any{})).AssertStatus(status)
			if denied == "" {
				client.AssertDatabaseCount("replica_projects", 2)
			} else {
				client.AssertDatabaseCount("replica_projects", 1)
			}
		})
	}
}

func TestReplicateActionRestrictsCopiesWithAuthorizeReplicateUsing(t *testing.T) {
	projects := filament.NewResource[replicaProject]().AuthorizeReplicateUsing(func(_ context.Context, record *replicaProject) error {
		return auth.Allow(record.Status == "active")
	})
	ctx := context.Background()
	if allowed, err := projects.CanReplicate(ctx, &replicaProject{Status: "active"}); err != nil || !allowed {
		t.Fatalf("got %v, %v, want an active project allowed", allowed, err)
	}
	if allowed, err := projects.CanReplicate(ctx, &replicaProject{Status: "archived"}); err != nil || allowed {
		t.Fatalf("got %v, %v, want an archived project denied", allowed, err)
	}
	if _, denied := errors.AsType[*auth.Denial](projects.AuthorizeReplicate(ctx, &replicaProject{Status: "archived"})); !denied {
		t.Fatal("got no denial, want the original decision")
	}
}

func TestReplicateActionRejectsADataSourceResource(t *testing.T) {
	source := filament.NewDataSource().Name("countries").CreateUsing(func(*filament.Context, map[string]any) (filament.Record, error) { return filament.Record{}, nil })
	for name, test := range map[string]struct {
		configure func()
		want      string
	}{
		"resource": {func() { filament.NewResourceFromSource(source).Actions(actions.NewReplicateAction()) }, "filament: a replicate action requires a model-backed resource"},
		"source":   {func() { actions.NewReplicateAction().Source(source) }, "filament: Source requires a create, edit or delete action supported by the data source"},
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); recovered != test.want {
					t.Fatalf("got %v, want %q", recovered, test.want)
				}
			}()
			test.configure()
		})
	}
}

func TestReplicateActionStopsTheCopyWhenAHookHalts(t *testing.T) {
	replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug"}).Before(func(*filament.Context) error {
		return filament.Halt("Upgrade to copy projects.")
	})
	client := replicaTable(t, replicate)
	seedReplicaProject(t, client)
	client.PostJSON(replicaPath, submitReplica(replicaRow(t, client, replicaPath), map[string]any{})).AssertOK().
		AssertJSONPath("result.outcome", "halt").AssertJSONPath("result.message", "Upgrade to copy projects.").AssertJSONMissingPath("notifications")
	client.AssertDatabaseCount("replica_projects", 1)
}

func TestReplicateActionRunsWithoutAPage(t *testing.T) {
	client := newClient(t).ActingAs(&projectUser{ID: 7})
	project := seedReplicaProject(t, client)
	replica, err := actions.NewReplicateAction().Record[replicaProject](&project).ExcludeAttributes([]string{"slug"}).
		MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = "Atlas II"

			return data, nil
		}).RunRecord[replicaProject](client.Context())
	if err != nil || replica == nil || replica.ID == 0 || replica.ID == project.ID || replica.Name != "Atlas II" || replica.Slug != nil || replica.Status != "active" {
		t.Fatalf("got %+v, %v, want a saved copy named Atlas II without a slug", replica, err)
	}
	client.AssertDatabaseHas("replica_projects", db.Values{"id": replica.ID, "name": "Atlas II"})
}

func TestReplicateActionOpensTheCopyFromARecordPageWhenTheUserMayEditIt(t *testing.T) {
	for _, test := range []struct{ canEdit, stay bool }{{true, false}, {false, false}, {true, true}} {
		t.Run("edit="+strconv.FormatBool(test.canEdit)+"/stay="+strconv.FormatBool(test.stay), func(t *testing.T) {
			replicate := actions.NewReplicateAction().ExcludeAttributes([]string{"slug"})
			if test.stay {
				replicate.WithoutSuccessRedirectURL()
			}
			projects := filament.NewResource[replicaProject]().RecordTitleAttribute("name").
				AuthorizeEditUsing(func(context.Context, *replicaProject) error { return auth.Allow(test.canEdit) }).
				Form(filament.NewSchema(forms.NewTextInput("name"))).
				Pages(map[string]*filament.Page{
					"view": filament.NewViewRecord("/{record}").HeaderActions(replicate),
					"edit": filament.NewEditRecord("/{record}/edit"),
				})
			client := newClient(t, filament.NewPanel("studio").Resources(projects)).ActingAs(&projectUser{ID: 7})
			project := seedReplicaProject(t, client)
			path := "/studio/replica-projects/" + strconv.FormatInt(project.ID, 10)
			client.Get(path).AssertOK().AssertProp("page.headerActions.0.surfaces.modal.props.heading", "Replicate Atlas")
			response := client.PostJSON(path, call("headerActions.replicate", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{})}, nil)).AssertOK()
			client.AssertDatabaseCount("replica_projects", 2)
			if test.canEdit && !test.stay {
				replica := replicaProjects(t, client)[1]
				response.AssertJSONPath("result.actionSuccess.redirectUrl", client.Get(path).Request.Root()+"/studio/replica-projects/"+strconv.FormatInt(replica.ID, 10)+"/edit")
			} else {
				response.AssertJSONMissingPath("result.actionSuccess.redirectUrl")
			}
		})
	}
}

func TestReplicateActionKeepsTheCopyOfANestedRecordInItsParent(t *testing.T) {
	courses, lessons, _ := nestedResources()
	lessons.Table(tables.NewTable().Columns(tables.NewTextColumn("title")).RecordActions(actions.NewReplicateAction()))
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)
	const path = "/admin/courses/1/lessons"
	component := client.Get(path).AssertOK().Prop[string]("page.schema.0.key")
	records := client.PostJSON(path, call(component, "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
	row := records[0].(map[string]any)
	row["component"] = component
	if row["key"] != "11" {
		t.Fatalf("got row %v, want lesson 11", row["key"])
	}

	// Lesson 11 belongs to course 1, so it can't be copied from course 2.
	client.PostJSON("/admin/courses/2/lessons", submitReplica(row, map[string]any{})).AssertNotFound()
	client.AssertDatabaseMissing("lessons", db.Values{"title": "Syntax", "course_id": 2})

	client.PostJSON(path, submitReplica(row, map[string]any{})).AssertOK().AssertJSONPath("notifications.0.title", "Replicated")
	copies, err := model.Query[lesson]().Where("title", "=", "Syntax").Where("id", "!=", 11).Get(client.Context())
	if err != nil || len(copies) != 1 || copies[0].CourseID != 1 {
		t.Fatalf("got %+v, %v, want one copy in course 1", copies, err)
	}
}

func TestReplicateActionKeepsTheCopyInTheRelationshipOfARelatedRecordsPage(t *testing.T) {
	tasks := filament.NewResource[replicaTask]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	tags := filament.NewResource[replicaTag]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	withReplicate := func(table *tables.Table) *tables.Table { return table.RecordActions(actions.NewReplicateAction()) }
	projects := filament.NewResource[replicaProject]().Pages(map[string]*filament.Page{
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[replicaProject, replicaTask]("tasks").RelatedResource(tasks).Table(withReplicate),
		"tags":  filament.NewManageRelatedRecords("/{record}/tags").Relationship[replicaProject, replicaTag]("tags").RelatedResource(tags).Table(withReplicate),
	})
	client := newClient(t, filament.NewPanel("studio").Resources(projects, tasks, tags)).ActingAs(&projectUser{ID: 7})
	project := seedReplicaProject(t, client, "Plan")
	tag := replicaTag{Name: "Urgent", Allowed: true}
	if err := model.Create(client.Context(), &tag); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("replica_project_tags").Insert(client.Context(), db.Values{"project_id": project.ID, "tag_id": tag.ID}); err != nil {
		t.Fatal(err)
	}

	for _, relationship := range []string{"tasks", "tags"} {
		path := "/studio/replica-projects/" + strconv.FormatInt(project.ID, 10) + "/" + relationship
		component := client.Get(path).AssertOK().Prop[string]("page.schema.0.key")
		records := client.PostJSON(path, call(component, "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
		row := records[0].(map[string]any)
		row["component"] = component
		client.PostJSON(path, submitReplica(row, map[string]any{})).AssertOK().AssertJSONPath("notifications.0.title", "Replicated")
	}

	source := replicaProjects(t, client)[0]
	if len(source.Tasks) != 2 || source.Tasks[1].Name != "Plan" || len(source.Tags) != 2 || source.Tags[1].Name != "Urgent" || source.Tags[1].ID == tag.ID {
		t.Fatalf("got %+v, want a copied task and a copied tag in the project's relationships", source)
	}
}

func TestReplicateActionKeepsTheOwnerSourceAndCopyDistinctThroughoutItsCallbacks(t *testing.T) {
	for _, withForm := range []bool{false, true} {
		for _, customWrite := range []bool{false, true} {
			t.Run("form="+strconv.FormatBool(withForm)+"/using="+strconv.FormatBool(customWrite), func(t *testing.T) {
				var seen []string
				sourceTask := replicaTask{ProjectID: 7, Name: "Plan"}
				check := func(ctx *filament.Context, saved bool) *replicaTask {
					t.Helper()
					source, err := filament.ReplicaSource[replicaTask](ctx)
					if err != nil || source == nil || source.ID != sourceTask.ID || source.Name != "Plan" || source.ProjectID != 7 {
						t.Fatalf("got source %+v, %v, want task %d unchanged in project 7", source, err, sourceTask.ID)
					}
					cloned, err := filament.ReplicaSource[replicaTask](ctx.Clone())
					if err != nil || cloned == nil || cloned.ID != source.ID {
						t.Fatalf("got cloned source %+v, %v, want task %d", cloned, err, sourceTask.ID)
					}
					if _, err := filament.ReplicaSource[replicaProject](ctx); err == nil {
						t.Fatal("got no error for a source with the wrong type")
					}
					owner, err := ctx.ParentSubject[replicaProject]()
					if err != nil || owner == nil || owner.ID != 7 || owner.Name != "Atlas" {
						t.Fatalf("got owner %+v, %v, want project 7", owner, err)
					}
					subject, err := ctx.Subject[replicaTask]()
					if err != nil || subject == nil {
						t.Fatalf("got subject %+v, %v, want a task", subject, err)
					}
					if saved {
						if subject.ID == 0 || subject.ID == source.ID || subject.Name != "Plan copy" || subject.ProjectID != owner.ID {
							t.Fatalf("got saved subject %+v, want the copy in project 7", subject)
						}
					} else if subject.ID != source.ID || subject.Name != source.Name {
						t.Fatalf("got subject %+v, want the source before saving", subject)
					}

					return subject
				}
				hook := func(name string, saved bool) func(*filament.Context) error {
					return func(ctx *filament.Context) error {
						check(ctx, saved)
						seen = append(seen, name)

						return nil
					}
				}
				replicate := actions.NewReplicateAction().
					BeforeFormFilled(hook("beforeFill", false)).
					AfterFormFilled(hook("afterFill", false)).
					BeforeFormValidated(hook("beforeValidate", false)).
					AfterFormValidated(hook("afterValidate", false)).
					Before(hook("before", false)).
					BeforeReplicaSaved(func(ctx *filament.Context, replica *replicaTask) error {
						check(ctx, false)
						if replica.ID != 0 || replica.ProjectID != 7 || withForm && replica.Name != "Plan copy" {
							t.Fatalf("got unsaved copy %+v, want a new task with the form's values", replica)
						}
						replica.Name = "Plan copy"
						seen = append(seen, "beforeReplicaSaved")

						return nil
					}).
					After(hook("after", true)).
					SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
						check(ctx, true)

						return "/copied", nil
					}).
					SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
						check(ctx, true)

						return "Copied task", nil
					})
				if withForm {
					replicate.Schema(filament.NewSchema(forms.NewTextInput("name").Required(true)))
				}
				if customWrite {
					replicate.Using(func(ctx *filament.Context, replica *replicaTask) error {
						check(ctx, false)
						if replica.ID != 0 || replica.ProjectID != 7 || withForm && replica.Name != "Plan copy" {
							t.Fatalf("got unsaved copy %+v, want a new task with the form's values", replica)
						}
						replica.Name = "Plan copy"
						seen = append(seen, "using")

						return model.Create(ctx, replica)
					})
				}
				tasks := filament.NewResource[replicaTask]().Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
				projects := filament.NewResource[replicaProject]().Pages(map[string]*filament.Page{
					"tasks": filament.NewManageRelatedRecords("/{record}/tasks").
						Relationship[replicaProject, replicaTask]("tasks").RelatedResource(tasks).
						Table(func(table *tables.Table) *tables.Table { return table.RecordActions(replicate) }),
				})
				client := newClient(t, filament.NewPanel("studio").Resources(projects, tasks)).ActingAs(&projectUser{ID: 9})
				if err := model.Create(client.Context(), &replicaProject{ID: 7, Name: "Atlas"}); err != nil {
					t.Fatal(err)
				}
				if err := model.Create(client.Context(), &sourceTask); err != nil {
					t.Fatal(err)
				}
				path := "/studio/replica-projects/7/tasks"
				component := client.Get(path).AssertOK().Prop[string]("page.schema.0.key")
				records := client.PostJSON(path, call(component, "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
				row := records[0].(map[string]any)
				row["component"] = component
				openedReplicaState(t, client.PostJSON(path, openReplica(row)))
				if !slices.Contains(seen, "beforeFill") || !slices.Contains(seen, "afterFill") {
					t.Fatalf("got hooks %v, want the fill hooks", seen)
				}
				seen = nil
				client.PostJSON(path, submitReplica(row, map[string]any{"name": "Plan copy"})).AssertOK().
					AssertJSONPath("notifications.0.title", "Copied task").AssertJSONPath("result.actionSuccess.redirectUrl", "/copied")
				writeHook := "beforeReplicaSaved"
				if customWrite {
					writeHook = "using"
				}
				if diff := gocmp.Diff([]string{"beforeValidate", "afterValidate", "before", writeHook, "after"}, seen); diff != "" {
					t.Fatalf("hooks (-want +got):\n%s", diff)
				}
				client.AssertDatabaseCount("replica_tasks", 2).
					AssertDatabaseHas("replica_tasks", db.Values{"id": sourceTask.ID, "project_id": 7, "name": "Plan"}).
					AssertDatabaseHas("replica_tasks", db.Values{"project_id": 7, "name": "Plan copy"})
			})
		}
	}
}

func TestReplicateActionCopiesOwnedMorphRecordsWithTheCopysKeyAndType(t *testing.T) {
	replicate := actions.NewReplicateAction().Schema(filament.NewSchema(
		forms.NewTextInput("title"),
		schemas.NewSection("Address").Relationship[ownedOrder, ownedAddress]("Address").RelationshipPersistence(linkedPolicy[ownedAddress]()).
			Schema([]filament.Component{forms.NewTextInput("street")}),
		forms.NewRepeater("contacts").Relationship[ownedOrder, ownedContact]("Contacts").RelationshipPersistence(linkedPolicy[ownedContact]()).
			OrderColumn("position").Schema([]filament.Component{forms.NewTextInput("name")}),
	))
	const path = "/studio/orders"
	page := filament.NewPage("orders").Content(filament.NewSchema(
		tables.NewTable().Key("table").Query[ownedOrder](model.Query[ownedOrder]()).Columns(tables.NewTextColumn("title")).RecordActions(replicate),
	))
	client := newClient(t, filament.NewPanel("studio").Pages(page)).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	order := ownedOrder{Title: "Atlas"}
	if err := model.Create(ctx, &order); err != nil {
		t.Fatal(err)
	}
	address := ownedAddress{Street: "Main Street"}
	if err := model.CreateRelated(ctx, &order, &address, "address"); err != nil {
		t.Fatal(err)
	}
	contacts := []ownedContact{{Name: "Ada", Position: 1}, {Name: "Grace", Position: 2}}
	for index := range contacts {
		if err := model.CreateRelated(ctx, &order, &contacts[index], "contacts"); err != nil {
			t.Fatal(err)
		}
	}
	records := client.PostJSON(path, call("table", "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
	row := records[0].(map[string]any)
	row["component"] = "table"
	state := openedReplicaState(t, client.PostJSON(path, openReplica(row)))
	if state["address.street"] != "Main Street" || state["contacts.0._record"] != nil || state["contacts.1.name"] != "Grace" {
		t.Fatalf("got %v, want the source's address and contacts without record selectors", state)
	}
	state["title"] = "Atlas (copy)"
	client.PostJSON(path, submitReplica(row, state)).AssertOK().AssertJSONPath("notifications.0.title", "Replicated")

	copies, err := model.Query[ownedOrder]().Where("title", "=", "Atlas (copy)").Get(ctx)
	if err != nil || len(copies) != 1 || copies[0].ID == order.ID {
		t.Fatalf("got %+v, %v, want one copy", copies, err)
	}
	replica := copies[0]
	copiedAddresses, err := model.Related[ownedAddress](&replica, "address").Get(ctx)
	if err != nil || len(copiedAddresses) != 1 || copiedAddresses[0].ID == address.ID || copiedAddresses[0].Street != "Main Street" ||
		copiedAddresses[0].AddressableType != "order" || copiedAddresses[0].AddressableID != replica.ID {
		t.Fatalf("got %+v, %v, want a new address of the copy", copiedAddresses, err)
	}
	copiedContacts, err := model.Related[ownedContact](&replica, "contacts").OrderBy("position").Get(ctx)
	if err != nil || len(copiedContacts) != 2 || copiedContacts[0].Name != "Ada" || copiedContacts[1].Name != "Grace" {
		t.Fatalf("got %+v, %v, want the copy's own contacts", copiedContacts, err)
	}
	for _, contact := range copiedContacts {
		if contact.ID == contacts[0].ID || contact.ID == contacts[1].ID || contact.ContactableType != "order" || contact.ContactableID != replica.ID {
			t.Fatalf("got %+v, want new contacts of the copy", copiedContacts)
		}
	}
	client.AssertDatabaseHas("owned_addresses", db.Values{"id": address.ID, "addressable_type": "order", "addressable_id": order.ID, "street": "Main Street"})
	for _, contact := range contacts {
		client.AssertDatabaseHas("owned_contacts", db.Values{"id": contact.ID, "contactable_type": "order", "contactable_id": order.ID, "name": contact.Name})
	}
	client.AssertDatabaseCount("owned_addresses", 2).AssertDatabaseCount("owned_contacts", 4)
}

func TestReplicateActionReplicatesAProjectFromItsEditPage(t *testing.T) {
	example := replicaExample(t)
	denied := false
	replicate := actions.NewReplicateAction().Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewRepeater("tasks").Relationship[replicaProject, replicaTask]("tasks").Schema([]filament.Component{forms.NewTextInput("name")}),
	)).ExcludeAttributes([]string{"completed_at"}).
		MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = data["name"].(string) + " (copy)"

			return data, nil
		}).
		Before(func(ctx *filament.Context) error {
			if ctx.String("name") == "Paused" {
				return filament.Halt("Check your plan.")
			}

			return nil
		}).
		After(func(ctx *filament.Context) error {
			replica, err := ctx.Subject[replicaProject]()
			if err != nil || replica.Name == "Rollback" {
				return cmp.Or(err, filament.ErrActionFailed)
			}

			return nil
		})
	projects := filament.NewResource[replicaProject]().RecordTitleAttribute("name").
		AuthorizeReplicateUsing(func(context.Context, *replicaProject) error { return auth.Allow(!denied) }).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Pages(map[string]*filament.Page{"edit": filament.NewEditRecord("/{record}/edit").HeaderActions(replicate)})
	client := newClient(t, filament.NewPanel("studio").Resources(projects)).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	source := replicaProject{Name: example.Source.Name, Status: example.Source.Status, CompletedAt: example.Source.CompletedAt}
	if err := model.Create(ctx, &source); err != nil {
		t.Fatal(err)
	}
	var sourceTasks []replicaTask
	for _, name := range example.Source.Tasks {
		task := replicaTask{ProjectID: source.ID, Name: name}
		if err := model.Create(ctx, &task); err != nil {
			t.Fatal(err)
		}
		sourceTasks = append(sourceTasks, task)
	}
	for _, body := range example.Source.Comments {
		if err := model.Create(ctx, &replicaComment{ProjectID: source.ID, Body: body}); err != nil {
			t.Fatal(err)
		}
	}
	path := "/studio/replica-projects/" + strconv.FormatInt(source.ID, 10) + "/edit"
	const key = "headerActions.replicate"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.props.label", example.Label).
		AssertProp("page.headerActions.0.surfaces.modal.props.heading", example.Heading).
		AssertProp("page.headerActions.0.surfaces.modal.props.submitActionLabel", example.Submit)
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	state := openedReplicaState(t, client.PostJSON(path, open))
	if state["name"] != example.Fill || state["tasks.0.name"] != example.Source.Tasks[0] || state["tasks.1.name"] != example.Source.Tasks[1] {
		t.Fatalf("got %v, want the source's tasks and %q", state, example.Fill)
	}
	submit := func(name string) map[string]any {
		values := map[string]any{}
		for path, value := range state {
			values[path] = value
		}
		values["name"] = name

		return call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, values)}, nil)
	}
	root := client.Get(path).Request.Root()
	for _, test := range example.Cases {
		response := client.PostJSON(path, submit(test.Name)).AssertOK()
		switch test.Outcome {
		case "validation":
			response.AssertJSONPathWhere("result.errors.name", func(message string) bool { return message != "" })
		case "halt":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", test.Message).AssertJSONMissingPath("notifications")
		case "failure":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", example.Failure).AssertJSONMissingPath("notifications")
		case "success":
			client.AssertDatabaseCount("replica_projects", 2)
			replica := replicaProjects(t, client)[1]
			response.AssertJSONPath("notifications.0.title", example.Notification).
				AssertJSONPath("result.actionSuccess.redirectUrl", root+"/studio/replica-projects/"+strconv.FormatInt(replica.ID, 10)+"/edit")
		default:
			t.Fatalf("unexpected case %+v", test)
		}
		client.AssertDatabaseCount("replica_projects", test.Count)
	}

	saved := replicaProjects(t, client)
	replica := saved[1]
	var tasks, comments []string
	for _, task := range replica.Tasks {
		tasks = append(tasks, task.Name)
	}
	for _, comment := range replica.Comments {
		comments = append(comments, comment.Body)
	}
	if replica.Name != example.Replica.Name || replica.Status != example.Replica.Status || replica.CompletedAt != example.Replica.CompletedAt ||
		!gocmp.Equal(tasks, example.Replica.Tasks) || len(comments) != len(example.Replica.Comments) {
		t.Fatalf("got %+v, want %+v", replica, example.Replica)
	}
	if diff := gocmp.Diff(sourceTasks, saved[0].Tasks); diff != "" {
		t.Fatalf("source tasks (-want +got):\n%s", diff)
	}

	denied = true
	client.PostJSON(path, open).AssertStatus(example.Denied)
	client.PostJSON(path, submit("Denied")).AssertStatus(example.Denied)
	client.AssertDatabaseCount("replica_projects", 2)
}

func TestReplicateActionReplacesTheWriteWithUsing(t *testing.T) {
	replicate := actions.NewReplicateAction().Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		ExcludeAttributes([]string{"slug"}).
		Using(func(ctx *filament.Context, replica *replicaProject) error {
			source, err := ctx.Subject[replicaProject]()
			if err != nil {
				return err
			}
			replica.Status = "draft from " + source.Name

			return model.Create(ctx, replica)
		})
	client := replicaTable(t, replicate)
	seedReplicaProject(t, client)
	client.PostJSON(replicaPath, submitReplica(replicaRow(t, client, replicaPath), map[string]any{"name": "Orion"})).AssertOK().
		AssertJSONPath("notifications.0.title", "Replicated")

	if replica := replicaProjects(t, client)[1]; replica.Name != "Orion" || replica.Slug != nil || replica.Status != "draft from Atlas" {
		t.Fatalf("got %+v, want the custom write's copy", replica)
	}
}

func TestReplicateActionTranslatesItsBuiltInText(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), "ar")))
	})
	page := filament.NewPage("projects").Content(filament.NewSchema(
		tables.NewTable().Key("table").Query[replicaProject](model.Query[replicaProject]()).Columns(tables.NewTextColumn("name")).
			RecordActions(actions.NewReplicateAction().ExcludeAttributes([]string{"slug"})),
	))
	client := newClient(t, filament.NewPanel("studio").Middleware(locale).Pages(page)).ActingAs(&projectUser{ID: 7})
	seedReplicaProject(t, client)
	row := replicaRow(t, client, replicaPath)
	modal := replicaAction(row)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)
	if label := replicaAction(row)["props"].(map[string]any)["label"]; label != "نسخة" || modal["heading"] != "استنساخ Replica Project" || modal["submitActionLabel"] != "نسخ" {
		t.Fatalf("got %v and %v, want Arabic labels", label, modal)
	}
	client.PostJSON(replicaPath, submitReplica(row, map[string]any{})).AssertOK().AssertJSONPath("notifications.0.title", "تم النسخ")
}
