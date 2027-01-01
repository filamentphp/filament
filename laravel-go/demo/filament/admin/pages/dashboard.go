// Package pages holds the admin panel's pages, one per file.
package pages

import (
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"go.laravel.com/model"

	"app/models"
)

func Dashboard() *filament.Page {
	filters := []filament.Component{
		forms.NewDatePicker("startDate").Label("From"),
		forms.NewDatePicker("endDate").Label("Until"),
	}

	return filament.NewPage("dashboard").Title("Dashboard").FiltersForm(filters).FiltersLayout(filament.FiltersLayoutModal).Content([]filament.Component{
		schemas.NewSection("Welcome").
			Description("Your workspace, built with Laravel Go.").
			Schema([]filament.Component{schemas.NewText("Choose a page from the navigation to get started.")}),
		schemas.NewSection("Workspace activity").
			Description("Stats and charts follow the page filters.").
			Contained(false).
			Columns(filament.Columns{"md": 2}).
			Schema([]filament.Component{
				schemas.NewStat("Projects", func(ctx *filament.Context) (int, error) {
					query, err := createdWithinFilters[models.Project](ctx)
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}).
					Icon(filament.HeroiconOutlinedFolder).
					Numeric(),
				schemas.NewStat("Tasks", func(ctx *filament.Context) (int, error) {
					query, err := createdWithinFilters[models.Task](ctx)
					if err != nil {
						return 0, err
					}

					return query.Count(ctx)
				}).
					Numeric().
					Suffix(" total").
					Color(filament.ColorSuccess),
			}),
		schemas.NewChart("bar").
			Heading("New tasks").
			Description("Tasks created each month").
			Filters([][2]string{
				{"6", "Last 6 months"},
				{"12", "Last 12 months"},
			}).
			Filter("6").
			Data(newTasksChart),
		schemas.NewSection("Publication status").
			Description("Text styling follows form values without a server request.").
			Schema([]filament.Component{
				forms.NewForm("publication").
					FillUsing(fillFromSession("dashboard-publication", map[string]any{})).
					SubmitUsing(saveToSession("dashboard-publication")).
					Schema([]filament.Component{
						forms.NewSelect("status").Options([][2]string{
							{"draft", "Draft"},
							{"published", "Published"},
							{"hidden", "Hidden"},
						}).Default("draft"),
						schemas.NewText(filament.When(filament.State("status").Is("published"), "Ready for readers", "Not published yet")).
							Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
							Size(filament.When(filament.State("status").Is("published"), filament.TextSizeLarge, filament.TextSizeSmall)).
							Weight(filament.When(filament.State("status").Is("published"), filament.FontWeightSemiBold, filament.FontWeightNormal)).
							Badge(filament.State("status").Is("published")).
							Hidden(filament.State("status").Is("hidden")),
					}),
			}),
		schemas.NewSection("Text presentation").
			Description("Semantic colors work for ordinary text and passive badges.").
			Schema([]filament.Component{
				schemas.NewText("Neutral").Badge(true),
				schemas.NewText("Primary").Color(filament.ColorPrimary).Badge(true),
				schemas.NewText("Published").Color(filament.ColorSuccess).Badge(true),
				schemas.NewText("Information").Color(filament.ColorInfo).Badge(true),
				schemas.NewText("Needs review").Color(filament.ColorWarning).Badge(true),
				schemas.NewText("Changes required").Color(filament.ColorDanger).Badge(true),
				schemas.NewText("Extra small").Size(filament.TextSizeExtraSmall),
				schemas.NewText("Small (default)").Size(filament.TextSizeSmall),
				schemas.NewText("Medium").Size(filament.TextSizeMedium).Weight(filament.FontWeightMedium),
				schemas.NewText("Large").Size(filament.TextSizeLarge).Weight(filament.FontWeightSemiBold),
				schemas.NewText("Extra large").Size(filament.TextSizeExtraLarge).Weight(filament.FontWeightBold),
				schemas.NewText("Awaiting editorial approval before this article is published to all readers.").Color(filament.ColorWarning).Badge(true),
			}),
	})
}

// createdWithinFilters limits a query to records created between the
// dashboard's From and Until filters.
func createdWithinFilters[T any](ctx *filament.Context) (*model.Builder[T], error) {
	filters, err := ctx.PageFilters()
	if err != nil {
		return nil, err
	}
	query, err := ctx.NewQuery[T]()
	if err != nil {
		return nil, err
	}
	if date, _ := filters["startDate"].(string); date != "" {
		query = query.WhereDate("created_at", ">=", date)
	}
	if date, _ := filters["endDate"].(string); date != "" {
		query = query.WhereDate("created_at", "<=", date)
	}

	return query, nil
}

func newTasksChart(ctx *filament.Context) (map[string]any, error) {
	count, err := strconv.Atoi(ctx.ChartFilter())
	if err != nil {
		count = 6
	}
	now := time.Now()
	first := time.Date(now.Year(), now.Month(), 1, 0, 0, 0, 0, now.Location())
	months := make([]time.Time, count)
	for index := range months {
		months[index] = first.AddDate(0, index-count+1, 0)
	}

	query, err := createdWithinFilters[models.Task](ctx)
	if err != nil {
		return nil, err
	}
	tasks, err := query.Where("created_at", ">=", months[0]).Get(ctx)
	if err != nil {
		return nil, err
	}
	totals := map[string]int{}
	for _, task := range tasks {
		totals[task.CreatedAt.Format("2006-01")]++
	}

	labels := make([]string, count)
	data := make([]int, count)
	for index, month := range months {
		labels[index] = month.Format("Jan 2006")
		data[index] = totals[month.Format("2006-01")]
	}

	return map[string]any{
		"labels":   labels,
		"datasets": []map[string]any{{"label": "Tasks", "data": data}},
	}, nil
}
