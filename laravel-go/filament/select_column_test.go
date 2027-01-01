package filament_test

import (
	"context"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

type deskAgent struct {
	ID     int64
	Name   string
	Team   string
	Active bool
}

type deskTicket struct {
	ID         int64
	Subject    string
	Status     string
	Team       string
	Agent      string
	AssigneeID *int64
	Assignee   *deskAgent `model:"belongs_to"`
	Locked     bool
}

var selectColumnMigration = db.Migration{Name: "2027_01_01_000000_create_select_column_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "desk_agents", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("team")
		table.Boolean("active")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "desk_tickets", func(table *schema.Blueprint) {
		table.ID()
		table.String("subject")
		table.String("status")
		table.String("team")
		table.String("agent")
		table.Integer("assignee_id").Nullable()
		table.Boolean("locked")
	})
}}

type deskTicketAttribute string

const (
	deskTicketStatus deskTicketAttribute = "status"
	deskTicketTeam   deskTicketAttribute = "team"
	deskTicketAgent  deskTicketAttribute = "agent"
)

func (attribute deskTicketAttribute) Attribute() *filament.Attribute {
	switch attribute {
	case deskTicketStatus:
		return filament.NewAttribute(string(attribute)).Label("Ticket status").
			Options([][2]string{{"open", "Open"}, {"pending", "Pending"}, {"closed", "Closed"}}).
			AuthorizeUpdate(func(ctx *filament.Context) error {
				ticket, err := ctx.Subject[deskTicket]()
				if err != nil {
					return err
				}

				return auth.Allow(ticket == nil || !ticket.Locked)
			})
	case deskTicketAgent:
		return filament.NewAttribute(string(attribute)).DependsOn(deskTicketTeam).
			Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
				agents, err := model.Query[deskAgent]().WhereEq("team", ctx.Get("team")).OrderBy("id").Get(ctx)
				options := make([]forms.SelectOption, len(agents))
				for index, agent := range agents {
					options[index] = forms.NewSelectOption(strconv.FormatInt(agent.ID, 10), agent.Name)
				}

				return options, err
			})
	}

	return filament.NewAttribute(string(attribute))
}

// newTicketDesk returns a client for a page listing tickets 7 and 8 with
// the subject and these columns.
func newTicketDesk(t *testing.T, columns ...filament.ColumnLayout) *laraveltest.Client {
	t.Helper()

	return newListenedTicketDesk(t, func(context.Context, db.ExecutedQuery) {}, columns...)
}

// newListenedTicketDesk works like newTicketDesk, reporting each query to
// listener.
func newListenedTicketDesk(t *testing.T, listener db.Listener, columns ...filament.ColumnLayout) *laraveltest.Client {
	t.Helper()
	table := tables.NewTable().Key("tickets").Query[deskTicket](model.Query[deskTicket]()).
		Columns(append([]filament.ColumnLayout{tables.NewTextColumn("subject")}, columns...)...)
	client := newAppWithQueryListener(t, false, listener, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{table})))
	if err := db.Table("desk_agents").Insert(client.Context(),
		db.Values{"id": 1, "name": "Ada", "team": "billing", "active": true},
		db.Values{"id": 2, "name": "Grace", "team": "billing", "active": false},
		db.Values{"id": 3, "name": "Linus", "team": "support", "active": true},
	); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("desk_tickets").Insert(client.Context(),
		db.Values{"id": 7, "subject": "Refund", "status": "open", "team": "billing", "agent": "1", "assignee_id": 1, "locked": false},
		db.Values{"id": 8, "subject": "Login", "status": "pending", "team": "support", "agent": "3", "assignee_id": nil, "locked": false},
	); err != nil {
		t.Fatal(err)
	}

	return client
}

var readTickets = call("tickets", "getRecords", nil, nil)

func editTicket(column string, input any) map[string]any {
	return call("tickets", "updateTableColumnState", map[string]any{"key": "7", "column": column, "input": input}, nil)
}

func TestSelectColumnsSaveOnlyAPermittedOption(t *testing.T) {
	client := newTicketDesk(t, tables.NewSelectColumn("status").
		Options([][2]string{{"open", "Open"}, {"pending", "Pending"}, {"closed", "Closed"}}).
		DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "closed", nil }))

	client.PostJSON(methodsURL, readTickets).AssertOK().
		AssertJSONPath("result.records.0.cells.1.type", "select-column").
		AssertJSONPath("result.records.0.cells.1.props.state", "open").
		AssertJSONPath("result.records.0.cells.1.props.options.2", map[string]any{"value": "closed", "label": "Closed", "disabled": true}).
		AssertJSONPath("result.records.0.cells.1.props.placeholder", "Select an option")

	client.PostJSON(methodsURL, editTicket("status", "archived")).AssertUnprocessable()
	client.PostJSON(methodsURL, editTicket("status", "closed")).AssertUnprocessable()
	client.AssertDatabaseHas("desk_tickets", db.Values{"id": 7, "status": "open"})

	client.PostJSON(methodsURL, editTicket("status", "pending")).AssertOK().
		AssertJSONPath("result.record.cells.1.props.state", "pending")
	client.AssertDatabaseHas("desk_tickets", db.Values{"id": 7, "status": "pending"})
}

func TestSelectColumnsLoadOptionsOnceForTheColumn(t *testing.T) {
	calls := 0
	searches := []string{}
	labels := [][]string{}
	agents := func(ctx *filament.Context, search *string, values []string) ([]forms.SelectOption, error) {
		query := model.Query[deskAgent]().OrderBy("id")
		if search != nil {
			query = query.WhereLike("name", *search+"%", false)
		}
		if values != nil {
			query = query.WhereIn("id", values)
		}
		agents, err := query.Get(ctx)
		options := make([]forms.SelectOption, len(agents))
		for index, agent := range agents {
			options[index] = forms.NewSelectOption(strconv.FormatInt(agent.ID, 10), agent.Name)
		}

		return options, err
	}
	client := newTicketDesk(t,
		tables.NewSelectColumn("status").Options(func(*filament.Context) ([]forms.SelectOption, error) {
			calls++

			return []forms.SelectOption{forms.NewSelectOption("open", "Open"), forms.NewSelectOption("pending", "Pending")}, nil
		}),
		tables.NewSelectColumn("agent").SearchableOptions(true).
			Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					searches = append(searches, "<none>")
				} else {
					searches = append(searches, *search)
				}

				return agents(ctx, search, nil)
			}).
			GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
				labels = append(labels, values)

				return agents(ctx, nil, values)
			}),
	)

	client.PostJSON(methodsURL, readTickets).AssertOK().
		AssertJSONPath("result.records.1.cells.1.props.options.1.value", "pending").
		AssertJSONPath("result.records.1.cells.2.props.options.2.label", "Linus").
		AssertJSONPath("result.records.0.cells.2.props.optionLabels", map[string]any{"1": "Ada"}).
		AssertJSONPath("result.records.1.cells.2.props.optionLabels", map[string]any{"3": "Linus"})
	if calls != 1 || !slices.Equal(searches, []string{"<none>"}) {
		t.Fatalf("got %d option loads and searches %q, want 1 and one starting list", calls, searches)
	}
	// Every row's chosen label comes from one lookup.
	if len(labels) != 1 || !slices.Equal(labels[0], []string{"1", "3"}) {
		t.Fatalf("got label lookups %q, want one for both rows", labels)
	}

	client.PostJSON(methodsURL, call("tickets", "searchTableColumnOptions", map[string]any{
		"key": "7", "column": "agent", "arguments": map[string]any{"search": "Li"},
	}, nil)).AssertOK().AssertJSONPath("result.0.label", "Linus")
	if !slices.Equal(searches, []string{"<none>", "Li"}) {
		t.Fatalf("got searches %q, want the starting list and Li", searches)
	}
}

func TestSelectColumnsSearchAndSaveRelationshipOptionsFromACell(t *testing.T) {
	queries := 0
	client := newListenedTicketDesk(t, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "desk_agents") {
			queries++
		}
	}, tables.NewSelectColumn("assignee_id").
		OptionsRelationship[deskTicket, deskAgent]("Assignee", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *deskAgent) error { return auth.Allow(record.Active) }).
		SearchableOptions(true))
	if _, err := db.Table("desk_tickets").WhereEq("id", 8).Update(client.Context(), db.Values{"assignee_id": 3}); err != nil {
		t.Fatal(err)
	}
	queries = 0

	client.PostJSON(methodsURL, readTickets).AssertOK().
		AssertJSONPath("result.records.0.cells.1.props.optionLabels", map[string]any{"1": "Ada"}).
		AssertJSONPath("result.records.1.cells.1.props.optionLabels", map[string]any{"3": "Linus"}).
		AssertJSONPath("result.records.0.cells.1.props.searchesServer", true)
	if queries != 1 {
		t.Fatalf("got %d related queries, want both rows labelled by one", queries)
	}

	client.PostJSON(methodsURL, call("tickets", "searchTableColumnOptions", map[string]any{
		"key": "7", "column": "assignee_id", "arguments": map[string]any{"search": "a", "page": 1},
	}, nil)).AssertOK().AssertJSONCount("result.options", 1).AssertJSONPath("result.options.0.label", "Ada")

	client.PostJSON(methodsURL, editTicket("assignee_id", "2")).AssertUnprocessable()
	client.PostJSON(methodsURL, editTicket("assignee_id", "3")).AssertOK()
	client.AssertDatabaseHas("desk_tickets", db.Values{"id": 7, "assignee_id": 3})
}

func TestSelectColumnsTakeOptionsDependenciesAndUpdateAccessFromAnAttribute(t *testing.T) {
	client := newTicketDesk(t,
		tables.NewSelectColumnFromAttribute(deskTicketStatus),
		tables.NewSelectColumnFromAttribute(deskTicketAgent),
	)

	client.PostJSON(methodsURL, readTickets).AssertOK().
		AssertJSONPath("result.columns.1.label", "Ticket status").
		AssertJSONCount("result.records.0.cells.2.props.options", 2).
		AssertJSONPath("result.records.0.cells.2.props.options.0.label", "Ada").
		AssertJSONPath("result.records.0.cells.2.props.options.1.label", "Grace").
		AssertJSONCount("result.records.1.cells.2.props.options", 1).
		AssertJSONPath("result.records.1.cells.2.props.options.0.label", "Linus")

	client.PostJSON(methodsURL, editTicket("agent", "3")).AssertUnprocessable()
	client.PostJSON(methodsURL, editTicket("agent", "2")).AssertOK()
	client.AssertDatabaseHas("desk_tickets", db.Values{"id": 7, "agent": "2"})

	if _, err := db.Table("desk_tickets").WhereIn("id", []any{7, 8}).Update(client.Context(), db.Values{"locked": true}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, readTickets).AssertOK().AssertJSONPath("result.records.0.cells.1.props.disabled", true)
	client.PostJSON(methodsURL, editTicket("status", "closed")).AssertForbidden()
	client.AssertDatabaseHas("desk_tickets", db.Values{"id": 7, "status": "open"})
}
