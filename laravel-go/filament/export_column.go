package filament

import (
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/str"
)

// ExportColumn describes one named or calculated value in an export.
type ExportColumn struct {
	name                               string
	attribute                          *Attribute
	label                              Prop[string]
	hidden, visible, enabled, distinct Prop[bool]
	preventFormulaInjection            Prop[bool]
	state, fallback                    Prop[any]
	aggregate                          *columnAggregate
	separator, prefix, suffix          Prop[string]
	format                             func(*Context, any) (any, error)
	limit, words                       exportLimit
	asJSON                             bool
}

type exportLimit struct {
	size Prop[int]
	end  Prop[string]
}

// NewExportColumn starts a column with a heading derived from its name.
func NewExportColumn(name string) *ExportColumn {
	if strings.TrimSpace(name) == "" {
		panic("filament: an export column needs a name")
	}

	return (&ExportColumn{name: name, visible: fixed(true), enabled: fixed(true), preventFormulaInjection: fixed(true)}).WithoutLabel()
}

// NewExportColumnFromAttribute uses the attribute's label, options and read permissions.
func NewExportColumnFromAttribute(attributeCase HasAttribute) *ExportColumn {
	attribute := NewAttributeFromAttribute(attributeCase)
	column := NewExportColumn(attribute.name)
	column.attribute = attribute
	if attribute.label != nil {
		column.label = *attribute.label
	}

	return column
}

// Name returns the column's key in the export form.
func (c *ExportColumn) Name() string { return c.name }

// AttributeCase returns the attribute case used to build this column, if any.
func (c *ExportColumn) AttributeCase() HasAttribute {
	if c.attribute == nil {
		return nil
	}

	return c.attribute.attributeCase
}

// Label sets the initial heading in the export form.
func (c *ExportColumn) Label[V textSetting](label V) *ExportColumn {
	c.label = NewProp[string](label)
	return c
}

// WithoutLabel derives the heading from the column name.
func (c *ExportColumn) WithoutLabel() *ExportColumn {
	c.label = fixed(defaultLabel(str.BeforeLast(c.name, ".")))
	return c
}

// GetLabel resolves the heading before any user edits.
func (c *ExportColumn) GetLabel(ctx *Context) (string, error) { return c.label.Resolve(ctx) }

// Hidden excludes the column from both the picker and the file.
func (c *ExportColumn) Hidden[V bool | func(*Context) (bool, error)](hidden V) *ExportColumn {
	c.hidden = NewProp[bool](hidden)
	return c
}

// Visible makes the column available when the condition holds and Hidden is false.
func (c *ExportColumn) Visible[V bool | func(*Context) (bool, error)](visible V) *ExportColumn {
	c.visible = NewProp[bool](visible)
	return c
}

// IsVisible checks Hidden before evaluating Visible.
func (c *ExportColumn) IsVisible(ctx *Context) (bool, error) {
	if hidden, err := c.hidden.Resolve(ctx); err != nil || hidden {
		return false, err
	}

	return c.visible.Resolve(ctx)
}

// EnabledByDefault sets the initial checkbox state without hiding the column.
func (c *ExportColumn) EnabledByDefault[V bool | func(*Context) (bool, error)](enabled V) *ExportColumn {
	c.enabled = NewProp[bool](enabled)
	return c
}

// IsEnabledByDefault reports the column's default regardless of table visibility.
func (c *ExportColumn) IsEnabledByDefault(ctx *Context) (bool, error) { return c.enabled.Resolve(ctx) }

// PreventFormulaInjection protects formula-like CSV values by default. Headings are always protected.
func (c *ExportColumn) PreventFormulaInjection[V bool | func(*Context) (bool, error)](condition V) *ExportColumn {
	c.preventFormulaInjection = NewProp[bool](condition)
	return c
}

// ShouldPreventFormulaInjection resolves CSV protection for the current record.
func (c *ExportColumn) ShouldPreventFormulaInjection(ctx *Context) (bool, error) {
	return c.preventFormulaInjection.Resolve(ctx)
}

// State supplies a fixed or calculated value instead of reading the record or an aggregate.
func (c *ExportColumn) State(state any) *ExportColumn {
	c.aggregate = nil
	c.state = exportState(state)

	return c
}

// WithoutState removes the custom value.
func (c *ExportColumn) WithoutState() *ExportColumn { c.state = Prop[any]{}; return c }

// Default supplies a fallback when the value is blank.
func (c *ExportColumn) Default(value any) *ExportColumn {
	c.fallback = exportState(value)
	return c
}

// WithoutDefault removes the fallback for blank values.
func (c *ExportColumn) WithoutDefault() *ExportColumn { c.fallback = Prop[any]{}; return c }

// Separator splits a string into list items before formatting.
func (c *ExportColumn) Separator[V aggregateName](separator V) *ExportColumn {
	c.separator = NewProp[string](separator)
	return c
}

// WithoutSeparator keeps strings intact.
func (c *ExportColumn) WithoutSeparator() *ExportColumn { return c.Separator("") }

// DistinctList removes duplicate values before formatting each item.
func (c *ExportColumn) DistinctList[V bool | func(*Context) (bool, error)](distinct V) *ExportColumn {
	c.distinct = NewProp[bool](distinct)
	return c
}

// ListAsJSON writes lists as JSON arrays instead of comma-separated text.
func (c *ExportColumn) ListAsJSON(enabled bool) *ExportColumn { c.asJSON = enabled; return c }

// FormatStateUsing formats each value in place of the attribute's option labels.
func (c *ExportColumn) FormatStateUsing[V any](format func(*Context, any) (V, error)) *ExportColumn {
	if format == nil {
		panic("filament: use WithoutFormatStateUsing to remove the formatter")
	}
	c.format = func(ctx *Context, state any) (any, error) { return format(ctx, state) }

	return c
}

// WithoutFormatStateUsing removes the custom formatter.
func (c *ExportColumn) WithoutFormatStateUsing() *ExportColumn { c.format = nil; return c }

// Limit truncates each formatted value to the given length.
func (c *ExportColumn) Limit[V int | func(*Context) (int, error)](length V) *ExportColumn {
	c.limit = exportLimit{NewProp[int](length), fixed("...")}
	return c
}

// LimitEnd replaces the default "..." appended by Limit.
func (c *ExportColumn) LimitEnd[V aggregateName](end V) *ExportColumn {
	c.limit.end = NewProp[string](end)
	return c
}

// WithoutLimit removes the length limit without changing the word limit.
func (c *ExportColumn) WithoutLimit() *ExportColumn { c.limit = exportLimit{}; return c }

// Words truncates each formatted value to the given word count.
func (c *ExportColumn) Words[V int | func(*Context) (int, error)](count V) *ExportColumn {
	c.words = exportLimit{NewProp[int](count), fixed("...")}
	return c
}

// WordsEnd replaces the default "..." appended by Words.
func (c *ExportColumn) WordsEnd[V aggregateName](end V) *ExportColumn {
	c.words.end = NewProp[string](end)
	return c
}

// WithoutWords removes the word limit without changing the length limit.
func (c *ExportColumn) WithoutWords() *ExportColumn { c.words = exportLimit{}; return c }

// Prefix adds text before each nonblank formatted value.
func (c *ExportColumn) Prefix[V aggregateName](prefix V) *ExportColumn {
	c.prefix = NewProp[string](prefix)
	return c
}

// WithoutPrefix removes the leading text.
func (c *ExportColumn) WithoutPrefix() *ExportColumn { return c.Prefix("") }

// Suffix adds text after each nonblank formatted value.
func (c *ExportColumn) Suffix[V aggregateName](suffix V) *ExportColumn {
	c.suffix = NewProp[string](suffix)
	return c
}

// WithoutSuffix removes the trailing text.
func (c *ExportColumn) WithoutSuffix() *ExportColumn { return c.Suffix("") }

// Counts exports the number of related records.
func (c *ExportColumn) Counts[R aggregateName](relationship R) *ExportColumn {
	return c.summary("count", relationship, "")
}

// Exists exports whether any related records exist.
func (c *ExportColumn) Exists[R aggregateName](relationship R) *ExportColumn {
	return c.summary("exists", relationship, "")
}

// Sum exports the total of a column across related records.
func (c *ExportColumn) Sum[R, C aggregateName](relationship R, column C) *ExportColumn {
	return c.summary("sum", relationship, column)
}

// Avg exports the average of a column across related records.
func (c *ExportColumn) Avg[R, C aggregateName](relationship R, column C) *ExportColumn {
	return c.summary("avg", relationship, column)
}

// Min exports the smallest value of a column across related records.
func (c *ExportColumn) Min[R, C aggregateName](relationship R, column C) *ExportColumn {
	return c.summary("min", relationship, column)
}

// Max exports the largest value of a column across related records.
func (c *ExportColumn) Max[R, C aggregateName](relationship R, column C) *ExportColumn {
	return c.summary("max", relationship, column)
}

// CountsWhere counts the related records matching the condition.
func (c *ExportColumn) CountsWhere[R aggregateName, T any](relationship R, condition aggregateCondition[T]) *ExportColumn {
	return c.Counts(relationship).where(condition)
}

// ExistsWhere checks whether a related record matches the condition.
func (c *ExportColumn) ExistsWhere[R aggregateName, T any](relationship R, condition aggregateCondition[T]) *ExportColumn {
	return c.Exists(relationship).where(condition)
}

// SumWhere totals a column of the matching related records.
func (c *ExportColumn) SumWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) *ExportColumn {
	return c.Sum(relationship, column).where(condition)
}

// AvgWhere averages a column of the matching related records.
func (c *ExportColumn) AvgWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) *ExportColumn {
	return c.Avg(relationship, column).where(condition)
}

// MinWhere exports the lowest value among the matching related records.
func (c *ExportColumn) MinWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) *ExportColumn {
	return c.Min(relationship, column).where(condition)
}

// MaxWhere exports the highest value among the matching related records.
func (c *ExportColumn) MaxWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) *ExportColumn {
	return c.Max(relationship, column).where(condition)
}

// WithoutAggregate removes the relationship summary.
func (c *ExportColumn) WithoutAggregate() *ExportColumn { c.aggregate = nil; return c }

func (c *ExportColumn) where[T any](condition aggregateCondition[T]) *ExportColumn {
	c.aggregate.constrain(condition)
	return c
}

func (c *ExportColumn) summary[R, C aggregateName](operation string, relationship R, column C) *ExportColumn {
	c.aggregate = &columnAggregate{operation: operation, relationship: NewProp[string](relationship), column: NewProp[string](column)}
	return c.WithoutState()
}

func exportState(value any) Prop[any] {
	if _, ok := value.(func(*Context) (any, error)); !ok && reflect.ValueOf(value).Kind() == reflect.Func {
		panic("filament: an export state callback must return (any, error)")
	}

	return NewProp[any](value)
}

func (c *ExportColumn) hasState() bool { return c.state.dynamic() || c.state.value != nil }

func (c *ExportColumn) allowed(ctx *Context, record any) (bool, error) {
	if c.attribute == nil {
		return true, nil
	}
	if record == nil {
		readable, err := isReadable(ctx, c.attribute.readable, c.attribute.readableUsing)
		if err != nil || !readable {
			return false, err
		}
	}

	return resourceAllowed(c.attribute.ViewAuthorization(ctx, record))
}

func (c *ExportColumn) formatted(ctx *Context, state any) (any, error) {
	var err error
	if c.hasState() {
		state, err = c.state.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	if text, ok := state.(string); ok && !blank(text) {
		separator, err := c.separator.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if separator != "" {
			state = strings.Split(text, separator)
		}
	}
	if blank(state) {
		state, err = c.fallback.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}
	var labels map[string]string
	if state != nil && c.attribute != nil && c.format == nil {
		options, err := c.attribute.GetOptions(ctx, ctx.subjectInstance())
		if err != nil {
			return nil, err
		}
		labels = map[string]string{}
		exportLabels(labels, options)
	}
	value := reflect.ValueOf(state)
	if value.Kind() != reflect.Slice && value.Kind() != reflect.Array {
		return c.formatItem(ctx, state, labels)
	}
	distinct, err := c.distinct.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	var seen []any
	items := make([]any, 0, value.Len())
	for index := range value.Len() {
		item := value.Index(index).Interface()
		if distinct {
			if slices.ContainsFunc(seen, func(previous any) bool { return reflect.DeepEqual(item, previous) }) {
				continue
			}
			seen = append(seen, item)
		}
		formatted, err := c.formatItem(ctx, item, labels)
		if err != nil {
			return nil, err
		}
		items = append(items, formatted)
	}
	if c.asJSON {
		encoded, err := json.Marshal(items)
		return string(encoded), err
	}
	texts := make([]string, len(items))
	for index, item := range items {
		texts[index], err = exportText(item)
		if err != nil {
			return nil, err
		}
	}

	return strings.Join(texts, ", "), nil
}

func exportLabels(labels map[string]string, options []SelectOption) {
	for _, option := range options {
		if option.Options != nil {
			exportLabels(labels, option.Options)
		} else {
			labels[option.Value] = option.Label
		}
	}
}

func (c *ExportColumn) formatItem(ctx *Context, state any, labels map[string]string) (any, error) {
	here := *ctx
	here.where.columnState = state
	ctx = &here
	if c.format != nil {
		value, err := c.format(ctx.Clone(), state)
		if err != nil {
			return nil, err
		}
		state = value
	} else if labels != nil && state != nil {
		key := reflect.ValueOf(state)
		if keys.IsScalar(key.Kind()) || key.Kind() == reflect.Bool {
			if label, ok := labels[keys.String(key)]; ok {
				state = label
			} else {
				switch state.(type) {
				case HasLabel, HasLabelContext:
					state = keys.Label(ctx, state)
				}
			}
		}
	}
	if blank(state) {
		return state, nil
	}
	if c.asJSON && (reflect.ValueOf(state).Kind() == reflect.Map || reflect.ValueOf(state).Kind() == reflect.Slice) {
		return state, nil
	}
	text, err := exportText(state)
	if err != nil {
		return nil, err
	}
	for index, limit := range []exportLimit{c.limit, c.words} {
		size, err := limit.size.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if size <= 0 {
			continue
		}
		end, err := limit.end.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if index == 0 {
			text = str.LimitWith(text, size, end)
		} else {
			text = str.WordsWith(text, size, end)
		}
		state = text
	}
	prefix, err := c.prefix.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	suffix, err := c.suffix.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if !blank(prefix) {
		state = prefix + text
		text = state.(string)
	}
	if !blank(suffix) {
		state = text + suffix
	}

	return state, nil
}

func exportText(value any) (string, error) {
	if value == nil {
		return "", nil
	}
	field := reflect.ValueOf(value)
	if keys.IsScalar(field.Kind()) {
		return keys.String(field), nil
	}
	if field.Kind() == reflect.Bool {
		if field.Bool() {
			return "1", nil
		}

		return "0", nil
	}
	switch typed := value.(type) {
	case time.Time:
		return typed.Format(time.DateTime), nil
	case fmt.Stringer:
		return typed.String(), nil
	}
	if field.Kind() == reflect.Float32 || field.Kind() == reflect.Float64 {
		return fmt.Sprint(value), nil
	}

	return "", errors.New("filament: expected an export value that can be displayed as text")
}
