package filament

import (
	"cmp"
	"errors"
	"fmt"
	"math"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/numeric"
	"go.laravel.com/validation"
)

// ImportColumn maps a CSV heading to one writable value.
type ImportColumn struct {
	name                                                     string
	attribute                                                *Attribute
	label, helper, validationLabel, exampleHeader, separator Prop[string]
	guesses                                                  Prop[[]string]
	examples                                                 *Prop[[]any]
	enum                                                     *Prop[[]SelectOption]
	required, newOnly, sensitive, ignoreBlank                Prop[bool]
	boolean, numeric                                         *Prop[bool]
	integer                                                  bool
	precision                                                *Prop[int]
	rules, nested                                            Prop[[]validation.Rule]
	cast                                                     func(*Context, any) (any, error)
	fill, saveRelationships                                  func(*Context, any) error
	relationship                                             func(*Context, any, any) (*importAssociation, error)
	resolveUsing                                             func(*Context, any) (any, error)
}

type importFlag interface {
	bool | func(*Context) (bool, error)
}
type importRules interface {
	[]validation.Rule | func(*Context) ([]validation.Rule, error)
}

// NewImportColumn starts a column that writes to the named field by default.
func NewImportColumn(name string) *ImportColumn { return (&ImportColumn{}).Name(name) }

// NewImportColumnFromAttribute inherits the attribute's label, validation rules and write permissions.
func NewImportColumnFromAttribute(attributeCase HasAttribute) *ImportColumn {
	attribute := NewAttributeFromAttribute(attributeCase)
	column := NewImportColumn(attribute.name)
	column.attribute = attribute
	if attribute.label != nil {
		column.label = *attribute.label
	}

	return column
}

// Name sets the column's key in the mapping form and imported row data.
func (c *ImportColumn) Name(name string) *ImportColumn {
	if strings.TrimSpace(name) == "" {
		panic("filament: an import column needs a name")
	}
	c.name = name

	return c
}

// GetName returns the column's key, which may differ from the mapped CSV heading.
func (c *ImportColumn) GetName() string { return c.name }

// AttributeCase returns the attribute case used to build this column, if any.
func (c *ImportColumn) AttributeCase() HasAttribute {
	if c.attribute == nil {
		return nil
	}

	return c.attribute.attributeCase
}

// Label sets the label shown in the mapping form and used to match CSV headings.
func (c *ImportColumn) Label[V textSetting](label V) *ImportColumn {
	c.label = NewProp[string](label)
	return c
}

// WithoutLabel restores the label derived from the column name.
func (c *ImportColumn) WithoutLabel() *ImportColumn { return c.Label("") }

// GetLabel resolves the mapping label, falling back to the column name formatted for display.
func (c *ImportColumn) GetLabel(ctx *Context) (string, error) {
	label, err := c.label.Resolve(ctx)
	return cmp.Or(label, defaultLabel(c.name)), err
}

// HelperText adds guidance to the column's mapping field.
func (c *ImportColumn) HelperText[V aggregateName](text V) *ImportColumn {
	c.helper = NewProp[string](text)
	return c
}

// WithoutHelperText removes the guidance from the mapping field.
func (c *ImportColumn) WithoutHelperText() *ImportColumn { return c.HelperText("") }

// RequiredMapping requires a CSV heading before submission, not a value in every row.
func (c *ImportColumn) RequiredMapping[V importFlag](required V) *ImportColumn {
	c.required = NewProp[bool](required)
	return c
}

// RequiredMappingForNewRecordsOnly rejects rows that would create a record without this mapping.
func (c *ImportColumn) RequiredMappingForNewRecordsOnly[V importFlag](required V) *ImportColumn {
	c.newOnly = NewProp[bool](required)
	return c
}

// Sensitive omits mapped and guessed headings from the failure CSV and masks their values in errors.
func (c *ImportColumn) Sensitive[V importFlag](sensitive V) *ImportColumn {
	c.sensitive = NewProp[bool](sensitive)
	return c
}

// Guesses sets alternate CSV headings to match alongside the column name and label.
func (c *ImportColumn) Guesses[V []string | func(*Context) ([]string, error)](guesses V) *ImportColumn {
	c.guesses = NewProp[[]string](guesses)
	c.guesses.value = slices.Clone(c.guesses.value)

	return c
}

// ExampleHeader sets the heading in the downloadable example CSV.
func (c *ImportColumn) ExampleHeader[V aggregateName](header V) *ImportColumn {
	c.exampleHeader = NewProp[string](header)
	return c
}

// WithoutExampleHeader uses the column name as the example CSV heading.
func (c *ImportColumn) WithoutExampleHeader() *ImportColumn { return c.ExampleHeader("") }

// Example supplies a single sample value for the example CSV.
func (c *ImportColumn) Example[V SelectOptionKey | ~float64 | ~float32 | func(*Context) (any, error)](value V) *ImportColumn {
	if callback, ok := any(value).(func(*Context) (any, error)); ok {
		return c.Examples(func(ctx *Context) ([]any, error) {
			example, err := callback(ctx)
			return []any{example}, err
		})
	}

	return c.Examples([]any{value})
}

// Examples supplies sample values for successive rows of the example CSV.
func (c *ImportColumn) Examples[V []any | []string | func(*Context) ([]any, error) | func(*Context) ([]string, error)](values V) *ImportColumn {
	switch setting := any(values).(type) {
	case []string:
		examples := make([]any, len(setting))
		for index, value := range setting {
			examples[index] = value
		}
		c.examples = new(fixed(examples))
	case func(*Context) ([]string, error):
		return c.Examples(func(ctx *Context) ([]any, error) {
			items, err := setting(ctx)
			examples := make([]any, len(items))
			for index, value := range items {
				examples[index] = value
			}

			return examples, err
		})
	default:
		c.examples = new(NewProp[[]any](values))
		c.examples.value = slices.Clone(c.examples.value)
	}

	return c
}

// WithoutExamples clears explicit samples so fixed choices can supply them again.
func (c *ImportColumn) WithoutExamples() *ImportColumn { c.examples = nil; return c }

// Enum accepts the backing keys of the supplied choices. A fixed list also provides examples.
func (c *ImportColumn) Enum[V []SelectOption | func(*Context) ([]SelectOption, error)](options V) *ImportColumn {
	c.enum = new(NewSelectOptionsProp(options))
	return c
}

// WithoutEnum removes the explicit choices and restores any inferred from the attribute.
func (c *ImportColumn) WithoutEnum() *ImportColumn { c.enum = nil; return c }

// Multiple splits each cell at the separator, trimming items and dropping blanks.
func (c *ImportColumn) Multiple[V aggregateName](separator V) *ImportColumn {
	c.separator = NewProp[string](separator)
	return c
}

// Array is an alias for Multiple.
func (c *ImportColumn) Array[V aggregateName](separator V) *ImportColumn {
	return c.Multiple(separator)
}

// WithoutMultiple treats each cell as a single value.
func (c *ImportColumn) WithoutMultiple() *ImportColumn { return c.Multiple("") }

// Boolean treats 0, false, no, n and off as false regardless of case, and other nonblank values as true.
func (c *ImportColumn) Boolean[V importFlag](enabled V) *ImportColumn {
	c.boolean = new(NewProp[bool](enabled))
	return c
}

// Numeric casts nonblank values to finite float64 numbers and resets any rounding precision.
func (c *ImportColumn) Numeric[V importFlag](enabled V) *ImportColumn {
	c.numeric = new(NewProp[bool](enabled))
	c.integer, c.precision = false, nil

	return c
}

// NumericDecimalPlaces rounds floating-point values to the given number of decimal places.
func (c *ImportColumn) NumericDecimalPlaces[V int | func(*Context) (int, error)](places V) *ImportColumn {
	c.precision = new(NewProp[int](places))
	return c
}

// WithoutNumericDecimalPlaces stops rounding floating-point values.
func (c *ImportColumn) WithoutNumericDecimalPlaces() *ImportColumn { c.precision = nil; return c }

// Integer rounds decimal values to int64 without losing precision on large identifiers.
func (c *ImportColumn) Integer[V importFlag](enabled V) *ImportColumn {
	c.Numeric(enabled)
	c.integer = true

	return c
}

// IgnoreBlankState skips writes and relationship lookups for blanks but still applies validation rules.
func (c *ImportColumn) IgnoreBlankState[V importFlag](enabled V) *ImportColumn {
	c.ignoreBlank = NewProp[bool](enabled)
	return c
}

// Rules validates the mapped value after casting, alongside any attribute and importer rules.
func (c *ImportColumn) Rules[V importRules](rules V) *ImportColumn {
	c.rules = NewProp[[]validation.Rule](rules)
	c.rules.value = slices.Clone(c.rules.value)

	return c
}

// NestedRecursiveRules applies validation rules to each item in a multi-value cell.
func (c *ImportColumn) NestedRecursiveRules[V importRules](rules V) *ImportColumn {
	c.nested = NewProp[[]validation.Rule](rules)
	c.nested.value = slices.Clone(c.nested.value)

	return c
}

// ValidationAttribute sets the column name used in validation messages.
func (c *ImportColumn) ValidationAttribute[V aggregateName](label V) *ImportColumn {
	c.validationLabel = NewProp[string](label)
	return c
}

// WithoutValidationAttribute derives the validation name from the mapping label.
func (c *ImportColumn) WithoutValidationAttribute() *ImportColumn { return c.ValidationAttribute("") }

// GetValidationAttribute resolves the validation name, preserving initial acronyms in the default label.
func (c *ImportColumn) GetValidationAttribute(ctx *Context) (string, error) {
	text, err := c.validationLabel.Resolve(ctx)
	if err != nil || text != "" {
		return text, err
	}
	label, err := c.GetLabel(ctx)
	letters := []rune(label)
	if len(letters) == 1 || len(letters) > 1 && !unicode.IsUpper(letters[1]) {
		letters[0] = unicode.ToLower(letters[0])
	}

	return string(letters), err
}

// CastStateUsing replaces type inference with a callback that runs after any explicit casts.
func (c *ImportColumn) CastStateUsing(callback func(*Context, any) (any, error)) *ImportColumn {
	c.cast = callback
	return c
}

// WithoutCastStateUsing restores the built-in conversion for this column.
func (c *ImportColumn) WithoutCastStateUsing() *ImportColumn { c.cast = nil; return c }

// FillRecordUsing replaces the default field assignment with a callback on the current record.
func (c *ImportColumn) FillRecordUsing(callback func(*Context, any) error) *ImportColumn {
	c.fill = callback
	return c
}

// WithoutFillRecordUsing restores the default field assignment.
func (c *ImportColumn) WithoutFillRecordUsing() *ImportColumn { c.fill = nil; return c }

// SaveRelationshipsUsing replaces the default relationship writes after the record is saved.
func (c *ImportColumn) SaveRelationshipsUsing(callback func(*Context, any) error) *ImportColumn {
	c.saveRelationships = callback
	return c
}

// WithoutSaveRelationshipsUsing restores the default append-only handling of many-to-many links.
func (c *ImportColumn) WithoutSaveRelationshipsUsing() *ImportColumn {
	c.saveRelationships = nil
	return c
}

// CastState trims and converts one CSV cell before record resolution and validation.
func (c *ImportColumn) CastState(ctx *Context, value string) (any, error) {
	kind, err := c.castType(ctx)
	if err != nil {
		return nil, err
	}
	separator, err := c.separator.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	var state any
	if strings.TrimSpace(separator) != "" {
		items := []any{}
		for part := range strings.SplitSeq(value, separator) {
			item, err := c.castItem(ctx, kind, strings.TrimSpace(part))
			if err != nil {
				return nil, err
			}
			if item != nil {
				items = append(items, item)
			}
		}
		state = items
	} else {
		state, err = c.castItem(ctx, kind, strings.TrimSpace(value))
	}
	if err != nil || c.cast == nil {
		return state, err
	}

	return c.cast(ctx, state)
}

var headerSeparators = strings.NewReplacer(" ", "", "-", "", "_", "")

func normalizeHeader(header string) string { return strings.ToLower(headerSeparators.Replace(header)) }

func (c *ImportColumn) matches(ctx *Context) (map[string]bool, error) {
	label, err := c.GetLabel(ctx)
	if err != nil {
		return nil, err
	}
	guesses, err := c.guesses.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	matches := map[string]bool{normalizeHeader(c.name): true, normalizeHeader(label): true}
	for _, guess := range guesses {
		matches[normalizeHeader(guess)] = true
	}
	delete(matches, "")

	return matches, nil
}

func (c *ImportColumn) fieldType(ctx *Context) reflect.Type {
	if c.attribute == nil || ctx.subject == nil {
		return nil
	}

	return c.attribute.Type(reflect.New(ctx.subject.subjectType).Interface())
}

func (c *ImportColumn) choices(ctx *Context) ([]SelectOption, error) {
	if c.enum != nil {
		return c.enum.Resolve(ctx)
	}

	return fieldOptions(c.fieldType(ctx)), nil
}

// GetExamples returns explicit samples or the enabled keys of fixed choices without loading dynamic choices.
func (c *ImportColumn) GetExamples(ctx *Context) ([]any, error) {
	if c.examples != nil {
		return c.examples.Resolve(ctx)
	}
	if c.enum != nil && c.enum.dynamic() {
		return nil, nil
	}
	choices, err := c.choices(ctx)
	values := make([]any, 0, len(choices))
	for _, choice := range choices {
		if !choice.Disabled {
			values = append(values, choice.Key())
		}
	}

	return values, err
}

func (c *ImportColumn) castType(ctx *Context) (reflect.Kind, error) {
	if c.boolean != nil {
		if enabled, err := c.boolean.Resolve(ctx); err != nil || enabled {
			return reflect.Bool, err
		}
	}
	if c.numeric != nil {
		if enabled, err := c.numeric.Resolve(ctx); err != nil || enabled {
			if c.integer {
				return reflect.Int64, err
			}

			return reflect.Float64, err
		}
	}
	if c.boolean == nil && c.numeric == nil && c.cast == nil {
		if field := c.fieldType(ctx); field != nil {
			return field.Kind(), nil
		}
	}

	return reflect.String, nil
}

var (
	importNumber = regexp.MustCompile(`^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$`)
	importAmount = regexp.MustCompile(`^(?:([+-]?)(\p{Sc})[\s\v\p{Z}\x{85}]*)?` +
		`([+-]?(?:(?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.[0-9]*)?|\.[0-9]+))` +
		`(?:[\s\v\p{Z}\x{85}]*(\p{Sc}))?$`)
)

// Only strip currency and grouping from a complete amount. Dropping arbitrary characters can change a record key.
func normalizeImportNumber(value string) string {
	if importNumber.MatchString(value) {
		return value
	}
	parts := importAmount.FindStringSubmatch(value)
	if parts == nil || (parts[2] != "" && parts[4] != "") {
		return ""
	}

	return parts[1] + strings.ReplaceAll(parts[3], ",", "")
}

func (c *ImportColumn) castItem(ctx *Context, kind reflect.Kind, value string) (any, error) {
	if value == "" {
		return nil, nil
	}
	switch kind {
	case reflect.Bool:
		switch strings.ToLower(value) {
		case "0", "false", "no", "n", "off":
			return false, nil
		}

		return true, nil
	case reflect.Float32, reflect.Float64:
		clean := normalizeImportNumber(value)
		number, err := strconv.ParseFloat(clean, 64)
		if err == nil && c.precision != nil {
			precision, err := c.precision.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if number == 0 || precision < -308 {
				return float64(0), nil
			}
			decimal, err := numeric.Parse(clean)
			if err != nil {
				return nil, c.failure(ctx, "invalid_value")
			}
			if precision < 0 {
				unit := numeric.MustParse("1e" + strconv.Itoa(-precision))
				number = decimal.Div(unit, 0).Mul(unit).Float64()
			} else if precision < decimal.Scale() {
				number = decimal.Round(precision).Float64()
			}
		}
		if err == nil && !math.IsInf(number, 0) && !math.IsNaN(number) {
			return number, nil
		}
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64, reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		if number, ok := importInteger(value); ok {
			return number, nil
		}
	default:
		return value, nil
	}

	return nil, c.failure(ctx, "invalid_value")
}

func (c *ImportColumn) failure(ctx *Context, key string) error {
	label, err := c.GetValidationAttribute(ctx)
	if err != nil {
		return err
	}

	return RowImportFailed(localization.Get(ctx, "filament-actions::import.failure_csv."+key, "attribute", label))
}

// Round before converting so identifiers above 2^53 never pass through a float.
func importInteger(value string) (int64, bool) {
	clean := normalizeImportNumber(value)
	if clean == "" || strings.ContainsAny(clean, "eE") {
		return 0, false
	}
	whole, fraction, _ := strings.Cut(clean, ".")
	if whole == "" || whole == "-" || whole == "+" {
		whole += "0"
	}
	number, err := strconv.ParseInt(whole, 10, 64)
	if err != nil {
		return 0, false
	}
	if fraction == "" || fraction[0] < '5' {
		return number, true
	}
	if strings.HasPrefix(whole, "-") {
		return number - 1, number != math.MinInt64
	}

	return number + 1, number != math.MaxInt64
}

func (c *ImportColumn) exampleStrings(ctx *Context) ([]string, error) {
	values, err := c.GetExamples(ctx)
	if err != nil {
		return nil, err
	}
	result := make([]string, len(values))
	for index, value := range values {
		if value == nil {
			continue
		}
		kind := reflect.TypeOf(value).Kind()
		if kind != reflect.String && (kind < reflect.Bool || kind > reflect.Float64) {
			return nil, errors.New("filament: expected a scalar CSV example")
		}
		result[index] = fmt.Sprint(value)
	}

	return result, nil
}
