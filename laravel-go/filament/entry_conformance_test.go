package filament_test

import (
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func repeatableEntriesConformancePage() *filament.Page {
	return filament.NewPage("repeatable-entries").Content(filament.NewSchema([]filament.Component{
		infolists.NewRepeatableEntry("account.teams").Grid(2).Columns(2).Schema([]filament.Component{
			infolists.NewTextEntry("name"),
			infolists.NewRepeatableEntry("members").Contained(false).Placeholder("Nobody").Schema([]filament.Component{
				infolists.NewTextEntry("name"),
			}),
		}),
		forms.NewForm("edit").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"teams": []map[string]any{{"name": "Marketing"}}}, nil
		}).Schema(filament.NewSchema([]filament.Component{
			forms.NewRepeater("teams").Label(filament.When(filament.State("teams").IsFilled(), "Teams", "Groups")).
				PartiallyRenderAfterStateUpdated(true).Table([]schemas.TableColumn{schemas.NewTableColumn("Team").MarkAsRequired(true)}).
				Schema([]filament.Component{forms.NewTextInput("name").Required(true)}),
			infolists.NewRepeatableEntry("teams").Table([]schemas.TableColumn{schemas.NewTableColumn("Team")}).
				Placeholder("Empty").Schema([]filament.Component{infolists.NewTextEntry("name")}),
		}).FromState(true)),
		forms.NewForm("conditional").Schema(filament.NewSchema([]filament.Component{
			forms.NewRepeater("teams").Schema([]filament.Component{forms.NewTextInput("name")}),
			schemas.NewSection("Directory").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				items, _ := ctx.Get("teams").(filament.Items)
				if len(items) == 0 {
					return []filament.Component{schemas.NewText("Empty")}, nil
				}

				return []filament.Component{infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("name")})}, nil
			}),
		}).FromState(true)),
		forms.NewForm("mixed").Schema([]filament.Component{
			forms.NewTextInput("owner").Disabled(true).Label(func(*filament.Context) (string, error) { return "Owner", nil }),
			forms.NewRepeater("contacts").Schema([]filament.Component{forms.NewTextInput("name").Default("New")}),
			forms.NewRepeater("codes").Schema([]filament.Component{forms.NewTextInput("code").Default(func(*filament.Context) (string, error) { return "Generated", nil })}),
			forms.NewRepeater("records").RecordIdentity(true),
			forms.NewRepeater("approvals").Deletable(func(*filament.Context) (bool, error) { return true, nil }),
			forms.NewRepeater("steps").Reorderable(func(*filament.Context) (bool, error) { return true, nil }),
		}),
		forms.NewForm("pinned").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"contacts": []map[string]any{{"name": "Ada"}}}, nil
		}).Schema(filament.NewSchema([]filament.Component{
			forms.NewRepeater("contacts").Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewRepeater("teams").Schema([]filament.Component{forms.NewTextInput("title")}),
			infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("/contacts.0.name")}),
		}).FromState(true)),
	}).Subject(filament.NewMapSubject(map[string]any{
		"account": map[string]any{"teams": []map[string]any{
			{"name": "Design", "private": "secret", "members": []map[string]any{{"name": "Ada"}, {"name": "Grace"}}},
			{"name": "Sales", "members": []map[string]any{}},
		}},
	})))
}

func entriesConformancePage() *filament.Page {
	return filament.NewPage("entries").Content(filament.NewSchema([]filament.Component{
		infolists.NewTextEntry("customer.contacts.0.display_name").Key("customer").
			Default(func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }).
			InlineLabel(true).Alignment(filament.AlignmentEnd).
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Customer: %v", ctx.EntryState()), nil }).
			URL("/customers/42").OpenURLInNewTab(true).
			Slot("belowLabel", []filament.Component{schemas.NewText("Primary contact")}),
		infolists.NewTextEntry("count").State(0).Default(9).Placeholder("Unknown").HiddenLabel(true),
		infolists.NewTextEntry("enabled").State(false).Default(true),
		infolists.NewTextEntry("plan").State(nil).Default("Standard").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Plan: %v", ctx.EntryState()), nil }),
		infolists.NewTextEntry("missing").Placeholder("Not provided"),
		infolists.NewTextEntry("secret").Key("secret").Hidden(true).
			State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }).
			Slot("afterContent", func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("hidden slot evaluated")
			}),
		newScore("rating").State(4).Maximum(5),
		infolists.NewTextEntry("boundary").State(9007199254740991),
		infolists.NewTextEntry("identifier").State(9007199254740993),
		infolists.NewTextEntry("negative").Default(-9007199254740993),
		recordingConformanceFormWithFill("edit", map[string]any{"city": "Bath"},
			forms.NewTextInput("city"),
			infolists.NewTextEntry("summary").
				State(func(ctx *filament.Context) (any, error) { return "City: " + ctx.String("city"), nil }).
				Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
			schemas.NewSection("Preview").Schema(filament.NewSchema([]filament.Component{
				infolists.NewTextEntry("city"),
				infolists.NewTextEntry("city").Default("Unknown"),
				infolists.NewTextEntry("city").State("Original"),
				infolists.NewTextEntry("summary").Placeholder("Missing"),
				infolists.NewTextEntry("delivery").
					State(filament.When(filament.State("city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard")),
			}).FromState(true)),
		),
		schemas.NewSection("Account").Key("account").StatePath("account").Schema(filament.NewSchema([]filament.Component{
			schemas.NewSection("Contacts").StatePath("contacts.0").Schema(filament.NewSchema([]filament.Component{
				infolists.NewTextEntry("name").ColumnSpanFull(),
				infolists.NewTextEntry("region").Default("Local").
					Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Region: %v", ctx.EntryState()), nil }),
				infolists.NewTextEntry("name").State("Override").InlineLabel(false),
				infolists.NewTextEntry("name").State("   ").Placeholder("Unknown"),
				newScore("rating").State(4).Maximum(5),
				infolists.NewTextEntry("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }).
					State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }),
			}).Columns(filament.Columns{"md": 2}).Dense(true)),
		}).InlineLabel(true)),
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("account.contacts.00.name"),
		infolists.NewTextEntry("missing").State("").Default("  ").Placeholder("Unknown"),
		infolists.NewTextEntry("code").State("0").Default("other"),
		schemas.NewSection("Breakdown").StatePath("summary").Schema(filament.NewSchema([]filament.Component{
			infolists.NewTextEntry("total").Tooltip(func(ctx *filament.Context) (string, error) {
				breakdown, err := ctx.Subject[map[string]any]()
				if err != nil || breakdown == nil {
					return "", err
				}
				parent, err := ctx.ParentSubject[map[string]any]()
				if err != nil || parent == nil {
					return "", err
				}

				return fmt.Sprintf("%v: %v", (*parent)["name"], (*breakdown)["total"]), nil
			}),
		}).Subject(filament.NewMapSubject(map[string]any{"total": 42}))),
	}).Subject(filament.NewMapSubject(map[string]any{
		"customer": map[string]any{
			"contacts": []any{map[string]any{"display_name": "Ada"}},
			"secret":   "not for the browser",
		},
		"plan": "Private",
		"account": map[string]any{
			"contacts": []any{map[string]any{"name": "Ada", "region": "  ", "secret": "Private"}},
		},
		"name":   "Root",
		"secret": "Private",
	})))
}
