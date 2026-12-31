package filament

import (
	"context"
	"errors"
	"maps"
	"net/url"
	"path"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/date"
	"go.laravel.com/model"
	"go.laravel.com/numeric"
	"go.laravel.com/str"
)

type resourceGlobalSearch struct {
	enabled    bool
	attributes func(context.Context) ([]string, error)
	limit      int
	sort       int
	split      bool
	title      func(context.Context, *Record) (string, error)
	details    func(context.Context, *Record) ([][2]string, error)
	url        func(context.Context, *Record) (string, error)
}

// GloballySearchable opts the resource into panel search, independently of its table and API.
func (r *Resource[T]) GloballySearchable(condition bool) *Resource[T] {
	r.globalSearch.enabled = condition

	return r
}

// GloballySearchableAttributes replaces the searchable attributes with specific paths or one callback.
func (r *Resource[T]) GloballySearchableAttributes[V string | func(context.Context) ([]string, error)](attributes ...V) *Resource[T] {
	if paths, ok := any(attributes).([]string); ok {
		r.globalSearch.attributes = resourceSetting[[]string](slices.Clone(paths))
	} else if len(attributes) == 1 {
		r.globalSearch.attributes = resourceSetting[[]string](attributes[0])
	} else {
		panic("filament: GloballySearchableAttributes takes attribute names or one callback")
	}

	return r
}

// WithoutGloballySearchableAttributes restores the resource's searchable attributes.
func (r *Resource[T]) WithoutGloballySearchableAttributes() *Resource[T] {
	r.globalSearch.attributes = nil

	return r
}

// GlobalSearchResultsLimit caps the database matches before record and destination checks.
func (r *Resource[T]) GlobalSearchResultsLimit(limit int) *Resource[T] {
	if limit < 1 {
		panic("filament: GlobalSearchResultsLimit must be positive")
	}
	r.globalSearch.limit = limit

	return r
}

// GlobalSearchSort places lower numbers first, keeping registration order for ties.
func (r *Resource[T]) GlobalSearchSort(sort int) *Resource[T] {
	r.globalSearch.sort = sort

	return r
}

// WithoutGlobalSearchSort restores the default sort order of zero.
func (r *Resource[T]) WithoutGlobalSearchSort() *Resource[T] {
	return r.GlobalSearchSort(0)
}

// SplitGlobalSearchTerms matches words and double-quoted phrases separately by default.
func (r *Resource[T]) SplitGlobalSearchTerms(condition bool) *Resource[T] {
	r.globalSearch.split = condition

	return r
}

// GlobalSearchResultTitle sets the plain text title instead of the record title attribute.
func (r *Resource[T]) GlobalSearchResultTitle[V string | func(context.Context, *Record) (string, error)](title V) *Resource[T] {
	r.globalSearch.title = globalSearchText(title)

	return r
}

// WithoutGlobalSearchResultTitle restores the record title or key.
func (r *Resource[T]) WithoutGlobalSearchResultTitle() *Resource[T] {
	r.globalSearch.title = nil

	return r
}

// GlobalSearchResultDetails takes ordered label and attribute path pairs, or a callback returning label and value pairs.
func (r *Resource[T]) GlobalSearchResultDetails[V [][2]string | func(context.Context, *Record) ([][2]string, error)](details V) *Resource[T] {
	switch value := any(details).(type) {
	case [][2]string:
		paths := slices.Clone(value)
		r.globalSearch.details = func(ctx context.Context, record *Record) ([][2]string, error) {
			pairs := slices.Clone(paths)
			for index, pair := range paths {
				field := reflect.Indirect(reflect.ValueOf(record.Attributes[pair[1]]))
				if !field.IsValid() {
					pairs[index][1] = ""
					continue
				}
				switch value := field.Interface().(type) {
				case HasLabelContext, HasLabel:
					pairs[index][1] = keys.Label(ctx, value)
				case numeric.Decimal:
					pairs[index][1] = value.String()
				case time.Time:
					pairs[index][1] = value.Format(time.DateTime)
				case date.Date:
					pairs[index][1] = value.In(time.UTC).Format(time.DateOnly)
				default:
					if field.Kind() == reflect.Bool {
						pairs[index][1] = strconv.FormatBool(field.Bool())
					} else {
						pairs[index][1] = dataLabel(record.Attributes, pair[1], "")
					}
				}
			}

			return pairs, nil
		}
	case func(context.Context, *Record) ([][2]string, error):
		if value == nil {
			panic("filament: GlobalSearchResultDetails takes pairs or a callback, not nil")
		}
		r.globalSearch.details = func(ctx context.Context, record *Record) ([][2]string, error) {
			return value(ctx, cloneValue(record).(*Record))
		}
	}

	return r
}

// GlobalSearchResultURL sets the destination. An empty URL excludes the record.
func (r *Resource[T]) GlobalSearchResultURL[V string | func(context.Context, *Record) (string, error)](destination V) *Resource[T] {
	r.globalSearch.url = globalSearchText(destination)

	return r
}

// WithoutGlobalSearchResultURL restores the view page with an edit page fallback.
func (r *Resource[T]) WithoutGlobalSearchResultURL() *Resource[T] {
	r.globalSearch.url = nil

	return r
}

func globalSearchText(setting any) func(context.Context, *Record) (string, error) {
	if text, ok := setting.(string); ok {
		return func(context.Context, *Record) (string, error) { return text, nil }
	}
	callback := setting.(func(context.Context, *Record) (string, error))
	if callback == nil {
		panic("filament: expected global search text or a callback, not nil")
	}

	return func(ctx context.Context, record *Record) (string, error) {
		return callback(ctx, cloneValue(record).(*Record))
	}
}

func (r *Resource[T]) prepareGlobalSearch(ctx context.Context) (*globalSearchResource, error) {
	// A nested resource only searches the parent of the current page, never every parent's records.
	if !r.globalSearch.enabled || r.parent != nil && !hasCurrentParent(ctx, r) {
		return nil, nil
	}
	if allowed, err := r.CanViewAny(ctx); err != nil || !allowed {
		return nil, err
	}
	list := r.listDefinition("")
	if list == nil {
		list = NewRecordList()
	}
	attributes, err := r.readableAttributes(ctx, r.tableOnly("", list))
	if err != nil {
		return nil, err
	}
	attributes, _, err = viewableWithoutRecord(ctx, attributes)
	if err != nil {
		return nil, err
	}
	fields, err := r.modelFields(ctx, attributes)
	if err != nil {
		return nil, err
	}

	// Only the scope and explicit projection come from the list, never its search configuration.
	matcher := NewRecordList().SplitSearchTerms(r.globalSearch.split)
	if r.globalSearch.attributes != nil {
		paths, err := r.globalSearch.attributes(ctx)
		if err != nil || len(paths) == 0 {
			return nil, err
		}
		matcher.Searchable(paths...)
	}
	read := listRead{describe: true, related: map[string]*relatedValue{}}
	for name, field := range fields {
		// A per-record grant on a related field cannot be evaluated in SQL.
		if field.related != nil && !field.attribute.checksView() {
			value := &relatedValue{name: name, field: field}
			value.correlate[T](newContext(ctx, nil), nil)
			read.related[name] = value
		}
	}
	selection := resolvedList{definition: matcher, fields: fields}
	if err := selection.resolveSearch(ctx, read); err != nil || !selection.search.enabled {
		return nil, err
	}
	// Keep collection targets in the correlated search, never in the result projection.
	maps.DeleteFunc(fields, func(_ string, field resourceField) bool {
		return field.related != nil && field.related.many
	})

	label := r.pluralLabel()
	if r.titleCaseModelLabel {
		label = str.Title(label)
	}

	return &globalSearchResource{slug: r.slug, label: label, sort: r.globalSearch.sort, results: func(term string) ([]globalSearchResult, error) {
		selection.options.Search = &term
		if err := selection.resolveSearchTerms(ctx); err != nil || len(selection.options.SearchWords) == 0 {
			return nil, err
		}

		return r.globalSearchResults(ctx, list, &selection)
	}}, nil
}

func (r *Resource[T]) globalSearchResults(ctx context.Context, list *RecordList, selection *resolvedList) ([]globalSearchResult, error) {
	source, err := r.tableQuery(newContext(ctx, nil), list, nil, PaginationModeSimple)
	if err != nil {
		return nil, err
	}
	query, err := selection.applySearch(ctx, source, r.key.Column)
	if err != nil {
		return nil, err
	}
	matches, err := query.OrderBy(r.key.Column).Limit(r.globalSearch.limit).Get(ctx)
	if err != nil {
		return nil, err
	}
	models := matches[:0]
	for index := range matches {
		allowed, err := r.CanView(ctx, &matches[index])
		if err != nil {
			return nil, err
		}
		if allowed {
			models = append(models, matches[index])
		}
	}
	records, err := r.dataRecords(ctx, models, selection.fields)
	if err != nil {
		return nil, err
	}
	visible, err := r.visibleGlobalSearchMatches(ctx, source, selection, records)
	if err != nil {
		return nil, err
	}

	var results []globalSearchResult
	for index, record := range records {
		if !visible[selectorKey(record.Key)] {
			continue
		}
		destination, err := r.globalSearchURL(ctx, &models[index], &record)
		if err != nil {
			return nil, err
		}
		if strings.TrimSpace(destination) == "" {
			continue
		}
		result := globalSearchResult{URL: destination, Details: []globalSearchDetail{}}
		if r.globalSearch.details != nil {
			pairs, err := r.globalSearch.details(ctx, &record)
			if err != nil {
				return nil, err
			}
			for _, pair := range pairs {
				if strings.TrimSpace(pair[1]) != "" {
					result.Details = append(result.Details, globalSearchDetail{Label: pair[0], Value: pair[1]})
				}
			}
		}
		if r.globalSearch.title == nil {
			result.Title = dataLabel(record.Attributes, r.titleAttribute, selectorKey(record.Key))
		} else {
			result.Title, err = r.globalSearch.title(ctx, &record)
			if err != nil {
				return nil, err
			}
		}
		results = append(results, result)
	}

	return results, nil
}

// A hidden attribute must neither reveal a match nor suppress a match on another field.
// Recheck only the bounded candidates, once per distinct set of readable targets.
func (r *Resource[T]) visibleGlobalSearchMatches(ctx context.Context, source *model.Builder[T], selection *resolvedList, records []Record) (map[string]bool, error) {
	type candidates struct {
		columns []string
		keys    []any
	}
	groups := map[string]*candidates{}
	matches := make(map[string]bool, len(records))
	targets := selection.search.global.columns
	for _, record := range records {
		var readable []string
		for _, name := range targets {
			if _, ok := record.Attributes[name]; ok || selection.search.related[name] != nil {
				readable = append(readable, name)
			}
		}
		if len(readable) == len(targets) {
			matches[selectorKey(record.Key)] = true
			continue
		}
		if len(readable) == 0 {
			continue
		}
		set := strings.Join(readable, "\x00")
		if groups[set] == nil {
			groups[set] = &candidates{columns: readable}
		}
		groups[set].keys = append(groups[set].keys, record.Key)
	}
	for _, group := range groups {
		recheck := *selection
		recheck.search.global.columns = group.columns
		query, err := recheck.applySearch(ctx, source.WhereIn(r.key.Column, group.keys), r.key.Column)
		if err != nil {
			return nil, err
		}
		keys, err := query.Limit(len(group.keys)).Pluck[string](ctx, r.key.Column)
		if err != nil {
			return nil, err
		}
		for _, key := range keys {
			matches[key] = true
		}
	}

	return matches, nil
}

func (r *Resource[T]) globalSearchURL(ctx context.Context, model *T, record *Record) (string, error) {
	panel, err := r.URL().targetPanel(ctx)
	if err != nil {
		return "", err
	}
	if r.globalSearch.url != nil {
		destination, err := r.globalSearch.url(ctx, record)
		if err != nil || strings.TrimSpace(destination) == "" {
			return "", err
		}
		request := memoOf(ctx).request
		parsed, err := request.URL.Parse(destination)
		if err != nil {
			return "", err
		}
		if parsed.Host != "" && !strings.EqualFold(parsed.Hostname(), request.Hostname()) {
			return destination, nil
		}
		page, key, parents, err := panel.globalSearchPage(ctx, path.Clean(parsed.Path))
		if err != nil || page == nil {
			return destination, err
		}
		if key != "" {
			// Only the matched model has passed the scoped query and record policy.
			if page.resource != r {
				return "", nil
			}
			if attribute := r.routeKeyAttribute(model); attribute != "" && record.Attributes[attribute] == nil {
				return "", nil
			}
			actual, err := resourceRouteKey(model, "")
			if errors.Is(err, errInvalidResourceRouteKey) {
				return "", nil
			}
			if err != nil || key != actual {
				return "", err
			}
		}
		if allowed, err := r.canOpenRecordPage(ctx, panel, model, panel.pageRouteName(page), key, parents, parsed.RawQuery); err != nil || !allowed {
			return "", err
		}

		return destination, nil
	}

	key := record.Key
	if attribute := r.routeKeyAttribute(model); attribute != "" {
		key = record.Attributes[attribute]
		if key == nil {
			return "", nil
		}
	}
	routeKey, err := resourceRouteKey(key, "")
	if errors.Is(err, errInvalidResourceRouteKey) {
		return "", nil
	}
	if err != nil {
		return "", err
	}
	parents, err := parentRouteKeys(ctx, r)
	if err != nil {
		return "", err
	}
	for _, name := range []string{"view", "edit"} {
		page := r.pages[name]
		if page == nil || !strings.Contains(page.slug, "{record}") {
			continue
		}
		allowed, err := r.canOpenRecordPage(ctx, panel, model, resourceRouteName(panel.id, r.slug, name), routeKey, parents, "")
		if err != nil {
			return "", err
		}
		if !allowed {
			continue
		}

		return r.URL().Page(name).Record(key).Absolute(false).Build(ctx)
	}
	if !r.HasPage("index") {
		return "", nil
	}

	// Without an accessible record page, open the record's dialog on the list.
	recordKey, err := keys.Model(record.Key)
	if err != nil {
		return "", err
	}
	for _, name := range []string{"view", "edit"} {
		if !r.hasRecordDialog(name) {
			continue
		}
		if name == "edit" {
			allowed, err := r.CanEdit(ctx, model)
			if err != nil {
				return "", err
			}
			if !allowed {
				continue
			}
		}
		query := url.Values{"tableAction": {name}, "tableActionRecord": {recordKey}}
		allowed, err := r.canOpenRecordPage(ctx, panel, model, resourceRouteName(panel.id, r.slug, "index"), "", parents, query.Encode())
		if err != nil {
			return "", err
		}
		if allowed {
			return r.URL().Query(query).Absolute(false).Build(ctx)
		}
	}

	return "", nil
}

// hasRecordDialog reports a row action with this key, at the top level or in
// a statically declared group, that opens from the URL.
func (r *Resource[T]) hasRecordDialog(name string) bool {
	if r.table == nil {
		return false
	}
	components := slices.Clone(r.table.recordActions)
	for len(components) > 0 {
		component := components[len(components)-1]
		components = components[:len(components)-1]
		if action, ok := component.(interface {
			actionComponent
			opensFromURL() bool
		}); ok && action.componentBase().key == name {
			return action.opensFromURL()
		}
		if _, group := component.(interface{ actionGroup() }); group {
			if children, fixed := component.(baseComponent).componentBase().schema.Value(); fixed && children != nil {
				components = append(components, children.components...)
			}
		}
	}

	return false
}

func (p *Panel) globalSearchPage(ctx context.Context, destination string) (*Page, string, map[string]string, error) {
	var matched *Page
	var key string
	var parents map[string]string
	var parameters int
	for _, page := range p.pages {
		route, err := url.PathUnescape(pageURL(p.requestPath(ctx), page))
		if err != nil {
			return nil, "", nil, err
		}
		names := routeParameter.FindAllStringSubmatch(route, -1)
		if len(names) == 0 {
			// A literal page takes precedence over a record route.
			if route == destination {
				return page, "", nil, nil
			}

			continue
		}
		// Each parameter, such as {record} or a nested resource's parent, matches one path segment.
		// Like the router, the page with the fewest parameters wins, such as a nested create page over a record.
		values := pagePathPattern(route).FindStringSubmatch(destination)
		if values == nil || matched != nil && parameters <= len(names) {
			continue
		}
		matched, key, parents, parameters = page, "", map[string]string{}, len(names)
		for index, name := range names {
			if name[1] == "record" {
				key = values[index+1]
			} else {
				parents[name[1]] = values[index+1]
			}
		}
	}

	return matched, key, parents, nil
}
