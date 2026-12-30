package workspace

import (
	"cmp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
)

var countries = []filament.Record{
	{Key: "fr", Attributes: map[string]any{"name": "France", "region": "Europe"}},
	{Key: "it", Attributes: map[string]any{"name": "Italy", "region": "Europe"}},
	{Key: "jp", Attributes: map[string]any{"name": "Japan", "region": "Asia"}},
	{Key: "kr", Attributes: map[string]any{"name": "South Korea", "region": "Asia"}},
	{Key: "ca", Attributes: map[string]any{"name": "Canada", "region": "Americas"}},
	{Key: "br", Attributes: map[string]any{"name": "Brazil", "region": "Americas"}},
}

// Countries is a standalone source the browser views pick launch countries from.
func Countries() *filament.DataSource {
	return filament.NewDataSource().
		Name("countries").
		Attributes(CountryAttributes).
		RecordTitleAttribute("name").
		List(filament.NewRecordList().
			Filters([]filament.ListFilter{
				filters.NewSelectFilter("region").Options([][2]string{{"Europe", "Europe"}, {"Asia", "Asia"}, {"Americas", "Americas"}}),
			}).
			Searchable("name").
			SplitSearchTerms(false).
			DefaultSort("name").
			Paginated(5)).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			search := cmp.Or(options.ListOptions.Search, options.Search)
			var matches []filament.Record
			for _, country := range countries {
				name := country.Attributes["name"].(string)
				region, filtered := options.Filters["region"]
				if filtered && region != country.Attributes["region"] ||
					search != nil && !strings.Contains(strings.ToLower(name), strings.ToLower(*search)) ||
					options.Keys != nil && !slices.Contains(options.Keys, country.Key.(string)) {
					continue
				}
				matches = append(matches, country)
			}
			slices.SortFunc(matches, func(left, right filament.Record) int {
				order := cmp.Compare(left.Attributes["name"].(string), right.Attributes["name"].(string))
				if options.Direction == "desc" {
					return -order
				}

				return order
			})

			return matches, nil
		})
}
