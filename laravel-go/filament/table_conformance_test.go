package filament_test

import (
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/pagination"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type statusColumn struct {
	filament.ColumnBase[*statusColumn]
}

var _ filament.Column = (*statusColumn)(nil)

func newStatusColumn(name string) *statusColumn {
	column := &statusColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "status-column", name)

	return column
}

func liveTasksConformancePage() *filament.Page {
	return filament.NewPage("live-tasks").Content(filament.NewSchema(
		tables.NewTable().Key("tasks").SubjectKey("tasks.7").Realtime(true).
			Columns(tables.NewTextColumn("name")).Paginated(1).
			Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
				var records []filament.Record
				if options.Page == 1 {
					records = []filament.Record{{Key: "a", Attributes: map[string]any{"name": "Review"}}}
				}

				return pagination.New(records, 1, pagination.Page{Number: options.Page, Size: options.PerPage}), nil
			}),
	))
}

func approvalConformancePage() *filament.Page {
	reports := []filament.Record{
		{Key: "r7", Attributes: map[string]any{"name": "Travel", "approved": false}},
		{Key: "r9", Attributes: map[string]any{"name": "Supplies", "approved": true}},
	}
	appendName := func(suffix string) func(*filament.Context, bool) error {
		return func(ctx *filament.Context, _ bool) error {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return err
			}
			record.Attributes["name"] = record.Attributes["name"].(string) + suffix

			return nil
		}
	}

	return filament.NewPage("approvals").Content(filament.NewSchema(
		tables.NewTable().Key("reports").Columns(
			tables.NewTextColumn("name"),
			tables.NewCheckboxColumn("approved").Disabled(func(ctx *filament.Context) (bool, error) {
				return ctx.ColumnState() == true, nil
			}).Rules([]validation.Rule{rule.Accepted}).
				BeforeStateUpdated(appendName(" reviewed")).
				UpdateStateUsing(func(ctx *filament.Context, state bool) error {
					record, err := ctx.Subject[filament.Record]()
					if err != nil {
						return err
					}
					record.Attributes["approved"] = state

					return nil
				}).AfterStateUpdated(appendName(" and saved")),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return reports, nil
		}),
	))
}

func recordActionsConformancePage() *filament.Page {
	locked := func(ctx *filament.Context) (bool, error) {
		record, err := ctx.Subject[filament.Record]()
		return err == nil && record.Key == "p2", err
	}
	edit := actions.NewAction("edit").Disabled(locked).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}

			return record.Attributes, nil
		}).Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (string, error) {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return "", err
		}

		return record.Key.(string) + ":" + data["name"].(string), nil
	}))
	archive := actions.NewAction("archive").Hidden(locked).RequiresConfirmation(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}

			return record.Attributes["name"], nil
		}))

	return filament.NewPage("record-actions").Content(filament.NewSchema(
		tables.NewTable().Key("projects").Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{
					{Key: "p.7", Attributes: map[string]any{"name": "Oak"}},
					{Key: "p2", Attributes: map[string]any{"name": "Ash"}},
				}, nil
			}).
			RecordActions(edit, actions.NewActionGroup("more").Actions([]filament.Component{archive})).
			RecordActionsPosition(filament.RecordActionsPositionBeforeColumns).RecordAction("edit"),
	))
}

func tablesConformancePage() *filament.Page {
	return filament.NewPage("tables").Content(filament.NewSchema(
		tables.NewTable().Key("recent").
			Columns(
				tables.NewTextColumn("name").Label("Project"),
				newStatusColumn("status").Label(""),
				tables.NewTextColumn("owner.name").State("Ada"),
				tables.NewTextColumn("tasks_count").State(2),
			).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak", "status": "open"}}}, nil
			}).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/projects/" + record.Key.(string), nil
			}),
	))
}

type shippingStatus string

const (
	awaitingPickup shippingStatus = "pending"
	shipped        shippingStatus = "sent"
)

func (s shippingStatus) Label() string {
	if s == shipped {
		return "Shipped"
	}

	return "Awaiting pickup"
}

func (s shippingStatus) Color() filament.Color {
	if s == shipped {
		return filament.ColorSuccess
	}

	return ""
}

func (s shippingStatus) Icon() string {
	if s == shipped {
		return filament.HeroiconTruck
	}

	return ""
}

func (s shippingStatus) Description() string {
	if s == shipped {
		return "On its way to the customer."
	}

	return "Ready for the carrier to collect."
}

func (shippingStatus) Options() []forms.SelectOption {
	return forms.SelectOptions(awaitingPickup, shipped)
}

func enumPresentationConformancePage() *filament.Page {
	statuses := []shippingStatus{awaitingPickup, shipped}

	return filament.NewPage("enum-presentation").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			List(filament.NewRecordList().Groups([]*filament.Group{filament.NewGroup("status").Collapsible(true)})).
			CollapsedGroupsByDefault(true).
			Columns(
				tables.NewTextColumn("status").Badge(true).Toggleable(true).Sortable(true),
				tables.NewTextColumn("history"),
				tables.NewTextColumn("reference").State("A42").Toggleable(true).ToggledHiddenByDefault(true),
			).
			ReorderableColumns(true).
			Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options(forms.SelectOptions(statuses...))}).
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				for index, key := range []string{"first", "second"} {
					if selected := options.Filters["status"]; selected == nil || selected == statuses[index] {
						records = append(records, filament.Record{Key: key, Attributes: map[string]any{"status": statuses[index], "history": statuses[:index+1]}})
					}
				}
				if options.Grouping != nil && *options.Grouping == "status" && options.GroupingDirection == "desc" {
					slices.Reverse(records)
				}

				return records, nil
			}),
		infolists.NewTextEntry("status").State(shipped).Badge(true),
		infolists.NewTextEntry("history").State(statuses),
		forms.NewForm("edit").Schema([]filament.Component{
			forms.NewRadio("delivery").Options(forms.SelectOptions(statuses...)),
			forms.NewSelect("status").Options(forms.SelectOptions(statuses...)),
		}),
	))
}
