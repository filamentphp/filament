package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

type linkedOrder struct {
	ID            int64
	Title         string
	CustomerID    *int64
	Customer      *choiceUser `model:"belongs_to"`
	RecipientName *string
	Recipient     *choiceUser `model:"belongs_to,foreign_key=recipient_name,owner_key=name"`
	BuyerID       *int64
	BuyerType     *string
	Buyer         any `model:"morph_to"`
	ProjectID     *int64
	Project       *tenantProject `model:"belongs_to"`
}

var linkedLayoutMigration = db.Migration{Name: "2026_12_29_000000_create_linked_orders", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "linked_orders", func(table *schema.Blueprint) {
		table.ID()
		table.String("title")
		table.ForeignID("customer_id").Nullable()
		table.String("recipient_name").Nullable()
		table.NullableMorphs("buyer")
		table.ForeignID("project_id").Nullable()
	})
}}

var errRejectedLink = errors.New("rejected link")

func (o *linkedOrder) Updating(_ context.Context, values db.Values) error {
	if o.Title == "Reject" && values["customer_id"] != nil {
		return errRejectedLink
	}

	return nil
}

func linkedPolicy[T any]() *filament.ModelPersistence[T] {
	return filament.NewModelPersistence[T]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
}

func orderForm(edit bool, section filament.Component) *forms.Form {
	form := forms.NewForm("form").Persistence(linkedPolicy[linkedOrder]()).Schema([]filament.Component{forms.NewTextInput("title"), section})
	if edit {
		form.ProtectAgainstConflicts(true).Subject(filament.NewSubject[linkedOrder]().ResolveUsing(func(ctx *filament.Context) (*linkedOrder, error) {
			order, err := model.Query[linkedOrder]().Sole(ctx)

			return &order, err
		}))
	}

	return form
}

func TestLinkedLayoutsSaveTheParentAndIndependentlyAuthorizedCustomerTogether(t *testing.T) {
	data, err := os.ReadFile("../../conformance/linked-layouts.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct {
		Case, Initial, Name, Stored string
		Linked, Denied, Omitted     bool
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	for _, test := range cases {
		t.Run(test.Case, func(t *testing.T) {
			policy := filament.NewModelPersistence[choiceUser]().AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
				if parent, err := ctx.ParentSubject[linkedOrder](); err != nil || parent == nil || parent.ID == 0 {
					t.Fatalf("got parent %v, %v, want a saved order", parent, err)
				}

				return auth.Allow(test.Case != "deny-"+string(operation))
			})
			section := schemas.NewSection("Customer").Relationship[linkedOrder, choiceUser]("Customer").RelationshipPersistence(policy).
				RelationshipCondition(filament.State("customer.name").IsFilled()).Hidden(test.Case == "hidden").Disabled(test.Case == "disabled").
				Schema([]filament.Component{forms.NewTextInput("name").Submitted(test.Case != "excluded").SubmittedWhenHidden(true).SubmittedWhenDisabled(true)})
			state := map[string]any{"title": "Changed"}
			if test.Omitted {
				section.RelationshipCondition(test.Initial == "")
			} else {
				state["customer.name"], state["customer_id"] = test.Name, 999
			}
			client := newPage(t, orderForm(test.Initial != "", section))
			ctx := client.Context()
			if test.Initial != "" {
				customer := choiceUser{Name: test.Initial}
				if err := model.Create(ctx, &customer); err != nil {
					t.Fatal(err)
				}
				if err := model.Create(ctx, &linkedOrder{Title: "Original", CustomerID: &customer.ID}); err != nil {
					t.Fatal(err)
				}
				if test.Case != "hidden" {
					client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"title": "Original", "customer.name": test.Initial})
				}
			}
			response := submitEdit(client, state)
			if test.Denied {
				response.AssertForbidden()
				if test.Initial == "" {
					client.AssertDatabaseCount("linked_orders", 0).AssertDatabaseCount("choice_users", 0)

					return
				}
				client.AssertDatabaseHas("linked_orders", db.Values{"title": "Original"})
			} else {
				assertSubmitted(t, response)
				client.AssertDatabaseHas("linked_orders", db.Values{"title": "Changed"})
			}
			order, err := model.Query[linkedOrder]().Sole(ctx)
			if err != nil || (order.CustomerID != nil) != test.Linked {
				t.Fatalf("got order %+v, %v, want linked: %t", order, err, test.Linked)
			}
			if test.Stored == "" {
				client.AssertDatabaseCount("choice_users", 0)
			} else {
				customer, err := model.Query[choiceUser]().Sole(ctx)
				if err != nil || customer.Name != test.Stored || test.Linked && *order.CustomerID != customer.ID {
					t.Fatalf("got customer %+v, %v, want %s", customer, err, test.Stored)
				}
			}
		})
	}
}

func TestLinkedLayoutsKeepTheSameRecipientWhenEditingItsOwnerKey(t *testing.T) {
	section := schemas.NewSection("Recipient").Relationship[linkedOrder, choiceUser]("Recipient").RelationshipPersistence(linkedPolicy[choiceUser]()).
		Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, orderForm(true, section))
	ctx := client.Context()
	recipient := choiceUser{Name: "Ada"}
	if err := model.Create(ctx, &recipient); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &linkedOrder{Title: "Order", RecipientName: &recipient.Name}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Changed", "recipient.name": "Grace"}))
	client.AssertDatabaseHas("linked_orders", db.Values{"recipient_name": "Grace"}).AssertDatabaseHas("choice_users", db.Values{"id": recipient.ID, "name": "Grace"})
}

func TestLinkedLayoutsOnlyChooseAMorphForCreationAndClearBothColumnsOnUnlink(t *testing.T) {
	choices := 0
	companies := linkedPolicy[choiceTag]().MutateDataBeforeFillUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		data["name"] = strings.ToUpper(data["name"].(string))

		return data, nil
	})
	section := schemas.NewFieldset("Buyer").RelationshipPersistence(linkedPolicy[choiceUser](), companies).
		Relationship[linkedOrder, any]("Buyer").RelationshipCondition(filament.State("buyer.name").IsFilled()).
		RelationshipRelatedModel(model.MorphName[choiceUser]()).RelationshipRelatedModel(func(ctx *filament.Context) (string, error) {
		choices++
		if ctx.String("title") == "Company" {
			return model.MorphName[choiceTag](), nil
		}

		return model.MorphName[choiceUser](), nil
	}).Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, orderForm(true, section))
	if err := model.Create(client.Context(), &linkedOrder{Title: "Order"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Company", "buyer.name": "Acme", "buyer_type": "choice_user"}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"title": "Company", "buyer.name": "ACME"})
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Other", "buyer.name": "Acme Ltd"}))
	client.AssertDatabaseHas("linked_orders", db.Values{"buyer_type": model.MorphName[choiceTag]()})
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Other", "buyer.name": ""}))
	client.AssertDatabaseHas("linked_orders", db.Values{"buyer_id": nil, "buyer_type": nil}).
		AssertDatabaseHas("choice_tags", db.Values{"name": "Acme Ltd"}).AssertDatabaseCount("choice_users", 0)
	if choices != 1 {
		t.Fatalf("got %d choices, want 1", choices)
	}
}

func TestLinkedLayoutsCreateNestedRelationshipsUnderAMissingMorph(t *testing.T) {
	author := schemas.NewSection("Author").Relationship[choicePost, choiceUser]("Author").RelationshipPersistence(linkedPolicy[choiceUser]()).
		Schema([]filament.Component{forms.NewTextInput("name")})
	section := schemas.NewSection("Buyer").Key("buyer").Relationship[linkedOrder, any]("Buyer").RelationshipPersistence(linkedPolicy[choicePost]()).
		RelationshipRelatedModel(func(*filament.Context) (string, error) { return model.MorphName[choicePost](), nil }).
		Schema([]filament.Component{forms.NewTextInput("title"), author})
	client := newPage(t, orderForm(true, section))
	if err := model.Create(client.Context(), &linkedOrder{Title: "Order"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"title": "Order", "buyer.title": "Post", "buyer.author.name": "Ada"}
	assertSubmitted(t, submitEdit(client, state))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state)
	state["buyer.author.name"] = "Grace"
	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseCount("choice_posts", 1).AssertDatabaseCount("choice_users", 1).AssertDatabaseHas("choice_users", db.Values{"name": "Grace"})
}

func TestLinkedLayoutsWithoutAMorphChoiceAreUpdateOnly(t *testing.T) {
	section := schemas.NewSection("Buyer").Relationship[linkedOrder, any]("Buyer").RelationshipPersistence(linkedPolicy[choiceUser]()).
		RelationshipRelatedModel(model.MorphName[choiceUser]()).WithoutRelationshipRelatedModel().Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, orderForm(false, section))
	assertSubmitted(t, submit(client, map[string]any{"title": "Order", "buyer.name": "Ada"}))
	client.AssertDatabaseHas("linked_orders", db.Values{"buyer_id": nil, "buyer_type": nil}).AssertDatabaseCount("choice_users", 0)
}

func TestLinkedLayoutsRequireExplicitAuthorization(t *testing.T) {
	section := schemas.NewSection("Customer").Relationship[linkedOrder, choiceUser]("Customer")
	panel := filament.NewPanel("admin").Pages(filament.NewPage("order").Content([]filament.Component{orderForm(false, section)}))
	if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "explicit authorization") {
		t.Fatalf("got %v, want a missing authorization error", err)
	}
}

func TestLinkedLayoutsCheckReadAccessBeforeFillingOrUnlinking(t *testing.T) {
	policy := filament.NewModelPersistence[choiceUser]().AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
		return auth.Allow(operation != filament.PersistenceOperationRead)
	})
	section := schemas.NewSection("Customer").Relationship[linkedOrder, choiceUser]("Customer").RelationshipPersistence(policy).
		RelationshipCondition(false).Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, orderForm(true, section).ProtectAgainstConflicts(false))
	customer := choiceUser{Name: "Ada"}
	if err := model.Create(client.Context(), &customer); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &linkedOrder{Title: "Order", CustomerID: &customer.ID}); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertForbidden()
	submit(client, map[string]any{"title": "Changed", "customer.name": ""}).AssertForbidden()
	client.AssertDatabaseHas("linked_orders", db.Values{"title": "Order", "customer_id": customer.ID})
}

func TestLinkedLayoutsRunInsideCreateAndEditActionsAndRollBackRejectedLinks(t *testing.T) {
	section := schemas.NewSection("Customer").Relationship[linkedOrder, choiceUser]("Customer").RelationshipPersistence(linkedPolicy[choiceUser]()).Schema([]filament.Component{forms.NewTextInput("name")})
	create := actions.NewCreateAction().Using(func(ctx *filament.Context, order *linkedOrder) error {
		if order.CustomerID != nil {
			t.Fatal("order was linked before insert")
		}

		return model.Create(ctx, order)
	})
	edit := actions.NewEditAction()
	orders := filament.NewResource[linkedOrder]().Form(filament.NewSchema(forms.NewTextInput("title"), section)).Actions(create, edit)
	client := newClient(t).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if _, err := create.RunCreate(ctx, orders, map[string]any{"title": "Reject", "customer.name": "Ada"}); !errors.Is(err, errRejectedLink) {
		t.Fatalf("got %v, want link rejection", err)
	}
	client.AssertDatabaseCount("linked_orders", 0).AssertDatabaseCount("choice_users", 0)
	order, err := create.RunCreate(ctx, orders, map[string]any{"title": "Order", "customer.name": "Ada"})
	if err != nil || order.CustomerID == nil {
		t.Fatalf("got %+v, %v, want a linked order", order, err)
	}
	if _, err := edit.RunEdit(ctx, orders, order.ID, map[string]any{"title": "Edited", "customer.name": "Grace"}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("choice_users", db.Values{"id": *order.CustomerID, "name": "Grace"})
}

func TestLinkedLayoutsRollBackWhenTheDatabaseIgnoresTheAssociation(t *testing.T) {
	section := schemas.NewSection("Customer").Relationship[linkedOrder, choiceUser]("Customer").RelationshipPersistence(linkedPolicy[choiceUser]()).Schema([]filament.Component{forms.NewTextInput("name")})
	create := actions.NewCreateAction()
	orders := filament.NewResource[linkedOrder]().Form(filament.NewSchema(forms.NewTextInput("title"), section)).Actions(create)
	client := newClient(t).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if db.From(ctx).Dialect() != db.SQLite {
		t.Skip("SQLite trigger")
	}
	if _, err := db.Exec(ctx, `CREATE TRIGGER ignore_customer BEFORE UPDATE OF customer_id ON linked_orders BEGIN SELECT RAISE(IGNORE); END`); err != nil {
		t.Fatal(err)
	}
	if _, err := create.RunCreate(ctx, orders, map[string]any{"title": "Order", "customer.name": "Ada"}); err == nil {
		t.Fatal("saved an order without its customer")
	}
	client.AssertDatabaseCount("linked_orders", 0).AssertDatabaseCount("choice_users", 0)
}

func TestLinkedLayoutsRejectAStaleEditWhenOnlyTheMorphTypeChanges(t *testing.T) {
	section := schemas.NewSection("Buyer").Relationship[linkedOrder, any]("Buyer").RelationshipPersistence(linkedPolicy[choiceUser](), linkedPolicy[choiceTag]()).
		RelationshipRelatedModel(model.MorphName[choiceUser]()).Schema([]filament.Component{forms.NewTextInput("name")})
	client := newPage(t, orderForm(true, section))
	ctx := client.Context()
	if err := model.Create(ctx, &linkedOrder{Title: "Order"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Order", "buyer.name": "Ada"}))
	order, err := model.Query[linkedOrder]().Sole(ctx)
	if err != nil || order.BuyerID == nil || order.BuyerType == nil || *order.BuyerType != model.MorphName[choiceUser]() {
		t.Fatalf("got order %+v, %v, want a linked user", order, err)
	}
	if err := model.Create(ctx, &choiceTag{ID: *order.BuyerID, Name: "Ada"}); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(ctx, &order, db.Values{"buyer_type": model.MorphName[choiceTag]()}); err != nil {
		t.Fatal(err)
	}
	request := call("form", "submit", nil, map[string]any{"title": "Changed", "buyer.name": "Grace"})
	request["editBaseline"] = baseline
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("linked_orders", db.Values{"title": "Order", "buyer_type": model.MorphName[choiceTag]()}).AssertDatabaseMissing("choice_tags", db.Values{"name": "Grace"})
}

func TestLinkedLayoutsDoNotReplaceAnInaccessibleTenantRecord(t *testing.T) {
	section := schemas.NewSection("Project").Relationship[linkedOrder, tenantProject]("Project").RelationshipPersistence(linkedPolicy[tenantProject]()).Schema([]filament.Component{forms.NewTextInput("name")})
	page := filament.NewPage("orders").Content([]filament.Component{orderForm(true, section)})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	ctx := client.Context()
	if err := db.Table("tenant_projects").Insert(ctx, cases.Projects...); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &linkedOrder{Title: "Order", ProjectID: new(int64(11))}); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct{ path, submitted, stored string }{{"/app/1/orders", "North", "North"}, {"/app/2/orders", "South", "North"}, {"/shared/2/orders", "Shared", "Shared"}} {
		opened := client.Get(test.path).AssertOK()
		if test.path == "/app/2/orders" {
			opened.AssertProp("page.schema.0.props.state", map[string]any{"title": "Order", "project.name": ""})
		}
		request := call("form", "submit", nil, map[string]any{"title": "Order", "project.name": test.submitted})
		request["editBaseline"] = opened.Prop[string]("page.schema.0.props.editBaseline")
		assertSubmitted(t, client.PostJSON(opened.Prop[string]("page.methodsUrl"), request))
		client.AssertDatabaseCount("tenant_projects", len(cases.Projects)).AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "name": test.stored}).AssertDatabaseHas("linked_orders", db.Values{"project_id": 11})
	}
}
