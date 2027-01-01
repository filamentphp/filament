package filament

import (
	"context"
	"crypto/sha256"
	"database/sql/driver"
	"encoding/hex"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"reflect"
	"slices"

	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
)

// PaginationMode determines how a list locates a page and whether it counts matches.
type PaginationMode string

const (
	// PaginationModeDefault counts matches and pages by number.
	PaginationModeDefault PaginationMode = ""
	// PaginationModeSimple pages by number without counting matches.
	PaginationModeSimple PaginationMode = "simple"
	// PaginationModeCursor pages by position in the ordered list.
	PaginationModeCursor PaginationMode = "cursor"
)

// RecordPaginator lets a Records callback return different Laravel paginators
// depending on the resolved pagination mode.
type RecordPaginator interface {
	Items() []Record
	HasMorePages() bool
	PerPage() int
}

type recordProvider[O any] interface {
	func(*Context, O) ([]Record, error) |
		func(*Context, O) (*pagination.Paginator[Record], error) |
		func(*Context, O) (*pagination.SimplePaginator[Record], error) |
		func(*Context, O) (*pagination.CursorPaginator[Record], error) |
		func(*Context, O) (RecordPaginator, error)
}

// RecordPage exposes only the navigation supported by the selected mode.
type RecordPage struct {
	total     int
	items     []Record
	selection *resolvedList
}

// Items returns the requested records in display order.
func (p *RecordPage) Items() []Record { return p.items }

// PerPage returns the requested page size.
func (p *RecordPage) PerPage() int { return p.selection.options.PerPage }

// Total reports the number of matches when the list counted them.
func (p *RecordPage) Total() (int, bool) { return p.total, p.selection.mode == PaginationModeDefault }

// CurrentPage reports the one-based page number unless the list uses cursors.
func (p *RecordPage) CurrentPage() (int, bool) {
	if p.selection.mode == PaginationModeCursor {
		return 0, false
	}

	return p.selection.options.Page, true
}

// HasMorePages reports whether another page follows in display order.
func (p *RecordPage) HasMorePages() bool {
	if p.selection.mode == PaginationModeCursor {
		return p.selection.nextCursor != nil
	}

	return p.selection.hasMore
}

// PreviousCursor returns the preceding position, or nil when unavailable.
func (p *RecordPage) PreviousCursor() *string { return p.selection.previousCursor }

// NextCursor returns the following position, or nil when unavailable.
func (p *RecordPage) NextCursor() *string { return p.selection.nextCursor }

func countedPage(page *pagination.Paginator[Record], selection *resolvedList) *RecordPage {
	selection.hasMore = page.HasMorePages()
	return &RecordPage{page.Total(), page.Items(), selection}
}

func (p *RecordPage) metadata() map[string]any {
	selection := p.selection
	meta := map[string]any{"perPage": selection.options.PerPage}
	switch selection.mode {
	case PaginationModeCursor:
		meta["previousCursor"], meta["nextCursor"] = selection.previousCursor, selection.nextCursor
	case PaginationModeSimple:
		meta["page"], meta["hasMore"] = selection.options.Page, selection.hasMore
	default:
		meta["page"], meta["total"] = selection.options.Page, p.total
	}

	return meta
}

type cursorPosition struct {
	Scope  string
	Key    jsontext.Value
	Link   string
	Value  jsontext.Value
	Before bool
	Native string
}

func (s *resolvedList) resolveCursor(ctx context.Context, source any) error {
	if s.mode != PaginationModeCursor {
		return nil
	}
	var tenantIdentity any
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok {
		tenantIdentity = tenant.key
	}
	if s.cursorColumn != s.options.Sort {
		source = []any{source, s.cursorColumn}
	}
	identity, err := json.Marshal([]any{
		source, newContext(ctx, nil).PanelID(), tenantIdentity, auth.ID(ctx),
		s.options.List, s.options.Sort, s.options.Direction, s.options.PerPage,
		s.options.Filters, s.options.Search, s.options.ColumnSearches,
	}, json.Deterministic(true))
	if err != nil {
		return err
	}
	digest := sha256.Sum256(identity)
	s.cursorScope = hex.EncodeToString(digest[:])
	if s.options.Cursor == "" {
		return nil
	}
	position, err := crypt.Decrypt[cursorPosition](ctx, s.options.Cursor)
	if err != nil || position.Scope != s.cursorScope || len(position.Key) == 0 && position.Native == "" {
		return InvalidSelection("cursor")
	}
	s.position = position

	return nil
}

func (s *resolvedList) protectCursor(ctx context.Context, position cursorPosition, before bool) (*string, error) {
	position.Scope, position.Before = s.cursorScope, before
	token, err := crypt.Encrypt(ctx, position)

	return &token, err
}

// Decode into the model's field type so a route key such as "project-42"
// is compared as an integer and large integers retain their precision.
func cursorBinding[T any](field db.Field, encoded jsontext.Value) (any, error) {
	target := reflect.New(reflect.TypeFor[T]().FieldByIndex(field.Index).Type)
	if err := json.Unmarshal(encoded, target.Interface()); err != nil {
		return nil, InvalidSelection("cursor")
	}
	value := displayValue(target.Elem())
	if nullable, ok := value.(driver.Valuer); ok {
		return nullable.Value()
	}

	return value, nil
}

func (s *resolvedList) cursorRanges[T any](ctx context.Context, query *model.Builder[T], key string) ([]*model.Builder[T], error) {
	ranges := []*model.Builder[T]{query}
	if len(s.position.Key) != 0 {
		field, _ := modelKey[T]()
		boundary, err := cursorBinding[T](field, s.position.Key)
		if err != nil {
			return nil, err
		}
		descending := (s.options.Direction == "desc") != s.position.Before
		operator := ">"
		if descending {
			operator = "<"
		}
		sort := s.cursorColumn
		var value any
		if sort == "" || sort == key {
			ranges[0] = query.Scope(func(branch *model.Builder[T]) *model.Builder[T] {
				return branch.Where(key, operator, boundary)
			})
		} else {
			for _, field := range db.Fields(reflect.TypeFor[T]()) {
				if field.Column == sort {
					value, err = cursorBinding[T](field, s.position.Value)
					if err != nil {
						return nil, err
					}

					break
				}
			}
			// Separate index ranges avoid scanning earlier sort values for an OR.
			ranges[0] = query.Scope(func(branch *model.Builder[T]) *model.Builder[T] {
				return branch.WhereEq(sort, value).Where(key, operator, boundary)
			})
			// On() can override the request connection. Compile, without executing,
			// a condition against the model builder to get its actual null order.
			var nullsLast bool
			probe := query.Select(key).WhereGroupOn(func(connection *db.DB, group *db.Query) *db.Query {
				nullsLast = (connection.Dialect() == db.Postgres) != descending

				return group
			})
			if _, _, err := query.WhereExists(probe).ToSQL(ctx); err != nil {
				return nil, err
			}
			if value != nil {
				ranges = append(ranges, query.Scope(func(branch *model.Builder[T]) *model.Builder[T] {
					return branch.Where(sort, operator, value)
				}))
				if nullsLast {
					ranges = append(ranges, query.Scope(func(branch *model.Builder[T]) *model.Builder[T] {
						return branch.WhereNull(sort)
					}))
				}
			} else if !nullsLast {
				ranges = append(ranges, query.Scope(func(branch *model.Builder[T]) *model.Builder[T] {
					return branch.WhereNotNull(sort)
				}))
			}
		}
		if s.links != nil {
			// The rest of this record's links precede the next record, even on a backward seek.
			same := query.WhereEq(key, boundary).Where("filament_links.filament_link_key", operator, s.position.Link)
			if sort != "" && sort != key {
				same = same.WhereEq(sort, value)
			}
			ranges = slices.Insert(ranges, 0, same)
		}
	}

	return ranges, nil
}

func (s *resolvedList) loadUncounted[T, R any](ctx context.Context, query *model.Builder[T], key string, load func(*model.Builder[T]) ([]R, error)) ([]R, error) {
	ranges, err := s.cursorRanges(ctx, query, key)
	if err != nil {
		return nil, err
	}
	if s.mode == PaginationModeSimple {
		ranges[0] = query.Offset((s.options.Page - 1) * s.options.PerPage)
	}
	limit := s.options.PerPage + 1
	var rows []R
	for _, bounded := range ranges {
		matches, err := load(bounded.Limit(limit - len(rows)))
		if err != nil {
			return nil, err
		}
		rows = append(rows, matches...)
		if len(rows) >= limit {
			break
		}
	}

	return rows, nil
}

func (s *resolvedList) positions[T any](models []T, key db.Field) ([]cursorPosition, error) {
	if s.mode != PaginationModeCursor {
		return nil, nil
	}
	positions := make([]cursorPosition, len(models))
	for index, record := range models {
		value := reflect.ValueOf(record)
		identity, err := json.Marshal(key.Value(value).Interface())
		if err != nil {
			return nil, err
		}
		positions[index].Key = identity
		if sort := s.cursorColumn; sort != "" && sort != key.Column {
			for _, field := range db.Fields(reflect.TypeFor[T]()) {
				if field.Column == sort {
					encoded, err := json.Marshal(displayValue(field.Value(value)))
					if err != nil {
						return nil, err
					}
					positions[index].Value = encoded
				}
			}
		}
	}

	return positions, nil
}

func (s *resolvedList) finishPage(ctx context.Context, rows []Record, positions []cursorPosition) (*RecordPage, error) {
	s.hasMore = len(rows) > s.options.PerPage
	if s.hasMore {
		rows = rows[:s.options.PerPage]
		positions = positions[:min(len(positions), s.options.PerPage)]
		if s.links != nil {
			s.linkKeys = s.linkKeys[:s.options.PerPage]
		}
	}
	if s.mode == PaginationModeCursor && len(rows) > 0 {
		if s.position.Before {
			slices.Reverse(rows)
			slices.Reverse(positions)
			slices.Reverse(s.linkKeys)
		}
		var err error
		if s.position.Before && s.hasMore || !s.position.Before && s.options.Cursor != "" {
			s.previousCursor, err = s.protectCursor(ctx, positions[0], true)
			if err != nil {
				return nil, err
			}
		}
		if !s.position.Before && s.hasMore || s.position.Before && s.options.Cursor != "" {
			s.nextCursor, err = s.protectCursor(ctx, positions[len(positions)-1], false)
			if err != nil {
				return nil, err
			}
		}
	}

	return &RecordPage{items: rows, selection: s}, nil
}

func uncountedModels[T any](ctx context.Context, query *model.Builder[T], key db.Field, selection *resolvedList, output map[string]resourceField, resource *Resource[T]) (*RecordPage, error) {
	fields := selection.groupInputs(output)
	models, err := selection.loadUncounted(ctx, query, key.Column, func(bounded *model.Builder[T]) ([]T, error) {
		if resource != nil && resource.version == nil && !checksRecords(fields) {
			columns := readColumns(key.Column, fields)
			if sort := selection.cursorColumn; sort != "" && !slices.Contains(columns, sort) {
				columns = append(columns, sort)
			}

			return bounded.Select(columns...).Get[T](ctx)
		}

		return bounded.Get(ctx)
	})
	if err != nil {
		return nil, err
	}
	positions, err := selection.positions(models, key)
	if err != nil {
		return nil, err
	}
	rows, err := projectModels(ctx, models, key, selection, output, resource)
	if err != nil {
		return nil, err
	}

	return selection.finishPage(ctx, rows, positions)
}

func projectModels[T any](ctx context.Context, models []T, key db.Field, selection *resolvedList, output map[string]resourceField, resource *Resource[T]) ([]Record, error) {
	fields := selection.groupInputs(output)
	rows := make([]Record, len(models))
	var err error
	for index, record := range models {
		rows[index], err = selection.projectRow(ctx, record, key, fields, resource)
		if err == nil && resource != nil {
			rows[index].ReadIdentifier, err = resource.readIdentifier(ctx, &record)
		}
		if err != nil {
			return nil, err
		}
	}
	if err := loadRelated(ctx, models, rows, fields); err != nil {
		return nil, err
	}

	return rows, selection.describeGroups(ctx, rows, output)
}

func loadRecords[O any, F recordProvider[O]](ctx *Context, options O, load F) ([]Record, RecordPaginator, error) {
	var page RecordPaginator
	var err error
	switch callback := any(load).(type) {
	case func(*Context, O) ([]Record, error):
		rows, err := callback(ctx, options)
		return rows, nil, err
	case func(*Context, O) (*pagination.Paginator[Record], error):
		page, err = callback(ctx, options)
	case func(*Context, O) (*pagination.SimplePaginator[Record], error):
		page, err = callback(ctx, options)
	case func(*Context, O) (*pagination.CursorPaginator[Record], error):
		page, err = callback(ctx, options)
	case func(*Context, O) (RecordPaginator, error):
		page, err = callback(ctx, options)
	}
	if err != nil {
		return nil, nil, err
	}
	if nilResourceDefinition(page) {
		return nil, nil, errors.New("filament: expected a paginator, not nil")
	}

	return page.Items(), page, nil
}

func customPage(ctx context.Context, selection *resolvedList, result RecordPaginator) (*RecordPage, error) {
	switch page := result.(type) {
	case *pagination.Paginator[Record]:
		if selection.mode != PaginationModeDefault {
			break
		}

		return countedPage(page, selection), nil
	case *pagination.SimplePaginator[Record]:
		if selection.mode != PaginationModeSimple {
			break
		}
		selection.hasMore = page.HasMorePages()

		return &RecordPage{items: page.Items(), selection: selection}, nil
	case *pagination.CursorPaginator[Record]:
		if selection.mode != PaginationModeCursor {
			break
		}
		selection.hasMore = page.HasMorePages()
		var err error
		if cursor := page.PreviousCursor(); !cursor.IsZero() {
			selection.previousCursor, err = selection.protectCursor(ctx, cursorPosition{Native: cursor.String()}, true)
		}
		if err != nil {
			return nil, err
		}
		if cursor := page.NextCursor(); !cursor.IsZero() {
			selection.nextCursor, err = selection.protectCursor(ctx, cursorPosition{Native: cursor.String()}, false)
		}

		return &RecordPage{items: page.Items(), selection: selection}, err
	}

	return nil, errors.New("filament: return a paginator matching the pagination mode")
}
