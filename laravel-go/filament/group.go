package filament

import (
	"cmp"
	"context"
	"errors"
	"maps"
	"reflect"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/numeric"
)

// RecordGroup identifies a group independently of the text shown in its heading.
type RecordGroup struct {
	ID          string  `json:"id"`
	Key         *string `json:"key"`
	Title       string  `json:"title"`
	Description *string `json:"description,omitzero"`
}

// Group orders a list by a readable attribute and describes each record's heading.
type Group struct {
	id, column                                   string
	label                                        func(context.Context) (string, error)
	collapsible, date, prefix, summariesInHeader bool
	key, title                                   func(context.Context, Record) (string, error)
	description                                  func(context.Context, Record, string) (string, error)
	order                                        any
	summaryKey                                   func(context.Context) (db.Expr, error)
}

// NewGroup uses the ID as the column unless Column overrides it.
func NewGroup(id string) *Group { return (&Group{prefix: true}).ID(id) }

// ID sets the name used to select the group.
func (g *Group) ID(id string) *Group {
	name := strings.TrimSpace(id)
	if _, err := strconv.ParseFloat(name, 64); name == "" || err == nil || strings.HasPrefix(id, "-") {
		panic("filament: expected a group identifier")
	}
	g.id = id

	return g
}

// GetID returns the selectable name.
func (g *Group) GetID() string { return g.id }

// Column groups by a different attribute, including a direct to-one relationship path.
func (g *Group) Column(column string) *Group { g.column = column; return g }

// WithoutColumn restores the ID as the column.
func (g *Group) WithoutColumn() *Group { g.column = ""; return g }

// GetColumn returns the attribute that supplies group values.
func (g *Group) GetColumn() string { return cmp.Or(g.column, g.id) }

// Label sets the choice label and default heading prefix.
func (g *Group) Label[V string | func(context.Context) (string, error)](label V) *Group {
	g.label = resourceSetting[string](label)

	return g
}

// WithoutLabel restores the label inferred from the ID.
func (g *Group) WithoutLabel() *Group { g.label = nil; return g }

// GetLabel resolves the label for this caller.
func (g *Group) GetLabel(ctx context.Context) (string, error) {
	if g.label != nil {
		return g.label(ctx)
	}
	name := g.id
	if index := strings.LastIndexByte(name, '.'); index >= 0 {
		name = name[:index]
	}

	return defaultLabel(name), nil
}

// Collapsible lets users collapse a group of rows.
func (g *Group) Collapsible(condition bool) *Group { g.collapsible = condition; return g }

// Date orders and groups timestamps by calendar day.
func (g *Group) Date(condition bool) *Group { g.date = condition; return g }

// SummariesInHeader shows each group's summaries in its header, aligned with
// the columns, instead of in a row after its records.
func (g *Group) SummariesInHeader(condition bool) *Group { g.summariesInHeader = condition; return g }

// TitlePrefixedWithLabel controls the label before each group title.
func (g *Group) TitlePrefixedWithLabel(condition bool) *Group { g.prefix = condition; return g }

// GetKeyFromRecordUsing overrides the stored value. A blank key represents null.
func (g *Group) GetKeyFromRecordUsing(callback func(context.Context, Record) (string, error)) *Group {
	g.key = callback

	return g
}

// WithoutGetKeyFromRecordUsing restores the key from the column.
func (g *Group) WithoutGetKeyFromRecordUsing() *Group { g.key = nil; return g }

// GetTitleFromRecordUsing overrides the displayed title without changing the key.
func (g *Group) GetTitleFromRecordUsing(callback func(context.Context, Record) (string, error)) *Group {
	g.title = callback

	return g
}

// WithoutGetTitleFromRecordUsing restores the title from the column.
func (g *Group) WithoutGetTitleFromRecordUsing() *Group { g.title = nil; return g }

// GetDescriptionFromRecordUsing adds a description below the resolved title.
func (g *Group) GetDescriptionFromRecordUsing(callback func(ctx context.Context, record Record, title string) (string, error)) *Group {
	g.description = callback

	return g
}

// WithoutGetDescriptionFromRecordUsing removes the description.
func (g *Group) WithoutGetDescriptionFromRecordUsing() *Group { g.description = nil; return g }

// OrderQueryUsing replaces the group order, before the list sort and key.
func (g *Group) OrderQueryUsing[T any](callback func(context.Context, *model.Builder[T], db.Direction) *model.Builder[T]) *Group {
	if callback == nil {
		panic("filament: OrderQueryUsing takes a callback, not nil")
	}
	g.order = callback

	return g
}

// GroupQueryUsing groups the summary query by the SQL expression key returns,
// such as db.Raw("lower(country)"), which must produce the same keys as
// [Group.GetKeyFromRecordUsing]. It reads the records' columns under the
// model's table name, and can't take arguments. Without it, a group with a
// custom key has no summaries.
func (g *Group) GroupQueryUsing(key func(context.Context) (db.Expr, error)) *Group {
	if key == nil {
		panic("filament: GroupQueryUsing takes a callback, not nil")
	}
	g.summaryKey = key

	return g
}

// WithoutOrderQueryUsing restores ordering by the grouping column.
func (g *Group) WithoutOrderQueryUsing() *Group { g.order = nil; return g }

func (g *Group) describe(ctx context.Context, record Record, options []SelectOption) (*RecordGroup, error) {
	value := displayValue(reflect.ValueOf(record.Attributes[g.GetColumn()]))
	group := &RecordGroup{ID: g.id}
	keyValue := value
	var err error
	if g.key != nil {
		keyValue, err = g.key(ctx, record)
		if err != nil {
			return nil, err
		}
	}
	key, err := g.format(ctx, keyValue, false)
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(key) != "" {
		group.Key = &key
	}
	if g.title != nil {
		group.Title, err = g.title(ctx, record)
	} else {
		if stored := reflect.ValueOf(value); keys.IsScalar(stored.Kind()) || stored.Kind() == reflect.Bool {
			for _, option := range options {
				if option.Value == keys.String(stored) {
					value = option.Key()
					break
				}
			}
		}
		group.Title, err = g.format(ctx, value, true)
	}
	if err != nil {
		return nil, err
	}
	if g.description != nil {
		description, err := g.description(ctx, record, group.Title)
		if err != nil {
			return nil, err
		}
		if description != "" {
			group.Description = &description
		}
	}

	return group, nil
}

func (g *Group) format(ctx context.Context, value any, title bool) (string, error) {
	if value == nil {
		return "", nil
	}
	if title {
		switch label := value.(type) {
		case HasLabelContext:
			return label.LabelContext(ctx), nil
		case HasLabel:
			return label.Label(), nil
		}
	}
	if day, ok := value.(date.Date); ok {
		value = day.In(time.UTC)
	}
	if g.date {
		if text, ok := value.(string); ok && strings.TrimSpace(text) == "" {
			return "", nil
		}
		moment, ok := parseDate(value)
		if !ok {
			return "", errors.New("filament: expected a date or timestamp for grouping")
		}
		if !title {
			return moment.Format(time.DateOnly), nil
		}

		return shortDate(ctx, moment, ""), nil
	}
	switch typed := value.(type) {
	case time.Time:
		return typed.Format(time.DateTime), nil
	case numeric.Decimal:
		return typed.String(), nil
	}
	stored := reflect.ValueOf(value)
	switch stored.Kind() {
	case reflect.Bool:
		if stored.Bool() {
			return "1", nil
		}

		return "0", nil
	case reflect.Float32, reflect.Float64:
		return strconv.FormatFloat(stored.Float(), 'f', -1, stored.Type().Bits()), nil
	}
	if keys.IsScalar(stored.Kind()) {
		return keys.String(stored), nil
	}

	return "", errors.New("filament: expected a scalar group value, date or nil")
}

// parseDate reads a timestamp, or a date or timestamp as database text.
func parseDate(value any) (time.Time, bool) {
	switch typed := value.(type) {
	case time.Time:
		return typed, true
	case string:
		for _, layout := range []string{time.DateOnly, time.DateTime, time.RFC3339Nano} {
			if moment, err := time.Parse(layout, typed); err == nil {
				return moment, true
			}
		}
	}

	return time.Time{}, false
}

// Only the active group adds a read input. It never extends the output selection.
func (s *resolvedList) groupInputs(fields map[string]resourceField) map[string]resourceField {
	if s.grouping == nil {
		return fields
	}
	fields = maps.Clone(fields)
	fields[s.grouping.GetColumn()] = s.groupField

	return fields
}

// Keep private column requirements and extra provider values out of callbacks.
func (s *resolvedList) groupRecord(row Record) Record {
	column := s.grouping.GetColumn()
	input := Record{Key: row.Key, Attributes: maps.Clone(row.Attributes)}
	maps.DeleteFunc(input.Attributes, func(name string, _ any) bool {
		_, visible := s.fields[name]

		return !visible && name != column
	})

	return input
}

func (s *resolvedList) describeGroups(ctx context.Context, rows []Record, output map[string]resourceField) error {
	if s.grouping == nil {
		return nil
	}
	column := s.grouping.GetColumn()
	options := s.groupField.attribute.displayOptions(s.groupField.columnType)
	for index, row := range rows {
		group, err := s.grouping.describe(ctx, s.groupRecord(row), options)
		if err != nil {
			return err
		}
		rows[index].Group = group
		if _, public := output[column]; !public {
			delete(row.Attributes, column)
		}
	}

	return nil
}

// shortDate writes a date such as "Jan 2, 2006" with the locale's short
// month, followed by the moment in the time layout.
func shortDate(ctx context.Context, moment time.Time, timeLayout string) string {
	key := "filament::dates.standalone_short_months." + strconv.Itoa(int(moment.Month()))
	month := lang.Get(ctx, key)
	if month == key {
		month = moment.Format("Jan")
	}

	return month + moment.Format(" 2, 2006"+timeLayout)
}
