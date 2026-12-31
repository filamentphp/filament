package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"
	"testing/fstest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/ai"
	"go.laravel.com/aitest"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/collaboration"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type agentCase struct {
	Question string         `json:"question"`
	Answer   string         `json:"answer"`
	Reads    map[string]any `json:"reads"`
	Item     string         `json:"item"`
}

type agentCases struct {
	Task struct {
		Request, Question, Answer, Result, Waiting, Completed string
		Replay                                                int
		Sync                                                  map[string]string
		Proposal                                              struct {
			Action, Input, Name, RequestedBy, Outcome string
		}
		Inbox struct{ Question, Confirmation, Review []string }
	}
	First, Resume, Compare, Detach agentCase
	Replay                         struct{ Revision, Status int }
	Revoked                        struct {
		Question string
		Items    []any
		Status   int
	}
	Draft struct {
		Defaults         []string
		Name, Secret     string
		Unshared, Shared agentCase
		InvalidStatus    int `json:"invalidStatus"`
	}
	Suggestion, Edit struct {
		Question, Tool, Answer string
		Arguments              map[string]any
	}
	Views struct {
		Question, Tool, Answer string
		Live, Result           map[string]any
		Invalid, Expected      []map[string]any
	}
	Read struct{ Tool, Question, Answer, Result string }
}

var (
	projectAssistant = ai.Agent("project-assistant").Instructions("Answer questions about the selected project.").MaxSteps(5)
	generalAssistant = ai.Agent("general-assistant").Instructions("Answer questions about the selected project.").MaxSteps(5)
)

type agentApp struct {
	t        *testing.T
	client   *laraveltest.Client
	fake     *aitest.Fake
	cases    agentCases
	projects *filament.Resource[project]
	sortable bool
	// rowsForbidden fails the test if the table loads rows.
	rowsForbidden bool
}

func newAgentApp(t *testing.T, configure func(*filament.Resource[project])) *agentApp {
	t.Helper()
	app := &agentApp{t: t, sortable: true}
	data, err := os.ReadFile("../../conformance/agents.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &app.cases); err != nil {
		t.Fatal(err)
	}
	app.projects = filament.NewResource[project]().
		AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Active) }).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("budget").Readable(false)}).
		Agent(agents.NewAgent(projectAssistant)).
		Pages(map[string]*filament.Page{
			"index": filament.NewResourcePage("/").
				AgentContext(agents.NewAgentContext().Selection([]int64{1, 2}, []string{"name", "budget"}).DefaultTable("table")).
				Content(filament.NewSchema(tables.NewTable().
					Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
						if app.rowsForbidden {
							return nil, errors.New("the agent loaded table rows")
						}

						return nil, nil
					}).
					Columns(tables.NewTextColumn("name").Sortable(func(context.Context) (bool, error) { return app.sortable, nil })).
					Filters([]filament.ListFilter{
						filters.NewTextFilter("name"),
						filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("amount").Integer()}),
					}))),
			"view": filament.NewResourcePage("/{record}").AgentContext(agents.NewAgentContext().DefaultRecord([]string{"name", "budget"})),
			"edit": filament.NewResourcePage("/{record}/edit").
				Agent(agents.NewAgent(generalAssistant)).
				AgentContext(agents.NewAgentContext().
					DefaultDraft("edit", func(*filament.Context) ([]string, error) { return []string{"name", "secret", "owner"}, nil }).
					Draft("edit", []string{"description", "history"})).
				Content(filament.NewSchema(forms.NewForm("edit").Schema([]filament.Component{
					forms.NewTextInput("name").Label("Project name"), forms.NewTextInput("secret").Password(), forms.NewTextInput("owner").ReadOnly(true),
					forms.NewTextarea("description"), forms.NewTextarea("history").ReadOnly(true),
				}).SubmitUsing(func(*filament.Context, map[string]any) error { return nil }))),
		})
	if configure != nil {
		configure(app.projects)
	}
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Middleware(web.MiddlewareFunc(requestLocale)).Agent(agents.NewAgent(generalAssistant)).
		Pages(filament.NewPage("home"), filament.NewPage("billing").WithoutAgent()).Resources(app.projects)
	app.client = newAgentClient(t, panel)
	ctx := app.client.Context()
	for _, values := range []db.Values{
		{"id": 1, "organization_id": 1, "active": true, "name": "Atlas", "status": "open", "budget": 42000},
		{"id": 2, "organization_id": 1, "active": true, "name": "Orion", "status": "open", "budget": 5000},
	} {
		if err := db.Table("projects").Insert(ctx, values); err != nil {
			t.Fatal(err)
		}
	}
	app.fake = aitest.New(app.client).PreventStrayPrompts()

	return app
}

func newAgentClient(t *testing.T, panel *filament.Panel) *laraveltest.Client {
	t.Helper()
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{panel},
		Migrations: []db.Migration{
			userMigration, resourceMigration, tenancyMigration, discussionMigration, discussionOriginsMigration,
			filament.ActionReceiptsMigration(), filament.ApprovalRoundsMigration(),
			{Name: "2026_12_26_000000_create_ai_tables", Run: ai.CreateTables},
			{Name: "2026_12_26_000001_create_filament_agent_conversations", Run: agents.CreateTables},
		},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(rootView)}},
		Drivers:    []db.Driver{sqlite.Driver},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": "sqlite::memory:"}), laraveltest.RefreshDatabase)
	seedDiscussion(t, client)

	return client
}

func (a *agentApp) as(id int64) *laraveltest.Client { return a.client.ActingAs(&panelUser{ID: id}) }

type agentPanel struct {
	Scope  string `json:"scope"`
	Source *struct {
		Key     string `json:"key"`
		Title   string `json:"title"`
		Choices []struct {
			Key       string `json:"key"`
			Kind      string `json:"kind"`
			Field     string `json:"field"`
			Label     string `json:"label"`
			Component string `json:"component"`
			Changes   bool   `json:"changes"`
		} `json:"choices"`
		Defaults []string `json:"defaults"`
		Tasks    *struct {
			Actions []struct {
				Key   string `json:"key"`
				Label string `json:"label"`
			} `json:"actions"`
			Audience *struct {
				Key string `json:"key"`
			} `json:"audience"`
		} `json:"tasks"`
		Audience *struct {
			Key   string   `json:"key"`
			Names []string `json:"names"`
		} `json:"audience"`
	} `json:"source"`
}

type agentVisit struct {
	client  *laraveltest.Client
	methods string
	agent   agentPanel
}

func (a *agentApp) visit(user *laraveltest.Client, path string) agentVisit {
	a.t.Helper()
	page := user.Get("/admin/" + path).AssertOK()

	return agentVisit{client: user, methods: page.Prop[string]("page.methodsUrl"), agent: page.Prop[agentPanel]("panel.agent")}
}

func (v agentVisit) fields() []string {
	var fields []string
	for _, choice := range v.agent.Source.Choices {
		fields = append(fields, choice.Field)
	}

	return fields
}

func (v agentVisit) ask(method string, arguments map[string]any) *webtest.Response {
	arguments["scope"] = v.agent.Scope

	return v.client.PostJSON(v.methods, map[string]any{"component": "filament:agent", "method": method, "arguments": arguments})
}

type agentResult struct {
	Result struct {
		ID       string `json:"id"`
		Revision int    `json:"revision"`
		Task     struct {
			Status    string `json:"status"`
			Result    string `json:"result"`
			Requester string `json:"requester"`
			CanAnswer bool   `json:"canAnswer"`
			Assignees []struct {
				Key  string `json:"key"`
				Name string `json:"name"`
			} `json:"assignees"`
			Questions []struct {
				Question   string `json:"question"`
				AnsweredBy string `json:"answeredBy"`
			} `json:"questions"`
			Confirmation struct {
				Action    string           `json:"action"`
				Target    string           `json:"target"`
				Input     []agentTaskInput `json:"input"`
				Available bool             `json:"available"`
				Proposal  *bool            `json:"proposal"`
			} `json:"confirmation"`
			Operations []struct {
				Action  string `json:"action"`
				Outcome string `json:"outcome"`
			} `json:"operations"`
		} `json:"task"`
		Title    string      `json:"title"`
		ReadOnly bool        `json:"readOnly"`
		Attached []any       `json:"attached"`
		Items    []agentItem `json:"items"`
		HasMore  bool        `json:"hasMore"`
		Messages []struct {
			Question    *string          `json:"question"`
			Answer      string           `json:"answer"`
			Coverage    []agentCoverage  `json:"coverage"`
			Suggestions []map[string]any `json:"suggestions"`
		} `json:"messages"`
	} `json:"result"`
}

type agentTaskInput struct {
	Label string `json:"label"`
	Value string `json:"value"`
}

type agentItem struct {
	ID         string `json:"id"`
	Title      string `json:"title"`
	Preview    string `json:"preview"`
	Shared     bool   `json:"shared"`
	UpdatedAt  string `json:"updatedAt"`
	TaskStatus string `json:"taskStatus"`
}

type agentCoverage struct {
	Title     string `json:"title"`
	Kind      string `json:"kind"`
	Label     string `json:"label"`
	Component string `json:"component"`
	Ran       *bool  `json:"ran"`
}

func result(response *webtest.Response) agentResult {
	return response.AssertOK().JSON[agentResult]()
}

func readItem(item string) aitest.Reply {
	return aitest.Call("readContext", map[string]string{"item": item})
}

// Inspect the model's actual inputs, including the results returned by the SDK, not the scripted answer.
func (a *agentApp) assertReads(question string, items []string, want map[string]any) {
	a.t.Helper()
	found := false
	got := map[string]any{}
	for _, request := range a.fake.Requests() {
		if request.LastUserText() != question {
			continue
		}
		found = true
		var schema map[string]any
		for _, tool := range request.Request.Tools {
			if tool.Name == "readContext" {
				schema = tool.Schema.Raw
			}
		}
		if len(items) > 0 {
			assertJSONEqual(a.t, schema, map[string]any{
				"type": "object", "required": []string{"item"}, "additionalProperties": false,
				"properties": map[string]any{"item": map[string]any{"type": "string", "enum": items}},
			})
		} else if schema != nil {
			a.t.Fatalf("got readContext for %q, want no reads offered", question)
		}
		messages := request.Request.Messages
		results := messages[len(messages)-1].ToolResults()
		if len(results) == 0 {
			continue
		}
		for _, call := range messages[len(messages)-2].ToolCalls() {
			if call.Name != "readContext" {
				continue
			}
			var arguments struct{ Item string }
			if err := json.Unmarshal(call.Arguments, &arguments); err != nil {
				a.t.Fatal(err)
			}
			index := slices.IndexFunc(results, func(result ai.ToolResult) bool { return result.CallID == call.ID })
			if index < 0 || results[index].IsError {
				a.t.Fatalf("got tool results %v, want a successful read of %s", results, arguments.Item)
			}
			var output map[string]any
			if err := json.Unmarshal(results[index].Output, &output); err != nil {
				a.t.Fatal(err)
			}
			assertJSONEqual(a.t, output, map[string]any{"value": want[arguments.Item]})
			got[arguments.Item] = output["value"]
		}
	}
	if !found {
		a.t.Fatalf("want a prompt containing only %q", question)
	}
	assertJSONEqual(a.t, got, want)
}

func TestDiscussionAgentSharesOnlyTheSelectedMessageAndQuestionWithNoPrivateConversation(t *testing.T) {
	var fixture struct {
		Agent struct{ Message, Question, Answer, Withheld string }
	}
	raw, err := os.ReadFile("../../conformance/discussions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(raw, &fixture); err != nil {
		t.Fatal(err)
	}
	shared := fixture.Agent
	allow := func(_ *filament.Context, user *panelUser) error { return auth.Allow(user.Name != "Revoked") }
	dispatch := collaboration.ForPage[panelUser]().Name("dispatch").AuthorizeUsing(allow)
	projectDiscussion := collaboration.ForRecord[panelUser]().AllowAgentParticipation(true).
		AuthorizeUsing(func(ctx *filament.Context, _ *panelUser) error {
			record, err := ctx.Subject[project]()
			if err != nil {
				return err
			}

			return auth.Allow(record != nil && record.Active)
		})
	subject := filament.NewSubject[project]().ResolveUsing(func(ctx *filament.Context) (*project, error) {
		query, err := ctx.NewQuery[project]()
		if err != nil {
			return nil, err
		}
		record, err := query.Find(ctx, 1)

		return &record, err
	})
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{dispatch, projectDiscussion})
	page := filament.NewPage("orders").Content([]filament.Component{timeline}).AgentContext(agents.NewAgentContext().DefaultPage(map[string]any{"private": "Secret"}))
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Agent(agents.NewAgent(projectAssistant)).Pages(page)
	client := newAgentClient(t, panel)
	if err := db.Table("projects").Insert(client.Context(), db.Values{"id": 1, "organization_id": 1, "active": true, "name": "Atlas", "status": "open", "budget": 42000}); err != nil {
		t.Fatal(err)
	}
	fake := aitest.New(client).PreventStrayPrompts()
	alice, bob := client.ActingAs(&panelUser{ID: 1}), client.ActingAs(&panelUser{ID: 2})
	const path = "/admin/orders"
	const source = "page.schema.0.props.sources.0."
	const record = "page.schema.0.props.sources.1."
	open := func(user *laraveltest.Client) *webtest.Response { return user.Get(path).AssertOK() }
	open(alice).AssertPropMissing(source + "props.agent")
	dispatch.AllowAgentParticipation(func(_ *filament.Context, user *panelUser) (bool, error) { return user.Name == "Alice", nil })
	visit := open(alice)
	arguments := map[string]any{"body": shared.Question, "scope": visit.Prop[string](source + "props.scope"), "agent": visit.Prop[string](source + "props.agent")}
	post := func(method string, extra map[string]any) *webtest.Response {
		return alice.PostJSON(path, call("timeline", "dispatch:"+method, holding(arguments, extra), nil))
	}
	parent := post("post", map[string]any{"body": shared.Message}).AssertOK().JSON[struct {
		Result string `json:"result"`
	}]().Result
	post("askAgent", map[string]any{"mentions": []string{"Bob"}}).AssertStatus(422)
	recordArguments := map[string]any{"body": shared.Question, "scope": visit.Prop[string](record + "props.scope"), "agent": visit.Prop[string](record + "props.agent")}
	alice.PostJSON(path, call("timeline", "discussion:askAgent", holding(recordArguments, map[string]any{"replyTo": parent}), nil)).AssertNotFound()
	fake.AssertNothingPrompted()

	fake.For("project-assistant", aitest.Text(shared.Answer))
	post("askAgent", map[string]any{"replyTo": parent, "choices": []string{"private"}, "confirmed": true}).AssertOK().AssertJSONPath("result", true)
	fake.AssertPromptedCount(1)
	request := fake.Requests()[0]
	if len(request.Request.Tools) != 0 || len(request.Request.Messages) != 1 {
		t.Fatal("expected only the question with no tools or history")
	}
	var prompt map[string]string
	if err := json.Unmarshal([]byte(request.LastUserText()), &prompt); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, prompt, map[string]string{"replyTo": shared.Message, "question": shared.Question})
	client.AssertDatabaseCount("agent_conversations", 0).AssertDatabaseCount("filament_agent_conversations", 0)
	open(alice).AssertProp(source+"entries.0.data.read", false).AssertProp(source+"entries.1.data.read", true)
	other := open(bob).AssertPropMissing(source+"props.agent").AssertProp(source+"entries.0.data.agent", true).
		AssertProp(source+"entries.0.data.author", nil).AssertProp(source+"entries.0.data.body", shared.Answer)
	other.AssertProp(source+"entries.0.data.replyTo", other.Prop[string](source+"entries.1.id"))
	bob.PostJSON(path, call("timeline", "dispatch:askAgent", holding(arguments, map[string]any{"scope": other.Prop[string](source + "props.scope")}), nil)).AssertForbidden()

	fake.RespondFunc(func(request aitest.RecordedRequest) (aitest.Reply, error) {
		if request.LastUserText() != shared.Question || len(request.Request.Messages) != 1 {
			t.Errorf("got %q, want only the saved question", request.LastUserText())
		}
		_, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"active": false})

		return aitest.Text(shared.Withheld), err
	})
	alice.PostJSON(path, call("timeline", "discussion:askAgent", recordArguments, nil)).AssertOK().AssertJSONPath("result", false)
	fake.AssertPromptedCount(2)
	client.AssertDatabaseCount("filament_discussion_messages", 4).AssertDatabaseMissing("filament_discussion_messages", db.Values{"body": shared.Withheld})

	dispatch.AllowAgentParticipation(false)
	open(alice).AssertPropMissing(source + "props.agent")
	post("askAgent", nil).AssertForbidden()
	dispatch.AllowAgentParticipation(true).Replyable(false)
	post("askAgent", nil).AssertForbidden()
	dispatch.Replyable(true)
	page.Agent(agents.NewAgent(projectAssistant))
	post("askAgent", nil).AssertForbidden()
	fake.AssertPromptedCount(2)
}

func TestDiscussionAgentDeniesRestoredToolsAndKeepsQuestionsWhenAnAnswerFails(t *testing.T) {
	tool := ai.Function("projectSummary", "Read a project.", func(context.Context, struct{}) (string, error) {
		t.Error("the discussion agent ran a tool")

		return "", nil
	}).WithSchema(ai.NoInput)
	advisor := projectAssistant.Tools(tool).OnStepStart(func(_ context.Context, step *ai.PendingStep) error {
		step.Tools = append(step.Tools, tool)

		return nil
	}).Use(ai.Middleware{Step: func(ctx context.Context, step *ai.PendingStep, next ai.NextStep) (ai.StepOutcome, error) {
		if len(step.Tools) != 0 {
			t.Error("an advisor hook restored a tool")
		}
		step.Tools = append(step.Tools, tool)
		step.Messages = append(step.Messages, ai.UserMessage("Private"))

		return next(ctx, step)
	}})
	discussion := collaboration.ForPage[panelUser]().AllowAgentParticipation(true).AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil })
	timeline := schemas.NewTimeline().Sources([]filament.TimelineSource{discussion})
	page := filament.NewPage("orders").Agent(agents.NewAgent(advisor).Tools([]ai.Tool{tool})).Content([]filament.Component{timeline})
	client := newAgentClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(page))
	fake := aitest.New(client).PreventStrayPrompts().Respond(aitest.Call("projectSummary", nil), aitest.Text("Partial").WithFinishReason(ai.FinishLength), aitest.Fail(errors.New("provider offline")))
	alice := client.ActingAs(&panelUser{ID: 1})
	visit := alice.Get("/admin/orders").AssertOK()
	arguments := map[string]any{"body": "Question", "scope": visit.Prop[string]("page.schema.0.props.sources.0.props.scope"), "agent": visit.Prop[string]("page.schema.0.props.sources.0.props.agent")}
	for range 3 {
		alice.PostJSON("/admin/orders", call("timeline", "discussion:askAgent", arguments, nil)).AssertOK().AssertJSONPath("result", false)
	}
	fake.AssertPromptedCount(3)
	for _, request := range fake.Requests() {
		if len(request.Request.Tools) != 0 || len(request.Request.Messages) != 1 || request.LastUserText() != "Question" {
			t.Fatal("the agent received a tool or private context")
		}
	}
	client.AssertDatabaseCount("filament_discussion_messages", 3)
}

func askDiscussionAgent(client *laraveltest.Client, path string) *webtest.Response {
	visit := client.Get(path).AssertOK()

	return client.PostJSON(visit.Prop[string]("page.methodsUrl"), call("timeline", "discussion:askAgent", map[string]any{
		"body":  "Question",
		"scope": visit.Prop[string]("page.schema.0.props.sources.0.props.scope"),
		"agent": visit.Prop[string]("page.schema.0.props.sources.0.props.agent"),
	}, nil)).AssertOK()
}

func TestDiscussionAgentRechecksMembershipAgainstTheCurrentTenantBeforePosting(t *testing.T) {
	discussion := collaboration.ForPage[panelUser]().AllowAgentParticipation(true).AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil })
	page := filament.NewPage("orders").Agent(agents.NewAgent(projectAssistant)).Content([]filament.Component{
		schemas.NewTimeline().Sources([]filament.TimelineSource{discussion}),
	})
	client := newAgentClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Tenant[organization]().Pages(page))
	seedTenants(t, client)
	alice := client.ActingAs(&panelUser{ID: 1})
	fake := aitest.New(client).PreventStrayPrompts().Respond(aitest.Text("Public answer"))
	askDiscussionAgent(alice, "/admin/1/orders").AssertJSONPath("result", true)

	fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		_, err := db.Table("organizations").WhereEq("id", 1).Update(client.Context(), db.Values{"slug": "suspended"})

		return aitest.Text("Withheld"), err
	})
	askDiscussionAgent(alice, "/admin/1/orders").AssertJSONPath("result", false)
	client.AssertDatabaseHas("organizations", db.Values{"id": 1, "slug": "suspended"})

	fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		_, err := db.Table("organizations").WhereEq("id", 2).Delete(client.Context())

		return aitest.Text("Withheld"), err
	})
	askDiscussionAgent(alice, "/admin/2/orders").AssertJSONPath("result", false)
	fake.AssertPromptedCount(3)
	client.AssertDatabaseMissing("organizations", db.Values{"id": 2}).AssertDatabaseCount("filament_discussion_messages", 4).
		AssertDatabaseMissing("filament_discussion_messages", db.Values{"body": "Withheld"})
}

func TestDiscussionAgentOnlyPostsAnUnmodifiedProviderAnswerWithTheRegisteredInstructions(t *testing.T) {
	advisor := projectAssistant.Instructions("Public").PrepareStep(func(_ context.Context, step *ai.PendingStep) error {
		step.Instructions = "Private preparation"

		return nil
	}).OnStepStart(func(_ context.Context, step *ai.PendingStep) error {
		step.Instructions += " and private instructions"

		return nil
	})
	discussion := collaboration.ForPage[panelUser]().AllowAgentParticipation(true).AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil })
	page := filament.NewPage("orders").Content([]filament.Component{
		schemas.NewTimeline().Sources([]filament.TimelineSource{discussion}),
	})
	client := newAgentClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(page))
	fake := aitest.New(client).PreventStrayPrompts().Respond(aitest.Text("Answer"), aitest.Text("Answer"))
	alice := client.ActingAs(&panelUser{ID: 1})

	for _, mode := range []string{"cached", "rewritten", "unchanged"} {
		middleware := ai.Middleware{Step: func(ctx context.Context, step *ai.PendingStep, next ai.NextStep) (ai.StepOutcome, error) {
			if step.Instructions != "Public" {
				t.Error("the agent hooks changed the registered instructions")
			}
			if mode == "cached" {
				return ai.StepOutcome{Step: ai.Step{Text: "Private", FinishReason: ai.FinishStop}}, nil
			}
			step.Instructions = "Private middleware"
			outcome, err := next(ctx, step)
			if mode == "rewritten" {
				outcome.Step.Text = "Private"
			}

			return outcome, err
		}}
		page.Agent(agents.NewAgent(advisor.Use(middleware)))
		askDiscussionAgent(alice, "/admin/orders").AssertJSONPath("result", mode == "unchanged")
	}
	fake.AssertPromptedCount(2)
	for _, request := range fake.Requests() {
		if request.Request.Instructions != "Public" {
			t.Errorf("got instructions %q, want Public", request.Request.Instructions)
		}
	}
	client.AssertDatabaseCount("filament_discussion_messages", 4).AssertDatabaseHas("filament_discussion_messages", db.Values{"body": "Answer"}).
		AssertDatabaseMissing("filament_discussion_messages", db.Values{"body": "Private"})
}

func TestDiscussionAgentHidesIncompatibleDefinitionsAndBlocksRuntimeProviderOverrides(t *testing.T) {
	discussion := collaboration.ForPage[panelUser]().AllowAgentParticipation(true).AuthorizeUsing(func(*filament.Context, *panelUser) error { return nil })
	page := filament.NewPage("orders").Agent(agents.NewAgent(projectAssistant)).Content([]filament.Component{
		schemas.NewTimeline().Sources([]filament.TimelineSource{discussion}),
	})
	client := newAgentClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(page))
	fake := aitest.New(client).PreventStrayPrompts().Respond(aitest.Text("Answer"))
	alice := client.ActingAs(&panelUser{ID: 1})
	visit := alice.Get("/admin/orders").AssertOK()
	const source = "page.schema.0.props.sources.0.props."
	arguments := map[string]any{"body": "Question", "scope": visit.Prop[string](source + "scope"), "agent": visit.Prop[string](source + "agent")}
	provider := ai.Provider("openai")
	for _, advisor := range []ai.Definition[string]{
		projectAssistant.Schema(ai.Schema{}),
		projectAssistant.Provider(provider.Option("previous_response_id", "private")),
		projectAssistant.Failover(provider, ai.Failover(provider.Option("input", "private"))),
	} {
		page.Agent(agents.NewAgent(advisor))
		alice.Get("/admin/orders").AssertOK().AssertPropMissing(source + "agent")
		alice.PostJSON(visit.Prop[string]("page.methodsUrl"), call("timeline", "discussion:askAgent", arguments, nil)).AssertForbidden()
	}
	client.AssertDatabaseCount("filament_discussion_messages", 0)

	advisor := projectAssistant.Provider(provider).Use(ai.Middleware{
		Step: func(ctx context.Context, step *ai.PendingStep, next ai.NextStep) (ai.StepOutcome, error) {
			step.Provider = step.Provider.Option("tools", []string{"web_search"})

			return next(ctx, step)
		},
	})
	page.Agent(agents.NewAgent(advisor))
	askDiscussionAgent(alice, "/admin/orders").AssertJSONPath("result", false)
	fake.AssertNothingPrompted()
	client.AssertDatabaseCount("filament_discussion_messages", 1)

	clean := projectAssistant.Failover(provider, ai.Failover(provider)).Option("previous_response_id", "private").Option("input", "private").Option("tools", []string{"web_search"})
	page.Agent(agents.NewAgent(clean))
	askDiscussionAgent(alice, "/admin/orders").AssertJSONPath("result", true)
	fake.AssertPromptedCount(1)
	request := fake.Requests()[0]
	if request.Provider != "openai" || len(request.Request.ProviderOptions) != 0 || len(request.Request.Tools) != 0 || len(request.Request.Messages) != 1 || request.LastUserText() != "Question" {
		t.Fatal("expected only the saved question sent to the selected provider without request overrides")
	}
}

func TestAgentKeepsHistoryInItsVerifiedTenantEvenForMembersOfBothTenants(t *testing.T) {
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Tenant[organization]().TenantSlugAttribute("slug").
		Agent(agents.NewAgent(generalAssistant)).Pages(filament.NewPage("home"))
	app := &agentApp{t: t, client: newAgentClient(t, panel)}
	seedTenants(t, app.client)
	aitest.New(app.client).PreventStrayPrompts().For("general-assistant", aitest.Text("North only"))
	alice := app.as(1)
	north := app.visit(alice, "north/home")
	south := app.visit(alice, "south/home")
	id := result(north.ask("send", map[string]any{"source": north.agent.Source.Key, "question": "Who can see this?"})).Result.ID
	if items := result(south.ask("list", map[string]any{})).Result.Items; len(items) != 0 {
		t.Fatal("the other tenant could list the conversation")
	}
	south.ask("open", map[string]any{"id": id}).AssertNotFound()
	south.ask("send", map[string]any{"id": id, "revision": 1, "question": "Continue"}).AssertNotFound()
	if answer := result(north.ask("open", map[string]any{"id": id})).Result.Messages[0].Answer; answer != "North only" {
		t.Fatalf("answer %q", answer)
	}
}

func TestAgentContinuesWithTheOriginalProjectAndAgentAndRechecksRemovedContextBeforeShowingHistory(t *testing.T) {
	app := newAgentApp(t, nil)
	cases := app.cases
	const original, additional = "1:original:record:name", "2:additional:record:name"
	app.fake.For("project-assistant", readItem(original), aitest.Text(cases.First.Answer), aitest.Text(cases.Resume.Answer),
		readItem(additional).Call("readContext", map[string]string{"item": original}), aitest.Text(cases.Compare.Answer),
		aitest.Text(cases.Detach.Answer), aitest.Fail(errors.New("fake provider unavailable")))
	alice := app.as(1)
	first := app.visit(alice, "projects/1")
	if fields := first.fields(); !slices.Equal(fields, []string{"name"}) {
		t.Fatalf("record choices are %q, want only the readable name", fields)
	}
	name := first.agent.Source.Choices[0].Key
	if defaults := first.agent.Source.Defaults; !slices.Equal(defaults, []string{name}) {
		t.Fatalf("got record defaults %q, want only the readable name", defaults)
	}
	thread := result(first.ask("send", map[string]any{"source": first.agent.Source.Key, "question": cases.First.Question, "choices": []any{name}}))
	if thread.Result.Messages[0].Answer != cases.First.Answer {
		t.Fatalf("answer %q", thread.Result.Messages[0].Answer)
	}
	reference := func(arguments map[string]any) map[string]any {
		arguments["id"] = thread.Result.ID

		return arguments
	}
	next := app.visit(alice, "projects/2")
	if opened := result(next.ask("open", reference(map[string]any{}))); opened.Result.Title != "View #1" {
		t.Fatalf("title %q, want the original project", opened.Result.Title)
	}
	home := app.visit(alice, "home")
	resumed := result(home.ask("send", reference(map[string]any{"revision": 1, "question": cases.Resume.Question, "choices": []any{name}})))
	if message := resumed.Result.Messages[1]; message.Answer != cases.Resume.Answer || len(message.Coverage) != 0 || len(resumed.Result.Attached) != 1 {
		t.Fatalf("got resumed message %+v, want access without a new read", message)
	}
	home.ask("send", reference(map[string]any{"revision": cases.Replay.Revision, "question": "Replay"})).AssertStatus(cases.Replay.Status)
	compared := result(next.ask("send", reference(map[string]any{
		"revision": 2, "source": next.agent.Source.Key, "question": cases.Compare.Question, "choices": []any{name, next.agent.Source.Choices[0].Key},
	})))
	if len(compared.Result.Attached) != 2 {
		t.Fatalf("attached %v, want both projects", compared.Result.Attached)
	}
	if detached := result(home.ask("send", reference(map[string]any{"revision": 3, "question": cases.Detach.Question}))); len(detached.Result.Attached) != 0 {
		t.Fatalf("attached %v, want none", detached.Result.Attached)
	}
	if coverage := compared.Result.Messages[2].Coverage; len(coverage) != 2 || coverage[0].Title != "View #1" || coverage[1].Title != "View #2" {
		t.Fatalf("got coverage %+v, want both reads in choice order", coverage)
	}
	app.assertReads(cases.First.Question, []string{original}, cases.First.Reads)
	app.assertReads(cases.Resume.Question, []string{original}, cases.Resume.Reads)
	app.assertReads(cases.Compare.Question, []string{original, additional}, cases.Compare.Reads)
	app.assertReads(cases.Detach.Question, nil, cases.Detach.Reads)
	app.fake.AssertNotPrompted(func(request aitest.RecordedRequest) bool { return request.Agent == "general-assistant" })

	// A failed turn leaves the verified history visible but never resumable from its revision.
	home.ask("send", reference(map[string]any{"revision": 4, "question": "Fail"})).AssertStatus(500)
	listed := result(home.ask("list", map[string]any{})).Result
	if items := listed.Items; listed.HasMore || len(items) != 1 || items[0].ID != thread.Result.ID || items[0].Title != "View #1" || items[0].Preview != cases.First.Question || items[0].Shared {
		t.Fatalf("items %+v, want the conversation about the original project", listed)
	}
	if updatedAt, err := time.Parse(time.RFC3339Nano, listed.Items[0].UpdatedAt); err != nil || !strings.HasSuffix(listed.Items[0].UpdatedAt, "Z") || time.Since(updatedAt) > time.Hour {
		t.Fatalf("updatedAt %q, want a recent UTC timestamp: %v", listed.Items[0].UpdatedAt, err)
	}
	if later := result(home.ask("list", map[string]any{"page": 2})).Result; len(later.Items) != 0 || later.HasMore {
		t.Fatalf("page 2 %+v, want no items", later)
	}
	for _, page := range []any{0, 1.5, "1", nil, 1_000_001} {
		home.ask("list", map[string]any{"page": page}).AssertStatus(422)
	}
	if opened := result(home.ask("open", reference(map[string]any{}))); opened.Result.Revision != 0 || len(opened.Result.Messages) != 4 {
		t.Fatalf("opened revision %d with %d messages, want the verified turns at revision 0", opened.Result.Revision, len(opened.Result.Messages))
	}
	home.ask("send", reference(map[string]any{"revision": 4, "question": "Retry"})).AssertStatus(409)

	if _, err := db.Table("projects").WhereEq("id", 2).Update(app.client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	if listed := result(home.ask("list", map[string]any{})); len(listed.Result.Items) != len(cases.Revoked.Items) {
		t.Fatalf("items %v, want %v", listed.Result.Items, cases.Revoked.Items)
	}
	home.ask("open", reference(map[string]any{})).AssertStatus(cases.Revoked.Status)
	home.ask("send", reference(map[string]any{"revision": 4, "question": cases.Revoked.Question})).AssertStatus(cases.Revoked.Status)
}

func TestAgentReplacesDefaultsAndOptionalContextIndependentlyAndOffersEachChoiceOnce(t *testing.T) {
	settings := agents.NewAgentContext().
		Page(map[string]any{"old": true}).
		DefaultPage(map[string]any{"previous": true}).
		DefaultPage(func(ctx *filament.Context) (map[string]any, error) {
			record, err := ctx.Subject[project]()
			if err != nil || record == nil {
				return nil, err
			}

			return map[string]any{"project": record.Name}, nil
		}).
		Page(map[string]any{"project": "Other", "currency": "GBP"}).
		Record([]string{"active"}).
		DefaultRecord([]string{"status"}).
		Record([]string{"status", "name"}).
		DefaultRecord(func(*filament.Context) ([]string, error) { return []string{"name", "name"}, nil }).
		DefaultDraft("edit", []string{"notes"}).
		Draft("edit", []string{"removed"}).
		Draft("edit", []string{"title", "notes"}).
		DefaultDraft("edit", []string{"title"})
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status"), filament.NewAttribute("active")}).
			Pages(map[string]*filament.Page{
				"edit": filament.NewResourcePage("/{record}/edit").AgentContext(settings).
					Content(filament.NewSchema(forms.NewForm("edit").Schema([]filament.Component{
						forms.NewTextInput("title"), forms.NewTextarea("notes"), forms.NewTextInput("removed"),
					}).SubmitUsing(func(*filament.Context, map[string]any) error { return nil }))),
			})
	})
	const item = "1:original:page:project"
	app.fake.For("project-assistant", readItem(item), aitest.Text("Atlas"))
	edit := app.visit(app.as(1), "projects/1/edit")
	if fields := edit.fields(); !slices.Equal(fields, []string{"project", "currency", "name", "status", "title", "notes"}) {
		t.Fatalf("got choices %q, want the latest defaults and optional fields without duplicates", fields)
	}
	source := edit.agent.Source
	choices := source.Choices
	if want := []string{choices[0].Key, choices[2].Key, choices[4].Key}; !slices.Equal(source.Defaults, want) {
		t.Fatalf("got defaults %q, want %q", source.Defaults, want)
	}
	result(edit.ask("send", map[string]any{"source": source.Key, "question": "Which project?", "choices": []string{choices[0].Key}}))
	app.assertReads("Which project?", []string{item}, map[string]any{item: "Atlas"})
}

func TestAgentTableAndDefaultTableReplaceEachOtherAndWithoutTableClearsBoth(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).Pages(map[string]*filament.Page{
			"index":    filament.NewListRecords("/").AgentContext(agents.NewAgentContext().Table("other").DefaultTable("projects")),
			"optional": filament.NewListRecords("/optional").AgentContext(agents.NewAgentContext().DefaultTable("other").Table("projects")),
			"cleared":  filament.NewListRecords("/cleared").AgentContext(agents.NewAgentContext().DefaultTable("projects").WithoutTable()),
		})
	})
	alice := app.as(1)
	source := app.visit(alice, "projects").agent.Source
	if len(source.Choices) != 1 || !slices.Equal(source.Defaults, []string{source.Choices[0].Key}) {
		t.Fatalf("got source %+v, want only the preselected table", source)
	}
	alice.Get("/admin/projects/optional").AssertOK().AssertProp("panel.agent.source.choices.0.field", "projects").AssertPropMissing("panel.agent.source.defaults")
	alice.Get("/admin/projects/cleared").AssertOK().AssertPropMissing("panel.agent.source.choices.0").AssertPropMissing("panel.agent.source.defaults")
}

func TestAgentStartsOnlyOnEnabledPagesAndSharesOnlyExplicitlySelectedDraftValues(t *testing.T) {
	app := newAgentApp(t, nil)
	draft, suggestion := app.cases.Draft, app.cases.Suggestion
	app.fake.For("general-assistant", aitest.Text(draft.Unshared.Answer), readItem(draft.Shared.Item), aitest.Text(draft.Shared.Answer),
		aitest.Call(suggestion.Tool, suggestion.Arguments), aitest.Text(suggestion.Answer))
	alice := app.as(1)
	disabled := app.visit(alice, "billing")
	if disabled.agent.Source != nil {
		t.Fatal("the disabled page offered an agent")
	}
	disabled.ask("send", map[string]any{"question": "Hello"}).AssertNotFound()
	edit := app.visit(alice, "projects/1/edit")
	if fields := edit.fields(); !slices.Equal(fields, []string{"name", "description"}) {
		t.Fatalf("draft choices are %q, want only the editable text fields", fields)
	}
	if choice := edit.agent.Source.Choices[0]; choice.Label != "Project name" || choice.Component != "edit" {
		t.Fatalf("draft choice %+v, want the field label and the form key", choice)
	}
	keys := map[string]string{}
	for _, choice := range edit.agent.Source.Choices {
		keys[choice.Field] = choice.Key
	}
	var defaults []string
	for _, field := range draft.Defaults {
		defaults = append(defaults, keys[field])
	}
	if got := edit.agent.Source.Defaults; !slices.Equal(got, defaults) {
		t.Fatalf("got draft defaults %q, want %q", got, defaults)
	}
	key := keys["name"]
	request := func(arguments map[string]any) map[string]any {
		arguments["source"] = edit.agent.Source.Key
		arguments["draft"] = map[string]any{key: draft.Name, keys["description"]: "Other draft", "secret": draft.Secret}

		return arguments
	}
	result(edit.ask("send", request(map[string]any{"question": draft.Unshared.Question})))
	edit.ask("send", request(map[string]any{"question": draft.Shared.Question, "choices": []any{"secret"}})).AssertStatus(draft.InvalidStatus)
	shared := result(edit.ask("send", request(map[string]any{"question": draft.Shared.Question, "choices": []any{key, keys["description"]}}))).Result
	if coverage := shared.Messages[0].Coverage; len(coverage) != 1 || coverage[0] != (agentCoverage{Title: edit.agent.Source.Title, Kind: "draft", Label: "Project name", Component: "edit"}) {
		t.Fatalf("coverage %+v, want the draft with its form key", coverage)
	}
	id := shared.ID
	app.assertReads(draft.Unshared.Question, nil, map[string]any{})
	app.assertReads(draft.Shared.Question, []string{draft.Shared.Item, "2:original:draft:edit:description"}, map[string]any{draft.Shared.Item: draft.Name})
	suggested := result(edit.ask("send", request(map[string]any{"id": id, "revision": 1, "question": suggestion.Question, "choices": []any{key}})))
	app.assertReads(suggestion.Question, []string{draft.Shared.Item}, map[string]any{})
	if coverage := suggested.Result.Messages[1].Coverage; len(coverage) != 0 {
		t.Fatalf("got coverage %+v, want no reads for a suggestion alone", coverage)
	}
	if got := suggested.Result.Messages[1].Suggestions; len(got) != 1 || got[0]["original"] != draft.Name || got[0]["value"] != suggestion.Arguments["value"] ||
		got[0]["choice"] != key || got[0]["label"] != "Project name" {
		t.Fatalf("suggestions %v", got)
	}
	for _, request := range app.fake.Requests() {
		for _, tool := range request.Request.Tools {
			if tool.Name != suggestion.Tool && tool.Name != "readContext" {
				t.Fatalf("the agent received the tool %q", tool.Name)
			}
			definition := fmt.Sprint(tool)
			if strings.Contains(definition, draft.Name) || strings.Contains(definition, draft.Secret) || strings.Contains(definition, "Other draft") {
				t.Fatalf("the tool definition contained a draft: %s", definition)
			}
		}
	}
	stored, err := db.Table("projects").WhereEq("id", 1).Select("name").Get[struct{ Name string }](app.client.Context())
	if err != nil || stored[0].Name != "Atlas" {
		t.Fatalf("the suggestion changed the project: %v %v", stored, err)
	}
	app.visit(app.as(2), "home").ask("open", map[string]any{"id": id}).AssertNotFound()
}

func TestAgentRequestsOnlySelectedEditableDraftChangesOnceAndLeavesCompetingSuggestionsForReview(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Pages(map[string]*filament.Page{
			"edit": filament.NewResourcePage("/{record}/edit").
				AgentContext(agents.NewAgentContext().
					EditableDraft("edit", []string{"description"}).
					Draft("edit", []string{"description"}).
					EditableDraft("edit", []string{"name", "notes", "count", "secret", "owner"}).
					DefaultDraft("edit", []string{"name"})).
				Content(filament.NewSchema(forms.NewForm("edit").Schema([]filament.Component{
					forms.NewTextInput("name"), forms.NewTextarea("description"), forms.NewTextarea("notes"),
					forms.NewTextInput("count").Integer(), forms.NewTextInput("secret").Password(), forms.NewTextInput("owner").ReadOnly(true),
				}).SubmitUsing(func(*filament.Context, map[string]any) error { return errors.New("the agent submitted the form") }))),
		})
	})
	edit := app.cases.Edit
	app.fake.For("project-assistant",
		aitest.Call(edit.Tool, map[string]string{"target": "draft:edit:description", "value": "Not editable"}),
		aitest.Call(edit.Tool, map[string]string{"target": "draft:edit:notes", "value": "Not selected"}),
		aitest.Call(edit.Tool, edit.Arguments),
		aitest.Call(edit.Tool, map[string]any{"target": edit.Arguments["target"], "value": strings.Repeat("x", 8001)}),
		aitest.Text(edit.Answer),
		aitest.Call(app.cases.Suggestion.Tool, map[string]any{"target": edit.Arguments["target"], "value": "Proposed"}),
		aitest.Call(edit.Tool, edit.Arguments), aitest.Text(edit.Answer),
		aitest.Text("No changes."))
	alice := app.as(1)
	page := app.visit(alice, "projects/1/edit")
	if fields := page.fields(); !slices.Equal(fields, []string{"name", "description", "notes", "count"}) {
		t.Fatalf("got draft choices %q, want only shareable fields without duplicates", fields)
	}
	choices := page.agent.Source.Choices
	name, description := choices[0].Key, choices[1].Key
	alice.Get("/admin/projects/1/edit").AssertOK().
		AssertProp("panel.agent.source.defaults", []string{name}).
		AssertProp("panel.agent.source.choices.0.editable", true).
		AssertPropMissing("panel.agent.source.choices.1.editable").
		AssertProp("panel.agent.source.choices.2.editable", true).
		AssertPropMissing("panel.agent.source.choices.3.editable")
	turn := map[string]any{
		"source": page.agent.Source.Key, "question": edit.Question, "choices": []string{name, description},
		"draft": map[string]any{name: nil, description: "Keep this", choices[2].Key: "Not selected"},
	}
	sent := page.ask("send", turn).AssertOK().AssertJSONPath("result.edits", []string{name}).
		AssertJSONPath("result.messages.0.suggestions", []map[string]any{{
			"kind": "draft", "component": "edit", "field": "name", "label": "Name", "choice": name,
			"original": nil, "value": edit.Arguments["value"],
		}}).AssertJSONMissingPath("result.messages.0.edits")
	id := result(sent).Result.ID
	page.ask("open", map[string]any{"id": id}).AssertOK().AssertJSONMissingPath("result.edits").
		AssertJSONPath("result.messages.0.suggestions.0.choice", name)
	turn["id"], turn["revision"] = id, 1
	page.ask("send", turn).AssertOK().AssertJSONMissingPath("result.edits").
		AssertJSONPath("result.messages.1.suggestions.0.value", "Proposed").AssertJSONMissingPath("result.messages.1.suggestions.1")
	stored, err := db.Table("projects").WhereEq("id", 1).Select("name").Get[struct{ Name string }](app.client.Context())
	if err != nil || stored[0].Name != "Atlas" {
		t.Fatalf("the edit changed the saved project: %v %v", stored, err)
	}

	other := app.visit(alice, "projects/2/edit")
	otherName := other.agent.Source.Choices[0].Key
	other.ask("send", map[string]any{
		"id": id, "revision": 2, "source": other.agent.Source.Key, "question": edit.Question,
		"choices": []string{otherName}, "draft": map[string]any{otherName: "Orion"},
	}).AssertOK().AssertJSONMissingPath("result.edits")
	requests := app.fake.Requests()
	if names := toolNames(requests[len(requests)-1]); !slices.Equal(names, []string{"readContext"}) {
		t.Fatalf("got tools %q, want only read access to the additional draft", names)
	}
}

func TestAgentKeepsAnEditForReviewWhenTheFieldLosesEditAccessDuringTheTurn(t *testing.T) {
	allowed := true
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		settings := agents.NewAgentContext().
			DefaultDraft("edit", []string{"name"}).
			EditableDraft("edit", func(ctx *filament.Context) ([]string, error) {
				record, err := ctx.Subject[project]()
				if err != nil || !allowed || record == nil || record.ID != 1 {
					return nil, err
				}

				return []string{"name"}, nil
			})
		projects.Pages(map[string]*filament.Page{
			"edit": filament.NewResourcePage("/{record}/edit").AgentContext(settings).
				Content(filament.NewSchema(forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("name")}).
					SubmitUsing(func(*filament.Context, map[string]any) error { return nil }))),
		})
	})
	edit := app.cases.Edit
	app.fake.For("project-assistant", aitest.Call(edit.Tool, edit.Arguments))
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		allowed = false

		return aitest.Text(edit.Answer), nil
	})
	page := app.visit(app.as(1), "projects/1/edit")
	name := page.agent.Source.Choices[0].Key
	page.ask("send", map[string]any{
		"source": page.agent.Source.Key, "question": edit.Question, "choices": []string{name}, "draft": map[string]any{name: app.cases.Draft.Name},
	}).AssertOK().AssertJSONMissingPath("result.edits").AssertJSONMissingPath("result.attached.0.editable").
		AssertJSONPath("result.messages.0.suggestions.0.original", app.cases.Draft.Name).
		AssertJSONPath("result.messages.0.suggestions.0.value", edit.Arguments["value"])
}

func TestAgentLimitsTableSuggestionsToSupportedSettingsAndKeepsSelectedRecordsExplicit(t *testing.T) {
	app := newAgentApp(t, nil)
	app.fake.For("project-assistant",
		aitest.Call("suggestChange", map[string]any{"target": "sort:table:budget", "value": "asc"}),
		aitest.Call("suggestChange", map[string]any{"target": "filter:table:cost:amount", "value": "11"}),
		aitest.Call("suggestChange", map[string]any{"target": "sort:table:name", "value": "desc"}),
		aitest.Call("suggestChange", map[string]any{"target": "filter:table:name", "value": "Orion"}),
		aitest.Text("Try this view."))
	page := app.visit(app.as(1), "projects")
	var kinds []string
	for _, choice := range page.agent.Source.Choices {
		kinds = append(kinds, choice.Kind)
	}
	if !slices.Equal(kinds, []string{"selection", "selection", "table"}) {
		t.Fatalf("choices %q", kinds)
	}
	choices := page.agent.Source.Choices
	if defaults := page.agent.Source.Defaults; !slices.Equal(defaults, []string{choices[2].Key}) {
		t.Fatalf("got defaults %q, want only the table", defaults)
	}
	app.rowsForbidden = true
	sent := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Sort and filter", "choices": []any{choices[0].Key, choices[2].Key}}))
	suggestions := sent.Result.Messages[0].Suggestions
	if len(suggestions) != 2 || suggestions[0]["kind"] != "sort" || suggestions[1]["kind"] != "filter" {
		t.Fatalf("suggestions %v", suggestions)
	}
	if names := toolNames(app.fake.Requests()[0]); slices.Contains(names, app.cases.Edit.Tool) {
		t.Fatalf("got tools %q, want no draft edits for table controls", names)
	}
	app.assertReads("Sort and filter", []string{"1:original:selection"}, map[string]any{})
	if coverage := sent.Result.Messages[0].Coverage; len(coverage) != 0 {
		t.Fatalf("got coverage %+v, want no reads for suggestions without a table snapshot", coverage)
	}

	// History with a suggestion for a setting the table no longer supports is unavailable.
	app.sortable = false
	if listed := result(page.ask("list", map[string]any{})); len(listed.Result.Items) != 0 {
		t.Fatalf("items %v, want none", listed.Result.Items)
	}
	page.ask("open", map[string]any{"id": sent.Result.ID}).AssertNotFound()
}

func TestAgentReadsOnlyAppliedTableControlsAndChosenRecordsAndRechecksControlsOnReopen(t *testing.T) {
	app := newAgentApp(t, nil)
	alice := app.as(1)
	page := app.visit(alice, "projects")
	app.rowsForbidden = true
	choices := page.agent.Source.Choices
	table := choices[2].Key
	const question = "What is applied?"
	const tableItem, selection = "1:original:table:table", "2:original:selection"
	turn := func(snapshot any) map[string]any {
		return map[string]any{
			"source": page.agent.Source.Key, "question": question, "choices": []string{table, choices[0].Key},
			"tables": map[string]any{table: snapshot},
		}
	}
	for _, invalid := range []any{
		nil,
		[]string{"desc"},
		map[string]any{"filter:table:name": 1},
		map[string]any{"sort:table:name": nil},
		map[string]string{"filter:table:name": strings.Repeat("x", 8001)},
		map[string]string{"filter:table:cost:amount": "11"},
		map[string]string{"sort:table:budget": "asc"},
	} {
		page.ask("send", turn(invalid)).AssertStatus(422)
	}
	controls := map[string]string{"filter:table:name": "Atlas", "sort:table:name": "desc"}
	app.fake.For("project-assistant", readItem(tableItem), aitest.Text("Sorted by name."), readItem(selection), aitest.Text("Atlas."))
	first := result(page.ask("send", turn(controls))).Result
	app.assertReads(question, []string{tableItem, selection}, map[string]any{tableItem: controls})
	if coverage := first.Messages[0].Coverage; len(coverage) != 1 || coverage[0].Kind != "table" {
		t.Fatalf("got coverage %+v, want only the table", coverage)
	}
	home := app.visit(alice, "home")
	followUp := turn(controls)
	followUp["id"], followUp["revision"], followUp["question"] = first.ID, 1, "Which project?"
	home.ask("send", followUp).AssertStatus(422)
	delete(followUp, "tables")
	second := result(home.ask("send", followUp)).Result
	app.assertReads("Which project?", []string{selection}, map[string]any{selection: map[string]string{"name": "Atlas"}})
	if coverage := second.Messages[1].Coverage; len(coverage) != 1 || coverage[0].Kind != "selection" {
		t.Fatalf("got coverage %+v, want only the selected record", coverage)
	}
	result(home.ask("open", map[string]any{"id": first.ID}))
	app.sortable = false
	home.ask("open", map[string]any{"id": first.ID}).AssertNotFound()
}

func TestAgentKeepsAnAppliedSortWhenTheUserHidesItsColumnWithoutOfferingUnreadableColumns(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Table(tables.NewTable().Columns(
			tables.NewTextColumn("name").Toggleable(true).Sortable(true),
			tables.NewTextColumn("budget").Toggleable(true).Sortable(true),
		)).Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").AgentContext(agents.NewAgentContext().Table("projects")),
		})
	})
	alice := app.as(1)
	page := app.visit(alice, "projects")
	alice.PostJSON(page.methods, call("projects", "getRecords", map[string]any{
		"sort": "name", "direction": "desc",
		"columnManager": map[string]any{"reordered": false, "columns": []map[string]any{{"name": "name", "visible": false}}},
	}, nil)).AssertOK().AssertJSONCount("result.columns", 0).AssertJSONPath("result.sorts.0.name", "name")
	table := page.agent.Source.Choices[0].Key
	turn := func(field string) map[string]any {
		return map[string]any{
			"source": page.agent.Source.Key, "question": "How is this sorted?", "choices": []string{table},
			"tables": map[string]any{table: map[string]string{"sort:projects:" + field: "desc"}},
		}
	}
	page.ask("send", turn("budget")).AssertStatus(422)
	app.fake.For("project-assistant", readItem("1:original:table:projects"), aitest.Text("By name, descending."))
	id := result(page.ask("send", turn("name"))).Result.ID
	page.ask("open", map[string]any{"id": id}).AssertOK()
}

func TestAgentReadsAndSuggestsNamedSortsOnlyOnTheTabThatOffersThem(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
			Lists(map[string]*filament.RecordList{
				"ranked": filament.NewRecordList().SortQuery("priority", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
					return query.OrderByDirection("status", direction)
				}),
			}).
			Pages(map[string]*filament.Page{
				"index": filament.NewListRecords("/").
					Tabs(filament.NewListTab("all"), filament.NewListTab("ranked").List("ranked")).
					AgentContext(agents.NewAgentContext().Table("projects")),
			})
	})
	const question, item, target = "Can you reverse the order?", "1:original:table:projects", "sort:projects:priority"
	controls := map[string]string{target: "asc"}
	turn := func(page agentVisit) map[string]any {
		table := page.agent.Source.Choices[0].Key

		return map[string]any{
			"source": page.agent.Source.Key, "question": question, "choices": []string{table},
			"tables": map[string]any{table: controls},
		}
	}
	alice := app.as(1)
	all := app.visit(alice, "projects")
	all.ask("send", turn(all)).AssertStatus(422)
	ranked := app.visit(alice, "projects?tab=ranked")
	app.fake.For("project-assistant", readItem(item), aitest.Call("suggestChange", map[string]string{"target": target, "value": "desc"}), aitest.Text("Try descending priority."))
	sent := result(ranked.ask("send", turn(ranked))).Result
	app.assertReads(question, []string{item}, map[string]any{item: controls})
	if suggestions := sent.Messages[0].Suggestions; len(suggestions) != 1 || suggestions[0]["kind"] != "sort" || suggestions[0]["field"] != "priority" || suggestions[0]["label"] != "Priority" || suggestions[0]["value"] != "desc" {
		t.Fatalf("got suggestions %v, want descending priority", suggestions)
	}
	result(all.ask("open", map[string]any{"id": sent.ID}))
}

func TestAgentRechecksTheTableTargetsBeforeReturningTheSnapshot(t *testing.T) {
	app := newAgentApp(t, nil)
	page := app.visit(app.as(1), "projects")
	app.rowsForbidden = true
	table := page.agent.Source.Choices[2].Key
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		if app.sortable {
			app.sortable = false

			return readItem("1:original:table:table"), nil
		}

		return aitest.Text("Withheld answer"), nil
	})
	page.ask("send", map[string]any{
		"source": page.agent.Source.Key, "question": "Which sort?", "choices": []string{table},
		"tables": map[string]any{table: map[string]string{"sort:table:name": "desc"}},
	}).AssertNotFound().AssertDontSee("Withheld answer")
	app.assertToolUnavailable()
}

func TestAgentReadsFreshValuesAndChecksAccessOnTheAdditionalPageAtInvocation(t *testing.T) {
	app := newAgentApp(t, nil)
	alice := app.as(1)
	first, second := app.visit(alice, "projects/1"), app.visit(alice, "projects/2")
	app.fake.For("project-assistant", aitest.Text("Ready."))
	id := result(first.ask("send", map[string]any{"source": first.agent.Source.Key, "question": "Ready?"})).Result.ID
	const item = "2:additional:record:name"
	app.fake.RespondFunc(func(request aitest.RecordedRequest) (aitest.Reply, error) {
		messages := request.Request.Messages
		if messages[len(messages)-1].Role == ai.RoleTool {
			return aitest.Text("Answer"), nil
		}
		values := db.Values{"name": "New Orion"}
		if request.LastUserText() == "Again?" {
			values = db.Values{"active": false}
		}
		_, err := db.Table("projects").WhereEq("id", 2).Update(app.client.Context(), values)

		return readItem(item), err
	})
	turn := map[string]any{
		"id": id, "revision": 1, "source": second.agent.Source.Key, "question": "Which other project?",
		"choices": []string{first.agent.Source.Choices[0].Key, second.agent.Source.Choices[0].Key},
	}
	message := result(second.ask("send", turn)).Result.Messages[1]
	app.assertReads("Which other project?", []string{"1:original:record:name", item}, map[string]any{item: "New Orion"})
	if len(message.Coverage) != 1 || message.Coverage[0].Title != "View #2" {
		t.Fatalf("got coverage %+v, want only the additional record", message.Coverage)
	}
	turn["revision"], turn["question"] = 2, "Again?"
	app.visit(alice, "home").ask("send", turn).AssertNotFound().AssertDontSee("Answer")
	app.assertToolUnavailable()
}

func TestAgentRechecksPageAccessBeforeReadsAndDistinguishesPolicyFailuresFromDenials(t *testing.T) {
	var access error
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Pages(map[string]*filament.Page{
			"view": filament.NewResourcePage("/{record}").
				AuthorizeAccess(func(*filament.Context) error { return access }).
				AgentContext(agents.NewAgentContext().Record([]string{"name"})),
		})
	})
	alice := app.as(1)
	page, home := app.visit(alice, "projects/1"), app.visit(alice, "home")
	app.fake.For("project-assistant", aitest.Text("Ready."))
	id := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Ready?"})).Result.ID
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		if access == nil {
			access = auth.DenyWithStatus(451)

			return readItem("1:original:record:name"), nil
		}

		return aitest.Text("Withheld answer"), nil
	})
	home.ask("send", map[string]any{
		"id": id, "revision": 1, "question": "Which project?", "choices": []string{page.agent.Source.Choices[0].Key},
	}).AssertNotFound().AssertDontSee("Withheld answer")
	app.assertToolUnavailable()
	home.ask("open", map[string]any{"id": id}).AssertNotFound()
	access = web.Errorf(422, "Policy failed")
	home.ask("open", map[string]any{"id": id}).AssertStatus(422)
	home.ask("list", map[string]any{}).AssertStatus(422)
}

func TestAgentSeparatesPrivateHistoryFromSharedAnswersAndRechecksTheFixedAudience(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).
			Views([]*agents.View{agents.NewView("projects")}).
			AuthorizeUsing(func(_ *filament.Context, participant *panelUser) error {
				return auth.Allow(participant.Name != "Revoked")
			}).
			AudienceUsing(func(ctx *filament.Context) ([]panelUser, error) {
				query, err := ctx.NewQuery[panelUser]()
				if err != nil {
					return nil, err
				}

				return query.OrderBy("id").Get(ctx)
			}))
	})
	app.fake.For("project-assistant", aitest.Text("Private answer"), aitest.Text("Shared answer"))
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		if _, err := db.Table("panel_users").WhereEq("name", "Bob").Update(app.client.Context(), db.Values{"name": "Revoked"}); err != nil {
			return aitest.Reply{}, err
		}

		return aitest.Text("Withheld answer"), nil
	})
	alice := app.as(1)
	page := app.visit(alice, "projects/1")
	source := page.agent.Source
	if source.Audience == nil || !slices.Equal(source.Audience.Names, []string{"Bob"}) {
		t.Fatalf("audience %+v", source.Audience)
	}
	private := result(page.ask("send", map[string]any{"source": source.Key, "question": "Private question"})).Result.ID
	shared := func(arguments map[string]any) map[string]any {
		arguments["source"], arguments["question"], arguments["audience"] = source.Key, "Private question", source.Audience.Key

		return arguments
	}
	page.ask("send", shared(map[string]any{"id": private, "revision": 1})).AssertStatus(422)
	page.ask("send", shared(map[string]any{"choices": []any{source.Choices[0].Key}})).AssertStatus(422)
	id := result(page.ask("send", shared(map[string]any{}))).Result.ID
	if names := toolNames(app.fake.Requests()[1]); len(names) != 0 {
		t.Fatalf("got tools %q, want none in a shared conversation", names)
	}
	bob := app.visit(app.as(2), "home")
	listed := bob.ask("list", map[string]any{})
	if items := result(listed).Result.Items; len(items) != 1 || items[0].ID != id || !items[0].Shared || items[0].Preview != "Shared answer" || strings.Contains(listed.Body, "Private") {
		t.Fatalf("Bob's items %+v", items)
	}
	bob.ask("open", map[string]any{"id": private}).AssertNotFound()
	opened := bob.ask("open", map[string]any{"id": id})
	if body := result(opened).Result; !body.ReadOnly || body.Messages[0].Answer != "Shared answer" || body.Messages[0].Question != nil || strings.Contains(opened.Body, "Private") {
		t.Fatalf("Bob opened %+v", body)
	}
	bob.ask("send", map[string]any{"id": id, "revision": 1, "question": "Continue"}).AssertNotFound()
	withheld := page.ask("send", shared(map[string]any{}))
	withheld.AssertNotFound()
	if strings.Contains(withheld.Body, "Withheld answer") {
		t.Fatal("the answer was published after the audience lost access")
	}
	home := app.visit(alice, "home")
	home.ask("open", map[string]any{"id": id}).AssertNotFound()
	result(home.ask("open", map[string]any{"id": private}))
}

func TestAgentNeverResumesAConversationUnderTheSameAgentAtABroaderLevel(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(generalAssistant))
	})
	app.fake.For("general-assistant", aitest.Text("Resource answer"))
	page := app.visit(app.as(1), "projects/1")
	id := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Which project?"})).Result.ID
	result(page.ask("open", map[string]any{"id": id}))
	app.projects.InheritAgent()
	if moved := app.visit(app.as(1), "projects/1"); moved.agent.Source == nil || moved.agent.Source.Key == page.agent.Source.Key {
		t.Fatal("the panel agent reused the resource agent's source")
	}
	page.ask("open", map[string]any{"id": id}).AssertNotFound()
	page.ask("send", map[string]any{"id": id, "revision": 1, "question": "Continue"}).AssertNotFound()
}

func toolNames(request aitest.RecordedRequest) []string {
	names := []string{}
	for _, tool := range request.Request.Tools {
		names = append(names, tool.Name)
	}

	return names
}

func coveredTool(coverage []agentCoverage, ran bool) bool {
	return len(coverage) == 1 && coverage[0].Ran != nil && *coverage[0].Ran == ran &&
		coverage[0].Title == "View #1" && coverage[0].Kind == "tool" && coverage[0].Label == "Project Summary" && coverage[0].Component == ""
}

func TestAgentOffersOnlyChosenToolsFromTheOriginalPageAndRechecksAccessBeforeReusingHistory(t *testing.T) {
	var reads []string
	own := ai.Function("advisorOwn", "The advisor's own tool.", func(context.Context, struct{}) (string, error) {
		t.Error("the advisor's own tool ran")

		return "", nil
	}).WithSchema(ai.NoInput)
	// The advisor tries to restore its own tool from a hook and from step middleware.
	advisor := projectAssistant.Tools(own).OnStepStart(func(_ context.Context, step *ai.PendingStep) error {
		step.Tools = append(step.Tools, own)

		return nil
	}).Use(ai.Middleware{Step: func(ctx context.Context, step *ai.PendingStep, next ai.NextStep) (ai.StepOutcome, error) {
		step.Tools = append(step.Tools, own)

		return next(ctx, step)
	}})
	agent := agents.NewAgent(advisor)
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agent.Tools(func(ctx *filament.Context) ([]ai.Tool, error) {
			record, err := ctx.Subject[project]()
			if err != nil || record == nil {
				return nil, err
			}

			return []ai.Tool{ai.Function("projectSummary", "Read the selected project name.", func(ctx context.Context, _ struct{}) (string, error) {
				found, err := projects.Find(ctx, record.ID, "name")
				if err != nil || found == nil {
					return "", errors.New("project summary unavailable")
				}
				reads = append(reads, fmt.Sprint(found.Attributes["name"]))

				return reads[len(reads)-1], nil
			}).WithSchema(ai.NoInput)}, nil
		}))
	})
	read := app.cases.Read
	app.fake.For("project-assistant", aitest.Text("No tools selected"), aitest.Call(read.Tool, nil), aitest.Text(read.Answer), aitest.Text("No read needed."))
	alice := app.as(1)
	first, second := app.visit(alice, "projects/1"), app.visit(alice, "projects/2")
	if choice := first.agent.Source.Choices[0]; choice.Kind != "tool" || choice.Field != read.Tool {
		t.Fatalf("first choice %+v, want the %s tool", choice, read.Tool)
	}
	if defaults := first.agent.Source.Defaults; !slices.Equal(defaults, []string{first.agent.Source.Choices[1].Key}) {
		t.Fatalf("got defaults %q, want the record name without the tool", defaults)
	}
	id := result(first.ask("send", map[string]any{"source": first.agent.Source.Key, "question": "Hello"})).Result.ID
	turn := func(choice string) map[string]any {
		return map[string]any{"id": id, "revision": 1, "question": read.Question, "source": second.agent.Source.Key, "choices": []any{choice}}
	}
	second.ask("send", turn(second.agent.Source.Choices[0].Key)).AssertStatus(422)
	if message := result(second.ask("send", turn(first.agent.Source.Choices[0].Key))).Result.Messages[1]; message.Answer != read.Answer ||
		!coveredTool(message.Coverage, true) {
		t.Fatalf("message %+v, want the answer and that the tool ran", message)
	}
	requests := app.fake.Requests()
	if len(requests) != 3 || len(toolNames(requests[0])) != 0 {
		t.Fatalf("got %d requests, the first with tools %q, want a first turn without tools", len(requests), toolNames(requests[0]))
	}
	for _, request := range requests[1:] {
		if names := toolNames(request); !slices.Equal(names, []string{read.Tool}) {
			t.Fatalf("the model was offered %q, want only the chosen tool", names)
		}
	}
	home := app.visit(alice, "home")
	result(home.ask("open", map[string]any{"id": id}))
	if !slices.Equal(reads, []string{read.Result}) {
		t.Fatalf("reads %q, want one read of the original project without replay", reads)
	}
	unused := result(home.ask("send", map[string]any{"id": id, "revision": 2, "question": "Anything else?", "choices": []any{first.agent.Source.Choices[0].Key}}))
	if coverage := unused.Result.Messages[2].Coverage; !coveredTool(coverage, false) {
		t.Fatalf("coverage %+v, want the tool marked as not run", coverage)
	}

	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	home.ask("open", map[string]any{"id": id}).AssertNotFound()
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"active": true}); err != nil {
		t.Fatal(err)
	}
	result(home.ask("open", map[string]any{"id": id}))
	agent.Tools([]ai.Tool{})
	home.ask("open", map[string]any{"id": id}).AssertNotFound()
	if items := result(home.ask("list", map[string]any{})).Result.Items; len(items) != 0 {
		t.Fatalf("items %v, want none after the tool was removed", items)
	}
	if len(reads) != 1 {
		t.Fatalf("reads %q, want no replay", reads)
	}
}

func TestAgentRejectsReservedAndDuplicateToolNames(t *testing.T) {
	tool := func(name string) ai.Tool {
		return ai.Function(name, "A tool.", func(context.Context, struct{}) (string, error) { return "", nil }).WithSchema(ai.NoInput)
	}
	for _, tools := range [][]ai.Tool{{tool("readContext")}, {tool("suggestChange")}, {tool("editDraft")}, {tool("showView")}, {tool("projectSummary"), tool("projectSummary")}} {
		app := newAgentApp(t, func(projects *filament.Resource[project]) {
			projects.Agent(agents.NewAgent(projectAssistant).Tools(tools))
		})
		if response := app.as(1).Get("/admin/projects/1"); response.Status != 500 || !strings.Contains(fmt.Sprint(response.Cause), "reserved or already in use") {
			t.Fatalf("got %d %v, want a tool name error", response.Status, response.Cause)
		}
	}
}

func TestAgentRejectsBlankNumericAndDuplicateViewNames(t *testing.T) {
	for _, name := range []string{"", " ", "0", "-1.25", " 1e3 "} {
		for kind, configure := range map[string]func(){
			"view":  func() { agents.NewView(name) },
			"input": func() { agents.NewResult("summary").Input(name) },
		} {
			t.Run(kind+"/"+name, func(t *testing.T) {
				defer func() {
					if recover() == nil {
						t.Fatalf("accepted %q as a %s name", name, kind)
					}
				}()
				configure()
			})
		}
	}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Views([]*agents.View{agents.NewView("summary"), agents.NewResult("summary")}))
	})
	if response := app.as(1).Get("/admin/projects/1"); response.Status != 500 || !strings.Contains(fmt.Sprint(response.Cause), "unique name") {
		t.Fatalf("got %d %v, want a duplicate view error", response.Status, response.Cause)
	}
}

func TestAgentKeepsTheLastValidViewPerNameAndRechecksSavedInputsWithoutPrompting(t *testing.T) {
	definitions := []*agents.View{
		agents.NewView("projects").Input("direction", "asc", "desc"),
		agents.NewResult("summary").Input("text"),
	}
	agent := agents.NewAgent(projectAssistant.ToolConcurrency(3)).Views(func(ctx *filament.Context) ([]*agents.View, error) {
		record, err := ctx.Subject[project]()
		if err != nil || record == nil || record.Name != "Atlas" {
			return nil, err
		}

		return definitions, nil
	})
	app := newAgentApp(t, func(projects *filament.Resource[project]) { projects.Agent(agent) })
	views := app.cases.Views
	first := map[string]any{"view": "projects", "inputs": map[string]string{"direction": "asc"}}
	valid := aitest.Call(views.Tool, first).Call(views.Tool, views.Result).Call(views.Tool, views.Live)
	var invalid aitest.Reply
	for _, arguments := range views.Invalid {
		invalid = invalid.Call(views.Tool, arguments)
	}
	invalid = invalid.Call(views.Tool, map[string]any{"view": "projects", "inputs": views.Result["inputs"]})
	for _, inputs := range []map[string]any{{}, {"other": "note"}, {"text": nil}, {"text": 1}, {"text": strings.Repeat("é", 4000) + "!"}} {
		invalid = invalid.Call(views.Tool, map[string]any{"view": "summary", "inputs": inputs})
	}
	invalid = invalid.Call(views.Tool, map[string]any{"view": "projects", "inputs": first["inputs"], "url": "/private"})
	app.fake.For("project-assistant", valid, invalid, aitest.Text(views.Answer))
	alice := app.as(1)
	page := app.visit(alice, "projects/1")
	sent := page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": views.Question}).AssertOK().
		AssertJSONPath("result.messages.0.views", views.Expected).AssertJSONPath("result.messages.0.coverage", []any{})
	id := result(sent).Result.ID
	requests := app.fake.Requests()
	if names := toolNames(requests[0]); !slices.Equal(names, []string{views.Tool}) {
		t.Fatalf("got tools %q, want only %s", names, views.Tool)
	}
	tool := requests[0].Request.Tools[0]
	if !strings.Contains(tool.Description, `"direction":["asc","desc"]`) || !strings.Contains(tool.Description, `"text":[]`) || strings.Contains(tool.Description, "Atlas") {
		t.Fatalf("got description %q, want the input options and no records", tool.Description)
	}
	// Strict providers require every property in an object, including unrelated optional inputs.
	encoded, err := json.Marshal(tool.Schema.Raw)
	if err != nil {
		t.Fatal(err)
	}
	var schema map[string]any
	if err := json.Unmarshal(encoded, &schema); err != nil {
		t.Fatal(err)
	}
	if !matchesSchema(t, schema, views.Live) || !matchesSchema(t, schema, views.Result) {
		t.Fatalf("expected each view's own inputs to satisfy %s", encoded)
	}
	for _, inputs := range []map[string]any{{}, {"direction": "asc", "text": nil}, {"direction": "asc", "text": "extra"}} {
		if matchesSchema(t, schema, map[string]any{"view": "projects", "inputs": inputs}) {
			t.Fatalf("unexpected inputs %v satisfy %s", inputs, encoded)
		}
	}
	for index, want := range []string{"View requested. No records were returned.", "The view or its inputs are not allowed."} {
		messages := requests[index+1].Request.Messages
		results := messages[len(messages)-1].ToolResults()
		if len(results) == 0 {
			t.Fatal("no tool results returned to the model")
		}
		for _, output := range results {
			if output.IsError || string(output.Output) != strconv.Quote(want) {
				t.Fatalf("got %s, want only %q", output.Output, want)
			}
		}
	}

	home := app.visit(alice, "home")
	reference := map[string]any{"id": id, "message": 0, "view": 0}
	home.ask("view", reference).AssertOK().AssertExactJSON(map[string]any{"result": map[string]bool{"available": true}})
	home.ask("view", map[string]any{"id": id, "message": 0, "view": 1}).AssertNotFound()
	home.ask("view", map[string]any{"id": id, "message": 0, "view": 2}).AssertNotFound()
	home.ask("view", map[string]any{"id": id, "message": 1, "view": 0}).AssertNotFound()
	for _, bad := range []any{nil, -1, "0", 0.5, true} {
		home.ask("view", map[string]any{"id": id, "message": bad, "view": 0}).AssertStatus(422)
		home.ask("view", map[string]any{"id": id, "message": 0, "view": bad}).AssertStatus(422)
	}
	home.ask("view", map[string]any{"id": "not-a-uuid", "message": 0, "view": 0}).AssertStatus(422)
	home.ask("open", map[string]any{"id": id}).AssertOK().AssertJSONPath("result.revision", 1).
		AssertJSONPath("result.messages.0.views", views.Expected)
	agent.Views([]*agents.View{agents.NewView("projects").Input("direction", "asc"), agents.NewView("summary").Input("text")})
	home.ask("view", reference).AssertNotFound()
	home.ask("open", map[string]any{"id": id}).AssertOK().AssertJSONPath("result.messages.0.views", []any{nil, nil})
	agent.Views(definitions)
	home.ask("view", reference).AssertOK()
	home.agent.Scope = "another scope"
	home.ask("view", reference).AssertNotFound()
	app.visit(app.as(2), "home").ask("view", reference).AssertNotFound()
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	app.visit(app.as(1), "home").ask("view", reference).AssertNotFound()
	app.fake.AssertPromptedCount(3)
}

func TestAgentRechecksTheOriginalPagesViewsBeforePublishingAnAnswer(t *testing.T) {
	agent := agents.NewAgent(projectAssistant).Views([]*agents.View{agents.NewView("projects"), agents.NewResult("summary").Input("text")})
	app := newAgentApp(t, func(projects *filament.Resource[project]) { projects.Agent(agent) })
	views := app.cases.Views
	text := strings.Repeat("é", 4000)
	app.fake.For("project-assistant", aitest.Text("Ready."),
		aitest.Call(views.Tool, map[string]any{"view": "summary", "inputs": map[string]string{"text": text}}).
			Call(views.Tool, map[string]any{"view": "projects", "inputs": map[string]string{}}))
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		agent.Views([]*agents.View{agents.NewView("projects")})

		return aitest.Text(views.Answer), nil
	})
	alice := app.as(1)
	page := app.visit(alice, "projects/1")
	id := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Ready?"})).Result.ID
	home := app.visit(alice, "home")
	home.ask("send", map[string]any{"id": id, "revision": 1, "source": home.agent.Source.Key, "question": views.Question}).
		AssertOK().AssertJSONMissingPath("result.messages.0.views").
		AssertJSONPath("result.messages.1.views", []any{nil, map[string]any{"name": "projects", "inputs": map[string]string{}, "result": false}})
	home.ask("view", map[string]any{"id": id, "message": 1, "view": 1}).AssertOK()
	agent.Views([]*agents.View{agents.NewResult("summary").Input("text")})
	home.ask("open", map[string]any{"id": id}).AssertOK().AssertJSONPath("result.messages.1.views.0.inputs.text", text).
		AssertJSONPath("result.messages.1.views.1", nil)
}

func TestAgentKeepsVerifiedAnswersWithoutPublishingAnIncompleteTurn(t *testing.T) {
	app := newAgentApp(t, nil)
	app.fake.For("project-assistant", aitest.Text("Atlas"), aitest.Text("Atlas is").WithFinishReason(ai.FinishLength))
	page := app.visit(app.as(1), "projects/1")
	id := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Project name?"})).Result.ID
	turn := map[string]any{"id": id, "revision": 1, "question": "Suggest a clearer name."}
	home := app.visit(app.as(1), "home")
	home.ask("send", turn).AssertStatus(409).AssertDontSee("Atlas is")
	if items := result(home.ask("list", map[string]any{})).Result.Items; len(items) != 1 {
		t.Fatalf("items %v, want the conversation", items)
	}
	opened := result(home.ask("open", map[string]any{"id": id})).Result
	if opened.Revision != 0 || len(opened.Messages) != 1 || opened.Messages[0].Answer != "Atlas" {
		t.Fatalf("opened %+v, want the verified answer at revision 0", opened)
	}
	home.ask("send", turn).AssertStatus(409)
	turn["revision"] = 0
	home.ask("send", turn).AssertStatus(422)
}

func TestAgentUsesTheBoundEditRecordWhenItsRouteKeyIsAnotherProjectsID(t *testing.T) {
	assistant := agents.NewAgent(projectAssistant).AuthorizeUsing(func(ctx *filament.Context, participant *panelUser) error {
		return auth.Allow(ctx.Request().Header.Get("X-Home") == "")
	})
	update := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
		request := ctx.Request()

		return auth.Allow(request.Header.Get("X-Gateway") == "verified" && request.URL.Query().Get("mode") == "manage")
	})
	projects := filament.NewResource[namedProject]().Slug("projects").Agent(assistant).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		Form(filament.NewSchema(forms.NewTextInput("status"))).Actions(update).
		Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord("/{record}/edit").AgentContext(agents.NewAgentContext().DefaultRecord([]string{"status"})),
		})
	client := newAgentClient(t, filament.NewPanel("admin").CanAccessPanel[panelUser](true).Pages(filament.NewPage("home")).Resources(projects))
	for _, record := range []namedProject{{ID: 1, Name: "2", Status: "Original"}, {ID: 2, Name: "other", Status: "Different"}} {
		if err := model.Create(client.Context(), &record); err != nil {
			t.Fatal(err)
		}
	}
	app := &agentApp{t: t, client: client, fake: aitest.New(client).PreventStrayPrompts()}
	const item = "1:original:record:status"
	app.fake.For("project-assistant", readItem(item), aitest.Text("Original"), readItem(item), aitest.Text("Still original"))
	alice := app.as(1).WithHeader("X-Gateway", "verified")
	const path = "projects/2/edit?mode=manage"
	edit := app.visit(alice, path)
	thread := result(edit.ask("send", map[string]any{
		"source": edit.agent.Source.Key, "question": "Which status?", "choices": edit.agent.Source.Defaults,
	}))
	app.assertReads("Which status?", []string{item}, map[string]any{item: "Original"})
	home := app.visit(alice.WithHeader("X-Home", "yes"), "home?mode=other")
	result(home.ask("open", map[string]any{"id": thread.Result.ID}))
	result(home.ask("send", map[string]any{
		"id": thread.Result.ID, "revision": 1, "question": "And now?", "choices": edit.agent.Source.Defaults,
	}))
	app.assertReads("And now?", []string{item}, map[string]any{item: "Original"})
	app.visit(app.as(1), "home").ask("open", map[string]any{"id": thread.Result.ID}).AssertNotFound()

	// Reassigning the same URL must not transfer the first project's conversation.
	for id, name := range map[int]string{1: "renamed", 2: "2"} {
		if _, err := db.Table("projects").WhereEq("id", id).Update(client.Context(), db.Values{"name": name}); err != nil {
			t.Fatal(err)
		}
	}
	app.visit(alice, path).ask("open", map[string]any{"id": thread.Result.ID}).AssertNotFound()
}

func TestAgentBindsSourcesAndDraftsToThePageQueryAndFormSubject(t *testing.T) {
	var offset int64
	subject := filament.NewSubject[project]().ResolveUsing(func(ctx *filament.Context) (*project, error) {
		id, err := strconv.ParseInt(ctx.Request().URL.Query().Get("id"), 10, 64)
		if err != nil {
			return nil, err
		}

		return &project{ID: id + offset}, nil
	})
	notes := filament.NewPage("notes").AgentContext(agents.NewAgentContext().Draft("edit", []string{"name"})).
		Content([]filament.Component{forms.NewForm("edit").Subject(subject).Schema([]filament.Component{forms.NewTextInput("name")}).
			SubmitUsing(func(*filament.Context, map[string]any) error { return nil })})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Agent(agents.NewAgent(generalAssistant)).
		Pages(filament.NewPage("home"), notes)
	client := newAgentClient(t, panel)
	app := &agentApp{t: t, client: client, fake: aitest.New(client).PreventStrayPrompts()}
	app.fake.For("general-assistant", aitest.Text("You entered Atlas UK."))
	alice := app.as(1)
	first, second := app.visit(alice, "notes?id=1"), app.visit(alice, "notes?id=2")
	if first.agent.Source.Key == second.agent.Source.Key || first.agent.Source.Choices[0].Key == second.agent.Source.Choices[0].Key {
		t.Fatal("two query records share an agent source or draft choice")
	}
	key := first.agent.Source.Choices[0].Key
	id := result(first.ask("send", map[string]any{
		"source": first.agent.Source.Key, "question": "What name have I entered?",
		"choices": []any{key}, "draft": map[string]any{key: "Atlas UK"},
	})).Result.ID
	// The first record's draft can't be retargeted from the second record's page.
	second.ask("send", map[string]any{
		"id": id, "revision": 1, "source": second.agent.Source.Key, "question": "Continue",
		"choices": []any{key}, "draft": map[string]any{key: "Orion"},
	}).AssertStatus(422)
	home := app.visit(alice, "home")
	result(home.ask("open", map[string]any{"id": id}))
	// The same route and query now resolve another record.
	offset = 1
	home.ask("open", map[string]any{"id": id}).AssertNotFound()
	if items := result(home.ask("list", map[string]any{})).Result.Items; len(items) != 0 {
		t.Fatalf("items %v, want none after the form subject changed", items)
	}
}

func TestAgentOffersDraftsOnlyForIdentifiedFormSubjectsAndListsFieldsWithThePageRecord(t *testing.T) {
	unsaved := func() *filament.Subject {
		return filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{}, nil })
	}
	subjectKey := "a"
	form := func(key string) *forms.Form {
		return forms.NewForm(key).Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("status")}).
			SubmitUsing(func(*filament.Context, map[string]any) error { return nil })
	}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Pages(map[string]*filament.Page{"edit": filament.NewResourcePage("/{record}/edit").
			AgentContext(agents.NewAgentContext().
				// The field list sees the page's record, not the form's own subject.
				Draft("edit", func(ctx *filament.Context) ([]string, error) {
					record, err := ctx.Subject[project]()
					if err != nil || record.ID == 1 {
						return []string{"name"}, err
					}

					return []string{"name", "status"}, nil
				}).
				Draft("unsaved", []string{"name"}).Draft("blank", []string{"name"}).Draft("keyed", []string{"name"}).Draft("both", []string{"name"})).
			Content(filament.NewSchema(
				form("edit"),
				form("unsaved").Subject(unsaved()),
				form("blank").Subject(unsaved()).SubjectKey(func(*filament.Context) (string, error) { return " ", nil }),
				form("keyed").Subject(unsaved()).SubjectKey("notes"),
				form("both").SubjectKey(func(*filament.Context) (string, error) { return subjectKey, nil }),
			))})
	})
	alice := app.as(1)
	first := app.visit(alice, "projects/1/edit")
	var labels, forms []string
	for _, choice := range first.agent.Source.Choices {
		labels, forms = append(labels, choice.Label), append(forms, choice.Component)
	}
	if !slices.Equal(forms, []string{"edit", "keyed", "both"}) || !slices.Equal(labels, []string{"Name", "Name", "Name"}) {
		t.Fatalf("draft choices %q in %q, want none for forms without a usable subject identity", labels, forms)
	}
	if fields := app.visit(alice, "projects/2/edit").fields(); !slices.Equal(fields, []string{"name", "status", "name", "name"}) {
		t.Fatalf("draft choices on the second record are %q", fields)
	}
	// The same record with another subject key is another draft.
	subjectKey = "b"
	second := app.visit(alice, "projects/1/edit")
	if first.agent.Source.Choices[2].Key == second.agent.Source.Choices[2].Key || first.agent.Source.Choices[1].Key != second.agent.Source.Choices[1].Key {
		t.Fatal("the draft choice ignores the subject key alongside the record identity")
	}
}

func TestAgentDeniesAnApplicationToolRevokedBetweenSelectionAndInvocation(t *testing.T) {
	revoked, ran := false, false
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Tools(func(*filament.Context) ([]ai.Tool, error) {
			if revoked {
				return []ai.Tool{}, nil
			}

			return []ai.Tool{ai.Function("projectSummary", "Read the selected project name.", func(context.Context, struct{}) (string, error) {
				ran = true

				return "Atlas", nil
			}).WithSchema(ai.NoInput)}, nil
		}))
	})
	steps := 0
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		steps++
		if steps == 1 {
			// Access changes after the turn starts but before the tool runs.
			revoked = true

			return aitest.Call("projectSummary", nil), nil
		}

		return aitest.Text("The project is Atlas."), nil
	})
	page := app.visit(app.as(1), "projects/1")
	page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Read the project.", "choices": []any{page.agent.Source.Choices[0].Key}}).
		AssertNotFound().AssertDontSee("The project is Atlas.")
	if ran {
		t.Fatal("the revoked tool ran")
	}
	app.assertToolUnavailable()
}

func (a *agentApp) assertToolUnavailable() {
	a.t.Helper()
	requests := a.fake.Requests()
	if len(requests) < 2 {
		a.t.Fatalf("got %d requests, want the tool result sent back", len(requests))
	}
	messages := requests[len(requests)-1].Request.Messages
	if results := messages[len(messages)-1].ToolResults(); len(results) != 1 || !results[0].IsError || !strings.Contains(string(results[0].Output), "tool unavailable") {
		a.t.Fatalf("got tool results %v, want an unavailable error", results)
	}
}

func TestAgentOffersResourceToolsUnderAccessAndRunsOnlyTheSelectedOnes(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Actions(actions.NewEditAction()).
			Agent(agents.NewAgent(projectAssistant).ResourceTools(agents.NewResourceTools().Resource("projects", "read", "list", "update")))
	})
	labels := func(visit agentVisit) map[string]string {
		choices := map[string]string{}
		for _, choice := range visit.agent.Source.Choices {
			if choice.Kind == "tool" {
				choices[choice.Label] = choice.Key
				if choice.Changes != (choice.Field == "projects_update") {
					t.Errorf("tool %s: got changes %v, want it only for the update tool", choice.Field, choice.Changes)
				}
			}
		}

		return choices
	}
	if got := slices.Sorted(maps.Keys(labels(app.visit(app.as(1).WithHeader("X-Locale", "ar"), "projects/1")))); !slices.Equal(got, []string{"تحديث project", "عرض قائمة projects", "قراءة project"}) {
		t.Fatalf("got Arabic tool labels %q", got)
	}
	page := app.visit(app.as(1), "projects/1")
	choices := labels(page)
	if got := slices.Sorted(maps.Keys(choices)); !slices.Equal(got, []string{"List projects", "Read project", "Update project"}) {
		t.Fatalf("got tool labels %q", got)
	}
	lastResult := func() map[string]any {
		requests := app.fake.Requests()
		messages := requests[len(requests)-1].Request.Messages
		results := messages[len(messages)-1].ToolResults()
		if len(results) != 1 || results[0].IsError {
			t.Fatalf("got tool results %v, want one result", results)
		}
		var document map[string]any
		if err := json.Unmarshal(results[0].Output, &document); err != nil {
			t.Fatal(err)
		}

		return document
	}

	app.fake.For("project-assistant", aitest.Call("projects_list", map[string]any{}), aitest.Text("Atlas and Orion"))
	result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "List the projects.", "choices": []any{choices["List projects"]}}))
	if names := toolNames(app.fake.Requests()[0]); !slices.Contains(names, "projects_list") || slices.Contains(names, "projects_read") || slices.Contains(names, "projects_update") {
		t.Fatalf("the model was offered %q, want only the selected resource tool", names)
	}
	assertJSONEqual(t, lastResult()["data"], []map[string]any{
		{"type": "projects", "id": "1", "attributes": map[string]any{"name": "Atlas"}},
		{"type": "projects", "id": "2", "attributes": map[string]any{"name": "Orion"}},
	})

	app.fake.For("project-assistant", aitest.Call("projects_update", map[string]any{"key": "1", "attributes": map[string]any{"name": "Atlas UK"}}), aitest.Text("Renamed"))
	renamed := result(page.ask("send", map[string]any{"source": page.agent.Source.Key, "question": "Rename Atlas.", "choices": []any{choices["Update project"]}}))
	if coverage := renamed.Result.Messages[0].Coverage; len(coverage) != 1 || coverage[0].Label != "Update project" || coverage[0].Ran == nil || !*coverage[0].Ran {
		t.Fatalf("got coverage %+v, want the update tool marked as run", coverage)
	}
	if outcome := factAt(lastResult(), "meta.outcome"); outcome != "success" {
		t.Fatalf("got outcome %v, want success", outcome)
	}
	app.client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Atlas UK"})
}
