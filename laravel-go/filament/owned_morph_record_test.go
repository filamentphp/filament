package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"slices"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

type ownedOrder struct {
	ID       int64
	Title    string
	Address  *ownedAddress  `model:"morph_one,name=addressable"`
	Contacts []ownedContact `model:"morph_many,name=contactable"`
	Tags     []ownedAddress `model:"morph_to_many,name=taggable"`
}

type ownedSupplier struct {
	ID   int64
	Name string
}

type ownedAddress struct {
	ID              int64
	AddressableType string
	AddressableID   int64
	Addressable     any `model:"morph_to"`
	Street          string
}

type ownedContact struct {
	ID              int64
	ContactableType string
	ContactableID   int64
	Contactable     any `model:"morph_to"`
	Name            string
	Position        int64
}

func (ownedOrder) MorphName() string    { return "order" }
func (ownedSupplier) MorphName() string { return "supplier" }

var ownedMorphRecordMigration = db.Migration{Name: "2026_12_31_000000_create_owned_morph_records", Run: func(ctx context.Context) error {
	for _, table := range []string{"owned_orders", "owned_suppliers"} {
		if err := schema.Create(ctx, table, func(columns *schema.Blueprint) {
			columns.ID()
			columns.String("title").Nullable()
			columns.String("name").Nullable()
		}); err != nil {
			return err
		}
	}
	if err := schema.Create(ctx, "owned_addresses", func(columns *schema.Blueprint) {
		columns.ID()
		columns.Morphs("addressable")
		columns.String("street")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "owned_contacts", func(columns *schema.Blueprint) {
		columns.ID()
		columns.Morphs("contactable")
		columns.String("name")
		columns.Integer("position").Default(0)
	})
}}

func ownedOrderForm(edit bool, components ...filament.Component) *forms.Form {
	form := forms.NewForm("form").Persistence(linkedPolicy[ownedOrder]()).
		Schema(append([]filament.Component{forms.NewTextInput("title")}, components...))
	if edit {
		form.ProtectAgainstConflicts(true).Subject(filament.NewSubject[ownedOrder]().ResolveUsing(func(ctx *filament.Context) (*ownedOrder, error) {
			order, err := model.Query[ownedOrder]().Sole(ctx)

			return &order, err
		}))
	}

	return form
}

func TestOwnedMorphRecordsSaveThroughMorphOneAndMorphManyRelationships(t *testing.T) {
	data, err := os.ReadFile("../../conformance/owned-morph-records.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct {
		Case    string
		Order   *bool
		Initial struct {
			Address  *string
			Contacts []string
		}
		Submit struct {
			Address     *string
			ForgeParent bool
			Contacts    *[]struct {
				Record *int
				Name   string
			}
		}
		Status        int
		Address       json.RawMessage
		AddressRecord int
		Contacts      *[]string
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	for _, test := range cases {
		t.Run(test.Case, func(t *testing.T) {
			authorize := func(_ *filament.Context, operation filament.PersistenceOperation) error {
				return auth.Allow(test.Case != "deny-"+string(operation))
			}
			fields := []filament.Component{forms.NewTextInput("street")}
			contactFields := []filament.Component{forms.NewTextInput("name")}
			if test.Submit.ForgeParent {
				fields = append(fields, forms.NewTextInput("addressable_type"))
				contactFields = append(contactFields, forms.NewTextInput("contactable_type"))
			}
			address := schemas.NewSection("Address").Relationship[ownedOrder, ownedAddress]("Address").
				RelationshipPersistence(filament.NewModelPersistence[ownedAddress]().AuthorizeUsing(authorize)).
				RelationshipCondition(filament.State("address.street").IsFilled()).
				Schema(fields)
			contacts := forms.NewRepeater("contacts").Relationship[ownedOrder, ownedContact]("Contacts").
				RelationshipPersistence(filament.NewModelPersistence[ownedContact]().AuthorizeUsing(authorize)).
				OrderColumn("position").
				Schema(contactFields)
			exists := test.Order == nil || *test.Order
			client := newPage(t, ownedOrderForm(exists, address, contacts))
			ctx := client.Context()

			// Supplier 1 shares its key with order 1, so only the type column tells their rows apart.
			if err := model.Create(ctx, &ownedSupplier{ID: 1, Name: "Acme"}); err != nil {
				t.Fatal(err)
			}
			supplierAddress := ownedAddress{AddressableType: "supplier", AddressableID: 1, Street: "Supplier Street"}
			supplierContact := ownedContact{ContactableType: "supplier", ContactableID: 1, Name: "Sam", Position: 1}
			if err := model.Create(ctx, &supplierAddress); err != nil {
				t.Fatal(err)
			}
			if err := model.Create(ctx, &supplierContact); err != nil {
				t.Fatal(err)
			}
			// The fixture numbers records from 1 in each table, starting with the supplier's.
			addresses, contactRecords := []int64{0, supplierAddress.ID}, []int64{0, supplierContact.ID}
			order := ownedOrder{ID: 1, Title: "Original"}
			if exists {
				if err := model.Create(ctx, &order); err != nil {
					t.Fatal(err)
				}
			}
			if test.Initial.Address != nil {
				initial := ownedAddress{Street: *test.Initial.Address}
				if err := model.CreateRelated(ctx, &order, &initial, "address"); err != nil {
					t.Fatal(err)
				}
				addresses = append(addresses, initial.ID)
			}
			for index, name := range test.Initial.Contacts {
				initial := ownedContact{Name: name, Position: int64(index + 1)}
				if err := model.CreateRelated(ctx, &order, &initial, "contacts"); err != nil {
					t.Fatal(err)
				}
				contactRecords = append(contactRecords, initial.ID)
			}
			if test.Initial.Address != nil {
				if loaded := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")["address.street"]; loaded != *test.Initial.Address {
					t.Fatalf("got street %v, want %s", loaded, *test.Initial.Address)
				}
			}

			state := map[string]any{"title": "Changed"}
			if test.Submit.Address != nil {
				state["address.street"] = *test.Submit.Address
				if test.Submit.ForgeParent {
					state["address.addressable_type"] = "supplier"
				}
			}
			if test.Submit.Contacts != nil {
				keys := []string{}
				for index, contact := range *test.Submit.Contacts {
					key := fmt.Sprint(index)
					keys = append(keys, key)
					if contact.Record != nil {
						state["contacts."+key+"._record"] = contactRecords[*contact.Record]
					}
					state["contacts."+key+".name"] = contact.Name
					if test.Submit.ForgeParent {
						state["contacts."+key+".contactable_type"] = "supplier"
					}
				}
				state["contacts"] = keys
			}
			response := submitEdit(client, state)
			if test.Status != 0 {
				response.AssertStatus(test.Status)
			} else {
				assertSubmitted(t, response)
			}

			orders, err := model.Query[ownedOrder]().Get(ctx)
			if err != nil {
				t.Fatal(err)
			}
			switch {
			case test.Status != 0 && !exists:
				if len(orders) != 0 {
					t.Fatalf("got orders %+v, want none", orders)
				}

				return
			case len(orders) != 1:
				t.Fatalf("got orders %+v, want one", orders)
			case test.Status != 0 && orders[0].Title != "Original", test.Status == 0 && orders[0].Title != "Changed":
				t.Fatalf("got title %q for status %d", orders[0].Title, test.Status)
			}
			order = orders[0]
			storedAddresses, err := model.Query[ownedAddress]().Get(ctx)
			if err != nil {
				t.Fatal(err)
			}
			storedContacts, err := model.Query[ownedContact]().Get(ctx)
			if err != nil {
				t.Fatal(err)
			}
			if !slices.Contains(storedAddresses, supplierAddress) || !slices.Contains(storedContacts, supplierContact) {
				t.Errorf("got addresses %+v and contacts %+v, want the supplier's unchanged", storedAddresses, storedContacts)
			}
			for _, stored := range storedAddresses {
				if stored != supplierAddress && (stored.AddressableType != "order" || stored.AddressableID != order.ID) {
					t.Errorf("got address %+v, want one of order %d", stored, order.ID)
				}
			}
			for _, stored := range storedContacts {
				if stored != supplierContact && (stored.ContactableType != "order" || stored.ContactableID != order.ID) {
					t.Errorf("got contact %+v, want one of order %d", stored, order.ID)
				}
			}

			if len(test.Address) != 0 {
				var want *string
				if err := json.Unmarshal(test.Address, &want); err != nil {
					t.Fatal(err)
				}
				stored, err := model.Related[ownedAddress](&order, "address").Get(ctx)
				if err != nil {
					t.Fatal(err)
				}
				var got *string
				if len(stored) > 1 {
					t.Fatalf("got addresses %+v, want at most one", stored)
				} else if len(stored) == 1 {
					got = &stored[0].Street
				}
				if diff := gocmp.Diff(want, got); diff != "" {
					t.Errorf("address (-want +got):\n%s", diff)
				}
				if test.AddressRecord != 0 && (len(stored) != 1 || stored[0].ID != addresses[test.AddressRecord]) {
					t.Errorf("got addresses %+v, want record %d", stored, addresses[test.AddressRecord])
				}
			}
			if test.Contacts != nil {
				stored, err := model.Related[ownedContact](&order, "contacts").OrderBy("position").Get(ctx)
				if err != nil {
					t.Fatal(err)
				}
				got := []string{}
				for _, contact := range stored {
					got = append(got, contact.Name)
				}
				if diff := gocmp.Diff(*test.Contacts, got); diff != "" {
					t.Errorf("contacts (-want +got):\n%s", diff)
				}
			}
		})
	}
}

func TestOwnedMorphRecordsReportARelationshipTheComponentCannotSave(t *testing.T) {
	for name, component := range map[string]filament.Component{
		"morph_many on a section": schemas.NewSection("Contacts").Relationship[ownedOrder, ownedContact]("Contacts").
			Schema([]filament.Component{forms.NewTextInput("name")}),
		"morph_one on a repeater": forms.NewRepeater("address").Relationship[ownedOrder, ownedAddress]("Address").
			Schema([]filament.Component{forms.NewTextInput("street")}),
		"morph_to_many": forms.NewRepeater("tags").Relationship[ownedOrder, ownedAddress]("Tags").
			Schema([]filament.Component{forms.NewTextInput("street")}),
	} {
		t.Run(name, func(t *testing.T) {
			client := newPage(t, ownedOrderForm(true, component))
			if err := model.Create(client.Context(), &ownedOrder{Title: "Original"}); err != nil {
				t.Fatal(err)
			}
			response := client.Get(editPage).AssertServerError()
			want := "a collection requires has_many or morph_many, and a layout requires has_one, morph_one, belongs_to or morph_to"
			if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), want) {
				t.Fatalf("got reports %v, want one containing %q", response.Reported, want)
			}
		})
	}
}
