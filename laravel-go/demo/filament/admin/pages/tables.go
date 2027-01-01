package pages

import (
	"cmp"
	"net/url"
	"path"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
	"go.laravel.com/pagination"

	"app/models"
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

type tableProject struct {
	key, name, status, team, priority string
	pinned                            bool
	color                             string
	lead                              string
	contributors                      []string
}

// projectEditsKey stores the values changed in the table, by project key and field.
const projectEditsKey = "project-edits"

var projects = []tableProject{
	{"p1", "Account migration", "open", "Platform", "high", true, "#6366f1", "ada", []string{"lin", "sam", "noor", "eli", "mia"}},
	{"p2", "Brand guidelines", "closed", "Design", "low", false, "#ec4899", "lin", []string{"mia"}},
	{"p3", "Customer portal", "open", "Product", "high", true, "#0ea5e9", "sam", []string{"ada", "noor", "eli"}},
	{"p4", "Design system", "open", "Design", "normal", false, "#ec4899", "noor", []string{"lin", "mia", "sam", "ada"}},
	{"p5", "Email templates", "closed", "Marketing", "low", false, "rgb(245 158 11)", "eli", nil},
	{"p6", "Help centre", "open", "Support", "normal", false, "#10b981", "mia", []string{"sam", "ada"}},
	{"p7", "Mobile checkout", "open", "Product", "high", true, "#0ea5e9", "ada", []string{"eli", "noor", "lin", "sam"}},
	{"p8", "Partner directory", "closed", "Marketing", "low", false, "rgb(245 158 11)", "lin", []string{"eli"}},
	{"p9", "Mobile checkout", "open", "Platform", "normal", false, "#6366f1", "sam", []string{"mia", "ada", "lin", "noor", "eli"}},
	{"p10", "Usage reports", "closed", "Platform", "low", false, "hsl(239 84% 67%)", "noor", nil},
	{"p11", "Website refresh", "open", "Design", "normal", false, "#ec4899", "eli", []string{"ada", "mia"}},
}

var projectPeople = map[string]string{"ada": "Ada Brooks", "lin": "Lin Chen", "sam": "Sam Rivera", "noor": "Noor Haddad", "eli": "Eli Kovacs", "mia": "Mia Okafor"}

// avatar is a private file on the demo's images disk, which the table shows through temporary URLs.
func avatar(member string) string { return "team/" + member + ".svg" }

func person(image string) string {
	if name, ok := projectPeople[strings.TrimSuffix(path.Base(image), ".svg")]; ok {
		return name
	}

	return "Colleague"
}

func colleague(ctx *filament.Context) (string, error) {
	image, _ := ctx.ColumnState().(string)

	return person(image), nil
}

func Tables(projectResource *filament.Resource[models.Project]) *filament.Page {
	return filament.NewPage("tables").Title("Project tables").Content(filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			selected := ctx.Request().URL.Query().Get("project")
			for _, project := range projects {
				if project.key == selected {
					return "Selected project: " + project.name, nil
				}
			}

			return "Select a project to open it.", nil
		}),
		tables.NewTable().Key("recent").
			Columns(
				tables.NewTextColumn("name").Sortable(true).Searchable(true),
				newStatusColumn("status").Toggleable(true).Action(changeStatus()),
				tables.NewTextColumn("team").Toggleable(true).Searchable(true).SearchableIsIndividual(true).URL("/admin/teams"),
				tables.NewSelectColumn("priority").
					Options([][2]string{{"low", "Low"}, {"normal", "Normal"}, {"high", "High"}}).
					Native(false).
					SelectablePlaceholder(false).
					UpdateStateUsing(func(ctx *filament.Context, state any) error {
						record, err := ctx.Subject[filament.Record]()
						if err != nil {
							return err
						}
						priority, _ := state.(string)
						saveProjectEdit(ctx, record.Key.(string), "priority", priority)

						return nil
					}).
					Toggleable(true),
				tables.NewIconColumn("pinned").FalseColor(filament.ColorGray).Toggleable(true),
				tables.NewColorColumn("color").Toggleable(true).Copyable(true).CopyMessage("Color copied"),
				tables.NewImageColumn("lead").
					Disk("images").
					Circular(true).
					Alt(colleague).
					Tooltip(colleague).
					Toggleable(true),
				tables.NewImageColumn("contributors").
					Disk("images").
					Circular(true).
					Stacked(true).
					Limit(3).
					LimitedRemainingText(true).
					LimitedRemainingTextTooltip(func(ctx *filament.Context) (string, error) {
						images, _ := ctx.ColumnState().([]string)
						var hidden []string
						for _, image := range images[min(3, len(images)):] {
							hidden = append(hidden, person(image))
						}

						return strings.Join(hidden, ", "), nil
					}).
					Alt(colleague).
					Tooltip(colleague).
					Placeholder("No contributors").
					Toggleable(true),
			).
			ReorderableColumns(true).
			SearchPlaceholder("Search projects and teams").
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			}).
			Sort("team_then_name").
			DefaultSort("name").
			Paginated(5, 10, 25).
			DefaultPaginationPageOption(5).
			Records(loadProjects).
			RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return "/admin/tables?project=" + url.QueryEscape(record.Key.(string)), nil
			}).
			RecordColor(func(_ *filament.Context, record filament.Record) (filament.Color, error) {
				if record.Attributes["status"] == "closed" {
					return filament.ColorSuccess, nil
				}

				return "", nil
			}).
			RecordDescription(func(_ *filament.Context, record filament.Record) (string, error) {
				if record.Attributes["status"] == "closed" {
					return "Closed project", nil
				}

				return "", nil
			}).
			Striped(true),
		schemas.NewSection("Invoices").Contained(false).Schema([]filament.Component{
			tables.NewTable().Key("invoices").
				Columns(
					tables.NewTextColumn("number"),
					tables.NewTextColumn("status").Badge(true).Width("1%"),
					tables.NewColumnGroup("Amounts",
						tables.NewTextColumn("subtotal").Money("EUR").AlignEnd(),
						tables.NewTextColumn("tax").Money("EUR").AlignEnd().Toggleable(true),
						tables.NewTextColumn("total").Money("EUR").AlignEnd(),
					).AlignCenter(),
					tables.NewTextColumn("risk").Label("Risk score").AlignCenter().WrapHeader(true).HeaderTooltip("From 0 (safe) to 100 (likely to default)"),
					tables.NewTextColumn("notes").Grow(true).Wrap(true),
				).
				ReorderableColumns(true).
				Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
					return []filament.Record{
						{Key: "inv-1", Attributes: map[string]any{"number": "INV-1001", "status": "Paid", "subtotal": 1200, "tax": 240, "total": 1440, "risk": 4, "notes": "Annual licence renewal"}},
						{Key: "inv-2", Attributes: map[string]any{"number": "INV-1002", "status": "Overdue", "subtotal": 80.5, "tax": 16.1, "total": 96.6, "risk": 71, "notes": "Second reminder sent; the customer asked to pay in two instalments"}},
						{Key: "inv-3", Attributes: map[string]any{"number": "INV-1003", "status": "Draft", "subtotal": 15000, "tax": 3000, "total": 18000, "risk": 22, "notes": nil}},
					}, nil
				}),
		}),
		schemas.NewSection("Your saved project").Contained(false).Schema([]filament.Component{
			projectResource.GetTableForList("saved"),
		}),
		schemas.NewSection("Project tasks").Contained(false).Schema([]filament.Component{
			tables.NewTable().Query[models.Task](func(ctx *filament.Context) (*model.Builder[models.Task], error) {
				session := ctx.Request().Session()
				project := model.Query[models.Project]().
					WhereEq("owner", session.Get("project-owner")).
					WhereEq("id", session.Get("project-id"))

				return model.Query[models.Task]().WhereIn("project_id", project.Select("id")), nil
			}).Key("tasks").
				Columns(tables.NewTextColumn("position"), tables.NewTextColumn("name").Sortable(true)).
				Filters([]filament.ListFilter{
					filters.NewQueryBuilder().Constraints(filters.NewTextConstraint("name").Nullable(true)),
				}).
				Reorderable("position").
				DefaultSort("position").
				EmptyStateHeading("No tasks yet"),
		}),
	))
}

func changeStatus() *actions.Action {
	return actions.NewAction("changeStatus").
		Schema([]filament.Component{
			forms.NewSelect("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}).Required(true),
		}).
		FillForm(func(ctx *filament.Context) (map[string]any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}

			return map[string]any{"status": record.Attributes["status"]}, nil
		}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
			record, err := ctx.Subject[filament.Record]()
			if err != nil {
				return nil, err
			}
			saveProjectEdit(ctx, record.Key.(string), "status", data["status"])

			return nil, nil
		})).
		SuccessNotificationTitle("Status updated")
}

func saveProjectEdit(ctx *filament.Context, key, field, value string) {
	session := ctx.Request().Session()
	edits, _ := session.Value[map[string]map[string]string](projectEditsKey)
	if edits == nil {
		edits = map[string]map[string]string{}
	}
	if edits[key] == nil {
		edits[key] = map[string]string{}
	}
	edits[key][field] = value
	session.Put(projectEditsKey, edits)
}

func loadProjects(ctx *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
	edited := slices.Clone(projects)
	edits, _ := ctx.Request().Session().Value[map[string]map[string]string](projectEditsKey)
	for index, project := range edited {
		edited[index].status = cmp.Or(edits[project.key]["status"], project.status)
		edited[index].priority = cmp.Or(edits[project.key]["priority"], project.priority)
	}
	matches := slices.DeleteFunc(edited, func(project tableProject) bool {
		name, team := strings.ToLower(project.name), strings.ToLower(project.team)
		for _, word := range options.SearchWords {
			term := strings.ToLower(word)
			if !strings.Contains(name, term) && !strings.Contains(team, term) {
				return true
			}
		}
		for _, word := range options.ColumnSearchWords["team"] {
			if !strings.Contains(team, strings.ToLower(word)) {
				return true
			}
		}

		return options.Filters["status"] != nil && options.Filters["status"] != project.status
	})
	slices.SortFunc(matches, func(left, right tableProject) int {
		order := cmp.Or(strings.Compare(left.name, right.name), strings.Compare(left.key, right.key))
		if options.Sort == "team_then_name" {
			order = cmp.Or(strings.Compare(left.team, right.team), order)
		}
		if options.Direction == "desc" {
			return -order
		}

		return order
	})
	page := pagination.Page{Number: options.Page, Size: options.PerPage}
	start := min(len(matches), page.Offset())
	end := min(len(matches), start+options.PerPage)
	var rows []filament.Record
	for _, project := range matches[start:end] {
		var contributors []string
		for _, contributor := range project.contributors {
			contributors = append(contributors, avatar(contributor))
		}
		rows = append(rows, filament.Record{Key: project.key, Attributes: map[string]any{
			"name": project.name, "status": project.status, "team": project.team, "priority": project.priority, "pinned": project.pinned, "color": project.color,
			"lead": avatar(project.lead), "contributors": contributors,
		}})
	}

	return pagination.New(rows, len(matches), page), nil
}
