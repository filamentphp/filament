package filament_test

import (
	"encoding/json"
	"fmt"
	"maps"
	"path"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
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

func textColumnsConformancePage() *filament.Page {
	state := func(ctx *filament.Context) string { return fmt.Sprint(ctx.ColumnState()) }

	return filament.NewPage("text-columns").Content(filament.NewSchema(
		tables.NewTable().Key("invoices").Columns(
			tables.NewTextColumn("number").Copyable(true).CopyMessage("Number copied").
				FontFamily(filament.FontFamilyMono).Weight(filament.FontWeightMedium),
			tables.NewTextColumn("customer").Placeholder("Guest").
				Description(func(ctx *filament.Context) (string, error) {
					return fmt.Sprint(ctx.ColumnRecord().Attributes["email"]), nil
				}),
			tables.NewTextColumn("total").Money("eur").MoneyDivideBy(100),
			tables.NewTextColumn("due_at").Date().Timezone("America/New_York").
				DateTimeTooltip().DateTimeTooltipFormat("2006-01-02 15:04"),
			tables.NewTextColumn("notes").Limit(10).Wrap(true).LineClamp(2).Placeholder("No notes"),
			tables.NewTextColumn("tags").Separator(",").Badge(true).ListWithLineBreaks(true).
				LimitList(1).ExpandableLimitedList(true).
				Color(func(ctx *filament.Context) (filament.Color, error) {
					if state(ctx) == "urgent" {
						return filament.ColorDanger, nil
					}

					return filament.ColorGray, nil
				}),
			tables.NewTextColumn("lines").Bulleted(true).LimitList(1),
			tables.NewTextColumn("status").
				FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
					text := fmt.Sprint(state)

					return strings.ToUpper(text[:1]) + text[1:], nil
				}).
				Copyable(true).CopyableState(func(ctx *filament.Context) (string, error) { return "#" + state(ctx), nil }),
			tables.NewTextColumn("summary").Markdown(true),
			tables.NewTextColumn("reference").State("A42").Icon("heroicon-o-check").IconColor(filament.ColorSuccess).
				IconPosition(filament.IconPositionAfter).Size(filament.TextSizeLarge).Tooltip("Reference").
				DescriptionAbove("Draft").DescriptionAbove("Internal").Description("Reviewed"),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "inv-1", Attributes: map[string]any{
					"number": "INV-1", "customer": "Northwind", "email": "billing@northwind.test", "total": 123456,
					"due_at": "2026-03-04 05:06:07", "notes": "The quick brown fox jumps", "tags": "urgent,net30",
					"lines": []any{"Design", "Hosting"}, "status": "draft", "summary": "**Bold**",
				}},
				{Key: "inv-2", Attributes: map[string]any{
					"number": "INV-2", "customer": nil, "email": "guest@example.test", "total": 0, "due_at": nil,
					"notes": "   ", "tags": nil, "lines": []any{}, "status": "paid", "summary": nil,
				}},
			}, nil
		}),
	))
}

func columnLayoutConformancePage() *filament.Page {
	return filament.NewPage("column-layout").Content(filament.NewSchema(
		tables.NewTable().Key("invoices").Columns(
			tables.NewTextColumn("number").Width(120).WrapHeader(true),
			tables.NewTextColumn("status").Width("1%").VerticallyAlignStart(),
			tables.NewColumnGroup("Amounts",
				tables.NewTextColumn("subtotal").AlignEnd(),
				tables.NewTextColumn("tax").AlignEnd().Toggleable(true).ToggledHiddenByDefault(true),
				tables.NewTextColumn("total").AlignEnd().Grow(true),
			).AlignCenter().WrapHeader(true),
			tables.NewTextColumn("risk").AlignCenter().HeaderTooltip("Score from 0 to 100"),
			tables.NewColumnGroup("Internal", tables.NewTextColumn("margin").Hidden(true)),
		).ReorderableColumns(true).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "inv-1", Attributes: map[string]any{
				"number": "INV-1", "status": "paid", "subtotal": 100, "tax": 20, "total": 120, "risk": 7, "margin": 30,
			}}}, nil
		}),
	))
}

func iconColumnsConformancePage() *filament.Page {
	high := func(ctx *filament.Context) bool { return ctx.ColumnState() == "high" }

	return filament.NewPage("icon-columns").Content(filament.NewSchema(
		tables.NewTable().Key("tasks").Columns(
			tables.NewIconColumn("is_done"),
			tables.NewIconColumn("is_paid").Boolean(true).WithoutTrueIcon().
				FalseIcon(filament.HeroiconClock).FalseColor(filament.ColorWarning),
			tables.NewIconColumn("priority").
				Icon(func(ctx *filament.Context) (string, error) {
					if high(ctx) {
						return filament.HeroiconFire, nil
					}

					return filament.HeroiconMinus, nil
				}).
				Color(func(ctx *filament.Context) (filament.Color, error) {
					if high(ctx) {
						return filament.ColorDanger, nil
					}

					return "", nil
				}).
				Size(func(ctx *filament.Context) (filament.IconSize, error) {
					if high(ctx) {
						return filament.IconSizeExtraLarge, nil
					}

					return filament.IconSizeLarge, nil
				}).
				Tooltip(func(ctx *filament.Context) (string, error) {
					text := fmt.Sprint(ctx.ColumnState())

					return strings.ToUpper(text[:1]) + text[1:], nil
				}).
				Placeholder("No priority"),
			tables.NewIconColumn("checks").Wrap(true).ListWithLineBreaks(true),
			tables.NewIconColumn("is_archived").Boolean(false).Placeholder("Never"),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "t-1", Attributes: map[string]any{"is_done": true, "is_paid": 1, "priority": "high", "checks": []any{true, false, nil}, "is_archived": false}},
				{Key: "t-2", Attributes: map[string]any{"is_done": false, "is_paid": "0", "priority": "low", "checks": []any{}, "is_archived": true}},
				{Key: "t-3", Attributes: map[string]any{"is_done": nil, "is_paid": nil, "priority": nil, "checks": nil, "is_archived": nil}},
			}, nil
		}),
	))
}

func imageColumnsConformancePage() *filament.Page {
	var team []string
	for _, name := range []string{"ada", "ben", "cy", "di"} {
		team = append(team, "https://example.com/"+name+".jpg")
	}

	return filament.NewPage("image-columns").Content(filament.NewSchema(
		tables.NewTable().Key("people").Columns(
			tables.NewImageColumn("avatar").
				Circular(true).
				Alt(func(ctx *filament.Context) (string, error) {
					return fmt.Sprintf("Photo of %s", ctx.ColumnRecord().Attributes["name"]), nil
				}).
				Tooltip("Profile photo"),
			tables.NewImageColumn("team").
				Circular(true).
				Stacked(true).
				ImageSize(32).
				Limit(2).
				LimitedRemainingText(true).
				LimitedRemainingTextTooltip(func(ctx *filament.Context) (string, error) {
					return fmt.Sprintf("%d people", len(ctx.ColumnState().([]string))), nil
				}).
				Alt(func(ctx *filament.Context) (string, error) {
					return strings.TrimSuffix(path.Base(ctx.ColumnState().(string)), ".jpg"), nil
				}).
				ExtraImgAttributes(map[string]string{"loading": "eager"}),
			tables.NewImageColumn("logo").Square(true).Wrap(true).DefaultImageURL("/images/default-logo.svg").Alt("Default logo"),
			tables.NewImageColumn("banner").ImageHeight("3rem").Placeholder("No banner").EmptyTooltip("Upload a banner"),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "p-1", Attributes: map[string]any{"name": "Ada", "avatar": "https://example.com/ada.jpg", "team": team, "logo": nil, "banner": nil}},
				{Key: "p-2", Attributes: map[string]any{"name": "Ben", "avatar": "data:image/png;base64,AA==", "team": []string{}, "logo": "https://example.com/logo.png", "banner": []string{"https://example.com/a.jpg", ""}}},
			}, nil
		}),
	))
}

func colorColumnsConformancePage() *filament.Page {
	state := func(ctx *filament.Context) string { return fmt.Sprint(ctx.ColumnState()) }

	return filament.NewPage("color-columns").Content(filament.NewSchema(
		tables.NewTable().Key("labels").Columns(
			tables.NewColorColumn("color").Copyable(true).CopyMessage("Color copied").
				CopyableState(func(ctx *filament.Context) (string, error) { return strings.ToUpper(state(ctx)), nil }),
			tables.NewColorColumn("palette").Separator(",").Wrap(true).
				Tooltip(func(ctx *filament.Context) (string, error) { return "Swatch " + state(ctx), nil }).
				Copyable(func(ctx *filament.Context) (bool, error) { return strings.HasPrefix(state(ctx), "#"), nil }),
			tables.NewColorColumn("accent").Placeholder("No accent").EmptyTooltip("Pick an accent"),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "bug", Attributes: map[string]any{"color": " #ef4444 ", "palette": "#ef4444,rgb(0 0 0),,hsl(0 0% 100%)", "accent": nil}},
				{Key: "feature", Attributes: map[string]any{"color": "not a color", "palette": nil, "accent": "oklch(70% 0.1 200)"}},
				{Key: "chore", Attributes: map[string]any{"color": " ", "palette": " , ", "accent": false}},
			}, nil
		}),
	))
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

func ticketDeskConformancePage() *filament.Page {
	tickets := []filament.Record{
		{Key: "t1", Attributes: map[string]any{"subject": "Refund", "status": "open", "agent": "1"}},
		{Key: "t2", Attributes: map[string]any{"subject": "Login", "status": "closed", "agent": nil}},
	}
	agents := []forms.SelectOption{
		forms.NewSelectOption("1", "Ada"), forms.NewSelectOption("2", "Grace"), forms.NewSelectOption("3", "Linus"),
	}
	save := func(name string) func(*filament.Context, any) error {
		return func(ctx *filament.Context, state any) error {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return err
			}
			record.Attributes[name] = state

			return nil
		}
	}

	return filament.NewPage("ticket-desk").Content(filament.NewSchema(
		tables.NewTable().Key("tickets").Columns(
			tables.NewTextColumn("subject"),
			tables.NewSelectColumn("status").
				Options([]forms.SelectOption{
					forms.NewSelectOption("open", "Open"),
					forms.NewSelectOption("pending", "Pending"),
					forms.NewSelectOption("closed", "Closed"),
				}).
				DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "closed", nil }).
				SelectablePlaceholder(false).
				Disabled(func(ctx *filament.Context) (bool, error) {
					record, err := ctx.Subject[filament.Record]()

					return err == nil && record.Attributes["status"] == "closed", err
				}).
				UpdateStateUsing(save("status")),
			tables.NewSelectColumn("agent").
				SearchableOptions(true).
				Options(func(_ *filament.Context, search *string) ([]forms.SelectOption, error) {
					return slices.DeleteFunc(slices.Clone(agents), func(agent forms.SelectOption) bool {
						return search != nil && !strings.Contains(strings.ToLower(agent.Label), strings.ToLower(*search))
					}), nil
				}).
				GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
					return slices.DeleteFunc(slices.Clone(agents), func(agent forms.SelectOption) bool {
						return !slices.Contains(values, agent.Value)
					}), nil
				}).
				UpdateStateUsing(save("agent")),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return tickets, nil
		}),
	))
}

func tableHeaderConformancePage() *filament.Page {
	create := actions.NewAction("create").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (string, error) {
			if ctx.TableFilters() != nil {
				return "Unexpected filters", nil
			}

			return data["name"], nil
		}))
	refresh := actions.NewAction("refresh").AccessTableFilters(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			if status := ctx.TableFilters()["status"]; status != nil {
				return status, nil
			}

			return "all", nil
		}))

	return filament.NewPage("table-header").Content(filament.NewSchema(
		tables.NewTable().Key("tasks").Heading("Open tasks").HeadingLevel(filament.HeadingLevelH3).
			Description(func(*filament.Context) (string, error) { return "Tasks awaiting review.", nil }).
			Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: "t7", Attributes: map[string]any{"name": "Oak", "status": "open"}}}, nil
			}).
			Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}})}).
			HeaderActions(create).HeaderActionsPosition(filament.HeaderActionsPositionBottom).
			ToolbarActions(actions.NewActionGroup("tools").Actions([]filament.Component{refresh})).
			Header(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					tables.NewToolbar(tables.NewHeading(), tables.NewHeaderActions()).AlignBetween(),
					schemas.NewText("Review queue"),
				}, nil
			}).
			Footer(filament.NewSchema(tables.NewToolbar(tables.NewToolbarActions(), tables.NewPagination()))),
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

func cellTargetsConformancePage() *filament.Page {
	changeStatus := actions.NewAction("changeStatus").RequiresConfirmation(true).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}

			return "Changed " + record.Attributes["number"].(string), nil
		}))

	return filament.NewPage("cell-targets").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			Columns(
				tables.NewTextColumn("number"),
				tables.NewTextColumn("customer").
					URL(func(_ *filament.Context, record filament.Record) (string, error) {
						customer, _ := record.Attributes["customer"].(string)
						if customer == "" {
							return "", nil
						}

						return "/customers/" + customer, nil
					}).
					OpenURLInNewTab(true),
				tables.NewTextColumn("status").
					Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
						return record != nil && record.Key == "o2", nil
					}).
					Action(changeStatus),
				tables.NewTextColumn("notes").URL("/notes").DisabledClick(true),
				tables.NewTextColumn("secret").URL("/secret").Toggleable(true).ToggledHiddenByDefault(true),
			).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{
					{Key: "o1", Attributes: map[string]any{"number": "1001", "customer": "Ada", "status": "Open", "notes": "Rush", "secret": "x"}},
					{Key: "o2", Attributes: map[string]any{"number": "1002", "customer": nil, "status": "Paid", "notes": "None", "secret": "y"}},
				}, nil
			}).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/orders/" + record.Key.(string), nil
			}),
	))
}

func tableLayoutConformancePage() *filament.Page {
	return filament.NewPage("table-layout").Content(filament.NewSchema(
		tables.NewTable().Key("projects").ColumnManager(true).Columns(
			tables.NewSplit(
				tables.NewStack(
					tables.NewTextColumn("name").Sortable(true),
					tables.NewTextColumn("owner").VisibleFrom(filament.BreakpointSm).Toggleable(true).ToggledHiddenByDefault(true),
				).Space(1).AlignEnd(),
				tables.NewTextColumn("status").Grow(false),
			).From(filament.BreakpointMd),
			tables.NewPanel(
				tables.NewGrid(filament.Columns{"md": 3}).Schema(
					tables.NewTextColumn("notes").ColumnSpan(filament.ColumnSpans{"md": {Count: 2}}),
					tables.NewTextColumn("tasks"),
				).HiddenFrom(filament.BreakpointXl),
			).Collapsed(func(_ *filament.Context, record filament.Record) (bool, error) {
				return record.Key == "p7", nil
			}).Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
				return record != nil && record.Key == "p9", nil
			}),
			tables.NewStack(tables.NewTextColumn("secret").Sortable(true).Searchable(true).SearchableIsIndividual(true)).Hidden(true),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "p7", Attributes: map[string]any{"name": "Oak", "owner": "Ada", "status": "Open", "notes": "Call", "tasks": 3}},
				{Key: "p8", Attributes: map[string]any{"name": "Pine", "owner": "Grace", "status": "Open", "notes": "Email", "tasks": 2}},
				{Key: "p9", Attributes: map[string]any{"name": "Yew", "owner": "Lin", "status": "Closed", "notes": "Private", "tasks": 1}},
			}, nil
		}).RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
			return "/projects/" + record.Key.(string), nil
		}),
		tables.NewTable().Key("mobile").StackedOnMobile(true).Columns(
			tables.NewTextColumn("name").HiddenFrom(filament.BreakpointLg),
			tables.NewTextColumn("owner").VisibleFrom(func(_ *filament.Context, record *filament.Record) (filament.Breakpoint, error) {
				if record == nil {
					return filament.BreakpointMd, nil
				}

				return "", nil
			}),
		).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "p7", Attributes: map[string]any{"name": "Oak", "owner": "Ada"}}}, nil
		}),
	))
}

func recordStylesConformancePage() *filament.Page {
	return filament.NewPage("record-styles").Content(filament.NewSchema(
		tables.NewTable().Key("tasks").
			Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{
					{Key: "t1", Attributes: map[string]any{"name": "Oak", "status": "overdue", "archived": true}},
					{Key: "t2", Attributes: map[string]any{"name": "Ash", "status": "open", "archived": false}},
				}, nil
			}).
			RecordColor(func(_ *filament.Context, record filament.Record) (filament.Color, error) {
				if record.Attributes["status"] == "overdue" {
					return filament.ColorDanger, nil
				}

				return "", nil
			}).
			RecordDescription(func(_ *filament.Context, record filament.Record) (string, error) {
				if record.Attributes["status"] == "overdue" {
					return "Overdue", nil
				}

				return "", nil
			}).
			RecordClasses(func(_ *filament.Context, record filament.Record) ([]string, error) {
				classes := []string{"task-row"}
				if record.Attributes["archived"] == true {
					classes = append(classes, "task-archived")
				}

				return classes, nil
			}).
			ExtraRecordAttributes(map[string]string{"data-replaced": "true"}).
			ExtraRecordAttributes(func(_ *filament.Context, record filament.Record) (map[string]string, error) {
				status := fmt.Sprint(record.Attributes["status"])

				return map[string]string{"class": "row-" + status, "data-status": status}, nil
			}).
			MergeExtraRecordAttributes(map[string]string{"title": "Task"}).
			Striped(true),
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

func tableFiltersConformancePage() *filament.Page {
	return filament.NewPage("table-filters").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			Columns(tables.NewTextColumn("status"), tables.NewTextColumn("channel")).
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}).Default("open"),
				filters.NewSelectFilter("channel").Label("Sales channel").Options([][2]string{{"online", "Online"}, {"store", "Store"}}),
			}).FiltersLayout(filament.FiltersLayoutAboveContent).
			FiltersFormColumns(filament.Columns{"md": 2, "xl": 3}).DeferFilters(false).HiddenFilterIndicators(true).
			FiltersTriggerAction(func(action *filament.Action) {
				action.Button().Label("Refine").Modal(schemas.NewModal().SlideOver(true))
			}).
			Header(filament.NewSchema(
				tables.NewFilters("status"),
				tables.NewToolbar(
					tables.NewFilters().Modal().Columns(2).TriggerAction(func(action *filament.Action) {
						action.Label("Channels")
					}),
				),
			)).
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				status, channel := options.Filters["status"], options.Filters["channel"]
				for _, order := range []filament.Record{
					{Key: "a", Attributes: map[string]any{"status": "closed", "channel": "store"}},
					{Key: "b", Attributes: map[string]any{"status": "open", "channel": "online"}},
				} {
					if (status == nil || status == order.Attributes["status"]) && (channel == nil || channel == order.Attributes["channel"]) {
						records = append(records, order)
					}
				}

				return records, nil
			}),
	))
}

func tableSelectFiltersConformancePage() *filament.Page {
	return filament.NewPage("table-select-filters").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			Columns(tables.NewTextColumn("status")).
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Multiple(true).Options([][2]string{{"open", "Open"}, {"closed", "Closed"}, {"draft", "Draft"}}),
			}).
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				chosen, filtered := options.Filters["status"].([]any)
				for _, order := range []filament.Record{
					{Key: "a", Attributes: map[string]any{"status": "open"}},
					{Key: "b", Attributes: map[string]any{"status": "closed"}},
					{Key: "c", Attributes: map[string]any{"status": "draft"}},
				} {
					if !filtered || slices.Contains(chosen, order.Attributes["status"]) {
						records = append(records, order)
					}
				}

				return records, nil
			}),
	))
}

func tableTernaryConformancePage() *filament.Page {
	return filament.NewPage("table-ternary").Content(filament.NewSchema(
		tables.NewTable().Key("users").
			Columns(tables.NewTextColumn("is_featured"), tables.NewTextColumn("email_verified_at")).
			Filters([]filament.ListFilter{
				filters.NewTernaryFilter("is_featured").Label("Featured"),
				filters.NewTernaryFilter("email_verified_at").Nullable().
					Label("Email verification").Placeholder("All users").TrueLabel("Verified users").FalseLabel("Not verified users"),
			}).
			// The record key lists each filter value as the records callback receives it.
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var values []string
				for _, name := range slices.Sorted(maps.Keys(options.Filters)) {
					values = append(values, fmt.Sprint(name, "=", options.Filters[name].(bool)))
				}
				key := strings.Join(values, "&")
				if key == "" {
					key = "none"
				}

				return []filament.Record{{Key: key, Attributes: map[string]any{}}}, nil
			}),
	))
}

func tableDatesConformancePage() *filament.Page {
	return filament.NewPage("table-dates").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			Columns(tables.NewTextColumn("placed_on"), tables.NewTextColumn("placed_at")).
			Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
				filters.NewDateConstraint("placed_on").Nullable(true),
				filters.NewDateConstraint("placed_at").Time(true).Timezone("Europe/Chisinau"),
			)}).
			// Each record key describes one rule, including those in a nested group, as the records callback receives it.
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				group, _ := options.Filters["queryBuilder"].(map[string]any)
				rules, _ := group["rules"].([]any)
				for _, item := range rules {
					rule := item.(map[string]any)
					nested, ok := rule["rules"].([]any)
					if !ok {
						nested = []any{rule}
					}
					for _, item := range nested {
						rule := item.(map[string]any)
						key := fmt.Sprint("month|", rule["month"])
						if bounds, ok := rule["range"].(map[string]any); ok {
							from, _ := bounds["from"].(string)
							until, _ := bounds["until"].(string)
							key = "range|" + from + "|" + until
						}
						records = append(records, filament.Record{Key: key, Attributes: map[string]any{}})
					}
				}

				return records, nil
			}),
	))
}

func tableBooleansConformancePage() *filament.Page {
	return filament.NewPage("table-booleans").Content(filament.NewSchema(
		tables.NewTable().Key("projects").
			Columns(tables.NewTextColumn("is_archived"), tables.NewTextColumn("is_featured")).
			Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
				filters.NewBooleanConstraint("is_archived").Label("Archived"),
				filters.NewBooleanConstraint("is_featured").Label("Featured").Nullable(true),
			)}).
			// Each record key describes one rule, including those in a nested group, as the records callback receives it.
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				group, _ := options.Filters["queryBuilder"].(map[string]any)
				rules, _ := group["rules"].([]any)
				for _, item := range rules {
					rule := item.(map[string]any)
					nested, ok := rule["rules"].([]any)
					if !ok {
						nested = []any{rule}
					}
					for _, item := range nested {
						rule := item.(map[string]any)
						key := fmt.Sprint(rule["attribute"], "|", rule["operator"], "|")
						if value, ok := rule["value"]; ok {
							encoded, _ := json.Marshal(value)
							key += string(encoded)
						}
						records = append(records, filament.Record{Key: key, Attributes: map[string]any{}})
					}
				}

				return records, nil
			}),
	))
}

func tableNumbersConformancePage() *filament.Page {
	return filament.NewPage("table-numbers").Content(filament.NewSchema(
		tables.NewTable().Key("orders").
			Columns(tables.NewTextColumn("total"), tables.NewTextColumn("items")).
			Filters([]filament.ListFilter{filters.NewQueryBuilder().Constraints(
				filters.NewNumberConstraint("total").Nullable(true),
				filters.NewNumberConstraint("items").Integer(true),
			)}).
			// Each record key describes one rule's validated numbers, including those in a nested group, as the records callback receives them.
			Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
				var records []filament.Record
				group, _ := options.Filters["queryBuilder"].(map[string]any)
				rules, _ := group["rules"].([]any)
				for _, item := range rules {
					rule := item.(map[string]any)
					nested, ok := rule["rules"].([]any)
					if !ok {
						nested = []any{rule}
					}
					for _, item := range nested {
						rule := item.(map[string]any)
						settings, _ := rule["settings"].(map[string]any)
						var values []string
						// The settings of these operators are in alphabetical order.
						for _, name := range slices.Sorted(maps.Keys(settings)) {
							value, err := json.Marshal(settings[name])
							if err != nil {
								return nil, err
							}
							values = append(values, string(value))
						}
						key := fmt.Sprint(rule["operator"], "|", strings.Join(values, "|"))
						records = append(records, filament.Record{Key: key, Attributes: map[string]any{}})
					}
				}

				return records, nil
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
