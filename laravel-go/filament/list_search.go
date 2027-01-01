package filament

import (
	"context"
	"encoding/csv"
	"errors"
	"maps"
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

const maxSearchTermLength = 1000

type searchQuery[T any] = func(ctx context.Context, query *model.Builder[T], search string) *model.Builder[T]

type searchTargets struct {
	columns []string
	queries []searchAlternative
}

type searchAlternative struct {
	column string
	query  any
}

type listSearch struct {
	enabled         bool
	global          searchTargets
	individual      map[string]searchTargets
	related         map[string]*relatedValue
	split           func(context.Context) (bool, error)
	splitIndividual map[string]func(context.Context) (bool, error)
	using           any
}

func (s *resolvedList) resolveSearch(ctx context.Context, read listRead) error {
	options := &s.options
	options.SearchColumns, options.SearchWords, options.ColumnSearchWords = nil, nil, nil
	if read.table == nil && !read.describe && options.Search == nil && len(options.ColumnSearches) == 0 {
		return nil
	}
	search := &s.search
	search.individual = map[string]searchTargets{}
	if read.table != nil && !read.sourceList {
		if err := read.table.searchTargets(ctx, search, read); err != nil {
			return err
		}
	} else if err := s.definition.searchTargets(ctx, search, s.fields, read); err != nil {
		return err
	}
	if read.sourceList && read.table != nil {
		bindings := map[string]bool{}
		for binding := range read.table.bindings {
			bindings[binding.name] = true
		}
		maps.DeleteFunc(search.individual, func(name string, _ searchTargets) bool { return !bindings[name] })
		for _, column := range read.table.columns {
			settings := column.columnBase()
			name, requested := settings.name, settings.search
			if requested.enabled == nil || read.denied[name] || read.hiddenColumns[name] {
				continue
			}
			enabled, err := requested.enabled(ctx)
			if err != nil {
				return err
			}
			if !enabled {
				delete(search.individual, name)
				search.global.columns = slices.DeleteFunc(search.global.columns, func(target string) bool { return target == name })

				continue
			}
			if len(requested.columns) != 0 || requested.global && !slices.Contains(search.global.columns, name) {
				return errors.New("filament: unsupported data source column search")
			}
			if _, ok := search.individual[name]; requested.individual && !ok {
				return errors.New("filament: unsupported individual data source search")
			}
		}
		search.enabled = len(search.global.columns) != 0
		if enabled := read.table.search.enabled; enabled != nil {
			if *enabled && !search.enabled {
				return errors.New("filament: the data source does not support global search")
			}
			search.enabled = *enabled
		}
	}
	options.SearchColumns = slices.Clone(search.global.columns)

	return s.resolveSearchTerms(ctx)
}

func (s *resolvedList) resolveSearchTerms(ctx context.Context) error {
	options, search := &s.options, &s.search
	if options.Search == nil && len(options.ColumnSearches) == 0 {
		return nil
	}
	split := true
	var err error
	if search.split != nil {
		split, err = search.split(ctx)
		if err != nil {
			return err
		}
	}
	if options.Search != nil {
		if !search.enabled || !validSearchTerm(*options.Search) {
			return InvalidSelection("search")
		}
		term := strings.TrimFunc(*options.Search, searchSpace)
		options.Search = nil
		if term != "" {
			options.Search = &term
			options.SearchWords = searchWords(term, split)
		}
	}
	requested := options.ColumnSearches
	options.ColumnSearches = map[string]string{}
	options.ColumnSearchWords = map[string][]string{}
	for _, name := range slices.Sorted(maps.Keys(requested)) {
		if _, allowed := search.individual[name]; !allowed || !validSearchTerm(requested[name]) {
			return InvalidSelection("columnSearches." + name)
		}
		term := strings.TrimFunc(requested[name], searchSpace)
		if term == "" {
			continue
		}
		individual := split
		if override := search.splitIndividual[name]; override != nil {
			individual, err = override(ctx)
			if err != nil {
				return err
			}
		}
		options.ColumnSearches[name] = term
		options.ColumnSearchWords[name] = searchWords(term, individual)
	}

	return nil
}

func (r *RecordList) searchTargets(ctx context.Context, search *listSearch, fields map[string]resourceField, read listRead) error {
	search.related = read.related
	available := func(name string) bool {
		field, ok := fields[name]

		return ok && !read.hiddenColumns[name] && (field.related == nil && !strings.Contains(name, ".") || read.related[name] != nil)
	}
	for _, name := range r.individual {
		if available(name) {
			search.individual[name] = searchTargets{columns: []string{name}}
		}
	}
	columns := r.searchable
	if columns == nil {
		columns = orderedFields(fields)
	}
	for _, name := range columns {
		if !available(name) || read.searchable != nil && !slices.Contains(read.searchable, name) {
			continue
		}
		if r.searchable == nil || read.sourceList && fields[name].attribute.searchable != nil {
			searchable, err := fields[name].attribute.IsSearchable(ctx)
			if err != nil {
				return err
			}
			if !searchable {
				continue
			}
		}
		search.global.columns = append(search.global.columns, name)
	}
	search.enabled = len(search.global.columns) > 0
	search.split, search.using = r.splitSearchTerms, r.searchUsing

	return nil
}

func columnSearches(input any) (map[string]string, error) {
	values, ok := input.(map[string]any)
	if !ok {
		return nil, InvalidSelection("columnSearches")
	}
	terms := make(map[string]string, len(values))
	for name, value := range values {
		term, ok := value.(string)
		if !ok {
			return nil, InvalidSelection("columnSearches." + name)
		}
		terms[name] = term
	}

	return terms, nil
}

func validSearchTerm(term string) bool {
	return utf8.ValidString(term) && !strings.ContainsRune(term, 0) && utf8.RuneCountInString(term) <= maxSearchTermLength
}

func searchSpace(character rune) bool {
	return unicode.IsSpace(character) || character == '\u3164' || character == '\u1160'
}

func searchWords(term string, split bool) []string {
	if !split {
		return []string{term}
	}
	// Space-delimited CSV keeps double-quoted phrases together.
	reader := csv.NewReader(strings.NewReader(strings.Join(strings.FieldsFunc(term, searchSpace), " ")))
	reader.Comma, reader.LazyQuotes = ' ', true
	words, err := reader.Read()
	words = slices.DeleteFunc(words, func(word string) bool { return strings.TrimSpace(word) == "" })
	if err != nil || len(words) > 50 {
		return []string{term}
	}

	return words
}

var postgresSearchEscape = strings.NewReplacer(`\`, `\\`, `%`, `\%`, `_`, `\_`)

func (s *resolvedList) applySearch[T any](ctx context.Context, query *model.Builder[T], key string) (*model.Builder[T], error) {
	if s.options.Search == nil && len(s.options.ColumnSearches) == 0 {
		return query, nil
	}
	postgres := db.From(ctx).Dialect() == db.Postgres
	source := query
	match := func(words []string, targets searchTargets) error {
		var columns []string
		var related []*relatedValue
		for _, name := range targets.columns {
			if target := s.search.related[name]; target != nil {
				related = append(related, target)
			} else {
				columns = append(columns, name)
			}
		}
		var sourceSQL string
		if len(targets.queries) > 0 {
			var err error
			sourceSQL, _, err = source.Reorder().Select(key).ToSQL(ctx)
			if err != nil {
				return err
			}
		}
		for _, word := range words {
			var alternatives []*db.Query
			var exists []*db.Query
			for _, target := range related {
				column := target.field.Column
				matches, err := target.query()
				if err != nil {
					return err
				}
				// A pivot value is matched on each link, like a related column.
				aggregate := target.operation != "" && target.operation != "pivot"
				if aggregate {
					value, err := target.scalar()
					if err != nil {
						return err
					}
					// Project first so a count of zero is searchable even without a related row.
					column = "filament_value"
					// tenantquery:allow db.TableSub: Search the scoped parent query and its authorized aggregate.
					matches = db.TableSub(source.Reorder().Select(key).SelectSub(value, column), "filament_matches")
				}
				if postgres {
					matches = matches.WhereLike(column, "%"+postgresSearchEscape.Replace(word)+"%", false)
				} else {
					matches = matches.WhereContains(column, word)
				}
				if !aggregate {
					exists = append(exists, matches.SelectRaw("1"))
				} else {
					alternatives = append(alternatives, matches.Select(key))
				}
			}
			for _, alternative := range targets.queries {
				modify, ok := alternative.query.(searchQuery[T])
				if !ok {
					return errors.New("filament: a search query must use the list model")
				}
				matches := source.Scope(func(builder *model.Builder[T]) *model.Builder[T] {
					return modify(ctx, builder, word)
				}).Reorder().Select(key)
				// Scope appends predicates. Compare SQL only: inherited time bindings can change on each read.
				sql, _, err := matches.ToSQL(ctx)
				if err != nil {
					return err
				}
				if sql != sourceSQL {
					alternatives = append(alternatives, matches)
				}
			}
			query = query.WhereGroup(func(group *model.Builder[T]) *model.Builder[T] {
				// On PostgreSQL only WhereLike casts non-text columns to text.
				if postgres {
					pattern := "%" + postgresSearchEscape.Replace(word) + "%"
					for _, name := range columns {
						group = group.OrWhereLike(name, pattern, false)
					}
				} else {
					for _, name := range columns {
						group = group.OrWhereGroup(func(match *model.Builder[T]) *model.Builder[T] {
							return match.WhereContains(name, word)
						})
					}
				}
				for _, matches := range exists {
					group = group.OrWhereGroup(func(match *model.Builder[T]) *model.Builder[T] {
						return match.WhereExists(matches)
					})
				}
				for _, matches := range alternatives {
					group = group.OrWhereGroup(func(match *model.Builder[T]) *model.Builder[T] {
						return match.WhereIn(key, matches)
					})
				}

				return group
			})
		}

		return nil
	}
	for _, name := range slices.Sorted(maps.Keys(s.options.ColumnSearchWords)) {
		if err := match(s.options.ColumnSearchWords[name], s.search.individual[name]); err != nil {
			return query, err
		}
	}
	if s.options.Search != nil && s.search.using != nil {
		err := match([]string{*s.options.Search}, searchTargets{queries: []searchAlternative{{query: s.search.using}}})

		return query, err
	}
	err := match(s.options.SearchWords, s.search.global)

	return query, err
}
