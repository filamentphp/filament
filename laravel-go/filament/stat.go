package filament

import (
	"cmp"
	"errors"
	"fmt"
	"math"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Stat shows a labelled value, with an optional description and trend chart,
// in a page or form. LazyLoaded, Poll and Realtime refresh the whole stat.
type Stat struct {
	ComponentBase[*Stat]

	label                   any // Prop[string] or Prop[HTMLString]
	value                   Prop[any]
	formatState             func(ctx *Context, state any) (any, error)
	numeric                 numbers.Numeric[*Context]
	money                   numbers.Money[*Context]
	prefix                  Prop[string]
	suffix                  Prop[string]
	placeholder             any // nil for the translated default
	description             any
	descriptionIcon         Prop[string]
	descriptionIconPosition Prop[IconPosition]
	icon                    Prop[string]
	color                   Prop[Color]
	descriptionColor        Prop[Color]
	chartColor              Prop[Color]
	chart                   Prop[statChart]
	url                     Prop[string]
	openURLInNewTab         Prop[bool]
}

// StatChartPoint is a labelled point of a stat's trend chart. A nil Value
// marks a missing point.
type StatChartPoint struct {
	Label string
	Value *float64
}

type statChartData interface {
	[]int | []int64 | []float64 | []*float64 | []StatChartPoint |
		func(ctx *Context) ([]int, error) | func(ctx *Context) ([]int64, error) | func(ctx *Context) ([]float64, error) |
		func(ctx *Context) ([]*float64, error) | func(ctx *Context) ([]StatChartPoint, error)
}

type statChartValue interface {
	int | int64 | float64 | *float64 | StatChartPoint
}

type statChart struct {
	values []*float64
	labels []string
}

// NewStat returns a stat with the given [Stat.Label] and [Stat.Value].
func NewStat[V serverText](label V, value any) *Stat {
	stat := &Stat{label: TextContentProp(label)}
	stat.ComponentBase = NewLeafComponentBase(stat, "a stat")

	return stat.Value(value)
}

// Label sets plain text, a [HTMLString] or a callback returning either.
func (s *Stat) Label[V serverText](label V) *Stat {
	s.label = TextContentProp(label)

	return s
}

// Value sets text, a number, a bool, a [HTMLString], a [numeric.Decimal], a
// pointer to one of these or nil. A func(*Context) (T, error) returning one
// of these reads it on each load and refresh. A nil, empty or
// whitespace-only value shows the placeholder. It panics for any other
// value.
//
// [numeric.Decimal]: https://pkg.go.dev/go.laravel.com/numeric#Decimal
func (s *Stat) Value(value any) *Stat {
	if callback, ok := value.(func(ctx *Context) (any, error)); ok {
		s.value = NewProp[any](callback)

		return s
	}
	if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func {
		if !isStatValueCallback(callback.Type()) {
			panic(statValueError(value).Error())
		}
		s.value = NewProp[any](func(ctx *Context) (any, error) {
			results := callback.Call([]reflect.Value{reflect.ValueOf(ctx)})
			err, _ := results[1].Interface().(error)

			return results[0].Interface(), err
		})

		return s
	}
	if _, err := statValue(value); err != nil {
		panic(err.Error())
	}
	s.value = fixed(value)

	return s
}

// FormatStateUsing formats a value that isn't blank or a [HTMLString], before
// the prefix and suffix are added. A blank result shows the placeholder. Each
// format replaces the last.
func (s *Stat) FormatStateUsing[T SelectOptionKey](format func(ctx *Context, state any) (T, error)) *Stat {
	if format == nil {
		return s.WithoutFormatStateUsing()
	}
	s.formatState = func(ctx *Context, state any) (any, error) { return format(ctx, state) }

	return s
}

// WithoutFormatStateUsing removes the current format, including a number or money format.
func (s *Stat) WithoutFormatStateUsing() *Stat {
	s.formatState = nil

	return s
}

// Numeric formats a number, or numeric text, in English with commas between
// thousands and up to three decimal places. Other values stay unchanged.
func (s *Stat) Numeric() *Stat {
	s.formatState = func(ctx *Context, state any) (any, error) { return s.numeric.Format(ctx, state) }

	return s
}

// NumericDecimalPlaces shows exactly this many decimal places in [Stat.Numeric].
func (s *Stat) NumericDecimalPlaces[V int | func(ctx *Context) (int, error)](places V) *Stat {
	s.numeric.DecimalPlaces = NewProp[int](places)

	return s
}

// NumericMaxDecimalPlaces shows up to this many decimal places in
// [Stat.Numeric], without trailing zeros. It takes precedence over
// [Stat.NumericDecimalPlaces].
func (s *Stat) NumericMaxDecimalPlaces[V int | func(ctx *Context) (int, error)](places V) *Stat {
	s.numeric.MaxDecimalPlaces = NewProp[int](places)

	return s
}

// NumericLocale sets the locale for [Stat.Numeric] unless custom separators
// are set. The browser formats the rounded number in that locale.
func (s *Stat) NumericLocale[V string | func(ctx *Context) (string, error)](locale V) *Stat {
	s.numeric.Locale = NewProp[string](locale)

	return s
}

// WithoutNumericLocale restores English number formatting.
func (s *Stat) WithoutNumericLocale() *Stat { return s.NumericLocale("") }

// NumericDecimalSeparator replaces the decimal point in [Stat.Numeric].
func (s *Stat) NumericDecimalSeparator[V string | func(ctx *Context) (string, error)](separator V) *Stat {
	s.numeric.DecimalSeparator = NewProp[string](separator)

	return s
}

// WithoutNumericDecimalSeparator clears the custom decimal separator.
func (s *Stat) WithoutNumericDecimalSeparator() *Stat {
	s.numeric.DecimalSeparator = nil

	return s
}

// NumericThousandsSeparator replaces the comma between thousands in
// [Stat.Numeric]. Empty text removes it.
func (s *Stat) NumericThousandsSeparator[V string | func(ctx *Context) (string, error)](separator V) *Stat {
	s.numeric.ThousandsSeparator = NewProp[string](separator)

	return s
}

// WithoutNumericThousandsSeparator clears the custom thousands separator.
func (s *Stat) WithoutNumericThousandsSeparator() *Stat {
	s.numeric.ThousandsSeparator = nil

	return s
}

// Money formats a number as an amount of the ISO 4217 currency, USD when
// empty, in English with the currency's decimal places. Other values stay
// unchanged.
func (s *Stat) Money[V string | func(ctx *Context) (string, error)](currency V) *Stat {
	s.money.Currency = NewProp[string](currency)
	s.formatState = func(ctx *Context, state any) (any, error) { return s.money.Format(ctx, state) }

	return s
}

// MoneyDivideBy divides an amount before [Stat.Money] formats it, such as by
// 100 for cents. Zero leaves it unchanged.
func (s *Stat) MoneyDivideBy[V int | func(ctx *Context) (int, error)](divisor V) *Stat {
	s.money.DivideBy = NewProp[int](divisor)

	return s
}

// MoneyLocale sets the locale for [Stat.Money]. The browser formats the
// rounded amount in that locale.
func (s *Stat) MoneyLocale[V string | func(ctx *Context) (string, error)](locale V) *Stat {
	s.money.Locale = NewProp[string](locale)

	return s
}

// WithoutMoneyLocale restores English money formatting.
func (s *Stat) WithoutMoneyLocale() *Stat { return s.MoneyLocale("") }

// MoneyDecimalPlaces shows this many decimal places in [Stat.Money] instead
// of the currency's.
func (s *Stat) MoneyDecimalPlaces[V int | func(ctx *Context) (int, error)](places V) *Stat {
	s.money.DecimalPlaces = NewProp[int](places)

	return s
}

// Prefix sets text shown before a value that isn't blank.
func (s *Stat) Prefix[V string | func(ctx *Context) (string, error)](prefix V) *Stat {
	s.prefix = NewProp[string](prefix)

	return s
}

// Suffix sets text shown after a value that isn't blank.
func (s *Stat) Suffix[V string | func(ctx *Context) (string, error)](suffix V) *Stat {
	s.suffix = NewProp[string](suffix)

	return s
}

// Placeholder sets the text shown instead of a blank value, "No data" by
// default. Blank text restores the default.
func (s *Stat) Placeholder[V serverText](placeholder V) *Stat {
	s.placeholder = TextContentProp(placeholder)

	return s
}

// WithoutPlaceholder restores the default placeholder.
func (s *Stat) WithoutPlaceholder() *Stat {
	s.placeholder = nil

	return s
}

// Description sets the text below the value. Without one, a stat with a
// [Stat.Chart] describes its trend.
func (s *Stat) Description[V serverText](description V) *Stat {
	s.description = TextContentProp(description)

	return s
}

// WithoutDescription removes the description, so a stat with a [Stat.Chart]
// describes its trend again.
func (s *Stat) WithoutDescription() *Stat {
	s.description = nil

	return s
}

// DescriptionIcon sets the icon beside the description, such as
// [HeroiconArrowTrendingUp]. An empty name shows none.
func (s *Stat) DescriptionIcon[V string | func(ctx *Context) (string, error)](icon V) *Stat {
	s.descriptionIcon = NewProp[string](icon)

	return s
}

// WithoutDescriptionIcon removes the description icon.
func (s *Stat) WithoutDescriptionIcon() *Stat { return s.DescriptionIcon("") }

// DescriptionIconPosition places the description icon after the description,
// as by default, or before it.
func (s *Stat) DescriptionIconPosition[V IconPosition | func(ctx *Context) (IconPosition, error)](position V) *Stat {
	s.descriptionIconPosition = NewProp[IconPosition](position)

	return s
}

// Icon sets the icon beside the label. An empty name shows none.
func (s *Stat) Icon[V string | func(ctx *Context) (string, error)](icon V) *Stat {
	s.icon = NewProp[string](icon)

	return s
}

// WithoutIcon removes the icon beside the label.
func (s *Stat) WithoutIcon() *Stat { return s.Icon("") }

// Color colors the description and the chart unless [Stat.DescriptionColor]
// or [Stat.ChartColor] overrides it. An empty color is left out.
func (s *Stat) Color[V Color | func(ctx *Context) (Color, error)](color V) *Stat {
	s.color = NewProp[Color](color)

	return s
}

// DescriptionColor colors the description instead of [Stat.Color].
func (s *Stat) DescriptionColor[V Color | func(ctx *Context) (Color, error)](color V) *Stat {
	s.descriptionColor = NewProp[Color](color)

	return s
}

// ChartColor colors the chart instead of [Stat.Color].
func (s *Stat) ChartColor[V Color | func(ctx *Context) (Color, error)](color V) *Stat {
	s.chartColor = NewProp[Color](color)

	return s
}

// Chart draws the stat's recent values in order as a small line chart: a
// slice of numbers, of pointers where nil marks a missing value, or of
// labelled points. An empty slice draws none.
func (s *Stat) Chart[V statChartData](chart V) *Stat {
	switch chart := any(chart).(type) {
	case []int:
		s.chart = fixed(newStatChart(chart))
	case []int64:
		s.chart = fixed(newStatChart(chart))
	case []float64:
		s.chart = fixed(newStatChart(chart))
	case []*float64:
		s.chart = fixed(newStatChart(chart))
	case []StatChartPoint:
		s.chart = fixed(newStatChart(chart))
	case func(*Context) ([]int, error):
		s.chart = statChartUsing(chart)
	case func(*Context) ([]int64, error):
		s.chart = statChartUsing(chart)
	case func(*Context) ([]float64, error):
		s.chart = statChartUsing(chart)
	case func(*Context) ([]*float64, error):
		s.chart = statChartUsing(chart)
	case func(*Context) ([]StatChartPoint, error):
		s.chart = statChartUsing(chart)
	}

	return s
}

// WithoutChart removes the chart.
func (s *Stat) WithoutChart() *Stat {
	s.chart = Prop[statChart]{}

	return s
}

// URL makes the whole stat a link to a trusted destination. Empty text
// removes the link.
func (s *Stat) URL[V string | func(ctx *Context) (string, error)](url V) *Stat {
	s.url = NewProp[string](url)

	return s
}

// WithoutURL removes the link.
func (s *Stat) WithoutURL() *Stat { return s.URL("") }

// OpenURLInNewTab sets whether the link opens in a new tab.
func (s *Stat) OpenURLInNewTab[V bool | func(ctx *Context) (bool, error)](open V) *Stat {
	s.openURLInNewTab = NewProp[bool](open)

	return s
}

// GetKey infers a key from a fixed plain label and state path when the stat
// needs one or its value, chart or description is a callback, which can read
// page state.
func (s *Stat) GetKey() string {
	description, _ := s.description.(interface{ hasCallback() bool })
	dynamic := s.value.hasCallback() || s.chart.hasCallback() || description != nil && description.hasCallback()
	if s.key != "" || !s.needsKey() && !dynamic {
		return s.key
	}
	label, _ := s.label.(Prop[string])

	return s.headingKey(label, "stat")
}

// Validate checks that a stat that loads or refreshes itself has a key.
func (s *Stat) Validate() error {
	if s.needsKey() && strings.TrimSpace(s.GetKey()) == "" {
		return errors.Join(errors.New("a stat needs Key() or a fixed label"), s.ComponentBase.Validate())
	}

	return s.ComponentBase.Validate()
}

// Node returns the stat's type.
func (s *Stat) Node() Node { return Node{Type: "stat"} }

// Render reads the value, description and chart for the request.
func (s *Stat) Render(ctx *Context) (Node, error) {
	props := map[string]any{}
	label, err := resolveStatText(ctx, s.label)
	if err != nil {
		return Node{}, err
	}
	if label == nil {
		label = ""
	}
	props["label"] = label
	if err := s.addValueProps(ctx, props); err != nil {
		return Node{}, err
	}
	placeholder, err := resolveStatText(ctx, s.placeholder)
	if err != nil {
		return Node{}, err
	}
	if placeholder == nil {
		placeholder = localization.Get(ctx, "filament-widgets::stats-overview.stat.placeholder")
	}
	props["placeholder"] = placeholder
	if icon, isFixed := s.icon.Value(); !isFixed || icon != "" {
		if icon, err = s.icon.Resolve(ctx); err != nil {
			return Node{}, err
		}
		props["icon"] = statTextOrNull(icon)
	}

	chart, err := s.chart.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	if slices.ContainsFunc(chart.values, func(value *float64) bool { return value != nil && (math.IsNaN(*value) || math.IsInf(*value, 0)) }) {
		return Node{}, errors.New("filament: a stat chart point must be a finite number")
	}
	props["chart"] = nil
	if len(chart.values) > 0 {
		var labels any
		if chart.labels != nil {
			labels = chart.labels
		}
		props["chart"] = map[string]any{"values": chart.values, "labels": labels}
	}

	description, err := resolveStatText(ctx, s.description)
	if err != nil {
		return Node{}, err
	}
	if description == nil {
		description = describeStatTrend(ctx, chart.values)
	}
	props["description"] = description
	descriptionIcon, err := s.descriptionIcon.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	props["descriptionIcon"] = statTextOrNull(descriptionIcon)
	position, err := s.descriptionIconPosition.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	switch position {
	case "":
		props["descriptionIconPosition"] = IconPositionAfter
	case IconPositionBefore, IconPositionAfter:
		props["descriptionIconPosition"] = position
	default:
		return Node{}, fmt.Errorf("filament: unsupported icon position [%s]", position)
	}

	color, err := resolveStatColor(ctx, s.color)
	if err != nil {
		return Node{}, err
	}
	for _, setting := range []struct {
		name  string
		color Prop[Color]
	}{{"descriptionColor", s.descriptionColor}, {"chartColor", s.chartColor}} {
		own, err := resolveStatColor(ctx, setting.color)
		if err != nil {
			return Node{}, err
		}
		props[setting.name] = wire.TextOrNull(string(cmp.Or(own, color)))
	}

	url, err := s.url.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	props["url"] = statTextOrNull(url)
	if props["openUrlInNewTab"], err = s.openURLInNewTab.Resolve(ctx); err != nil {
		return Node{}, err
	}

	return Node{Type: "stat", Props: props}, nil
}

func (s *Stat) componentBase() *componentSettings {
	settings := s.ComponentBase.componentBase()
	key := s.GetKey()
	if key == settings.key {
		return settings
	}
	inferred := *settings
	inferred.key = key

	return &inferred
}

// addValueProps sends the formatted value, with its prefix and suffix, or
// nulls so the placeholder shows.
func (s *Stat) addValueProps(ctx *Context, props map[string]any) error {
	props["value"], props["prefix"], props["suffix"] = nil, nil, nil
	value, err := s.value.Resolve(ctx)
	if err != nil {
		return err
	}
	if value, err = statValue(value); err != nil || isBlankStatValue(value) {
		return err
	}

	if _, isHTML := value.(HTMLString); s.formatState != nil && !isHTML {
		if value, err = s.formatState(ctx.Clone(), value); err != nil || isBlankStatValue(value) {
			return err
		}
	}
	switch formatted := value.(type) {
	case HTMLString:
		props["value"] = formatted
	case numbers.Localized:
		props["value"], props["numberLocale"] = formatted.Digits, formatted.Locale
		if formatted.Currency != "" {
			props["currency"] = formatted.Currency
		}
	default:
		if props["value"], err = numbers.Text(value); err != nil {
			return err
		}
	}

	for _, setting := range []struct {
		name string
		text Prop[string]
	}{{"prefix", s.prefix}, {"suffix", s.suffix}} {
		text, err := setting.text.Resolve(ctx)
		if err != nil {
			return err
		}
		props[setting.name] = statTextOrNull(text)
	}

	return nil
}

// statValue checks a value's type and dereferences a pointer, returning nil
// for a nil one.
func statValue(value any) (any, error) {
	if reflected := reflect.ValueOf(value); reflected.Kind() == reflect.Pointer {
		if reflected.IsNil() {
			return nil, nil
		}
		if isStatValueType(reflected.Type().Elem()) {
			value = reflected.Elem().Interface()
		}
	}
	if value != nil && !isStatValueType(reflect.TypeOf(value)) {
		return nil, statValueError(value)
	}

	return value, nil
}

func isBlankStatValue(value any) bool {
	if stringer, ok := value.(fmt.Stringer); ok {
		return strings.TrimSpace(stringer.String()) == ""
	}
	text := reflect.ValueOf(value)

	return value == nil || text.Kind() == reflect.String && strings.TrimSpace(text.String()) == ""
}

// isStatValueType reports whether values of the type, or what it points to,
// can be shown. The empty interface allows any of them.
func isStatValueType(value reflect.Type) bool {
	stringer := reflect.TypeFor[fmt.Stringer]()
	if value.Kind() == reflect.Interface {
		return value.NumMethod() == 0 || value.Implements(stringer)
	}
	if value.Kind() == reflect.Pointer && !value.Implements(stringer) {
		value = value.Elem()
	}
	if value.Implements(stringer) {
		return true
	}
	switch value.Kind() {
	case reflect.String, reflect.Bool, reflect.Float32, reflect.Float64,
		reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64,
		reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return true
	}

	return false
}

func isStatValueCallback(callback reflect.Type) bool {
	return callback.NumIn() == 1 && callback.In(0) == reflect.TypeFor[*Context]() && !callback.IsVariadic() &&
		callback.NumOut() == 2 && callback.Out(1) == reflect.TypeFor[error]() && isStatValueType(callback.Out(0))
}

func statValueError(value any) error {
	return fmt.Errorf("filament: a stat value must be text, a number, a bool, a filament.HTMLString, a pointer to one of these, nil or a func(*filament.Context) (T, error) returning one of these, got %T", value)
}

func newStatChart[T statChartValue](points []T) statChart {
	chart := statChart{values: make([]*float64, len(points))}
	for index, point := range points {
		switch point := any(point).(type) {
		case int:
			chart.values[index] = new(float64(point))
		case int64:
			chart.values[index] = new(float64(point))
		case float64:
			chart.values[index] = new(point)
		case *float64:
			if point != nil {
				chart.values[index] = new(*point)
			}
		case StatChartPoint:
			if point.Value != nil {
				chart.values[index] = new(*point.Value)
			}
			chart.labels = append(chart.labels, point.Label)
		}
	}

	return chart
}

func statChartUsing[T statChartValue](points func(*Context) ([]T, error)) Prop[statChart] {
	return NewProp[statChart](func(ctx *Context) (statChart, error) {
		values, err := points(ctx)

		return newStatChart(values), err
	})
}

// describeStatTrend compares the last point with the first, ignoring missing points.
func describeStatTrend(ctx *Context, values []*float64) any {
	var points []float64
	for _, value := range values {
		if value != nil {
			points = append(points, *value)
		}
	}
	if len(points) < 2 {
		return nil
	}

	switch cmp.Compare(points[len(points)-1], points[0]) {
	case 1:
		return localization.Get(ctx, "filament-widgets::stats-overview.stat.trend.up")
	case -1:
		return localization.Get(ctx, "filament-widgets::stats-overview.stat.trend.down")
	}

	return localization.Get(ctx, "filament-widgets::stats-overview.stat.trend.flat")
}

// resolveStatText returns plain text or a [HTMLString], or nil when it's blank or unset.
func resolveStatText(ctx *Context, setting any) (any, error) {
	switch text := setting.(type) {
	case Prop[string]:
		value, err := text.Resolve(ctx)
		if err != nil || strings.TrimSpace(value) == "" {
			return nil, err
		}

		return value, nil
	case Prop[HTMLString]:
		value, err := text.Resolve(ctx)
		if err != nil || strings.TrimSpace(string(value)) == "" {
			return nil, err
		}

		return value, nil
	}

	return nil, nil
}

func resolveStatColor(ctx *Context, setting Prop[Color]) (Color, error) {
	color, err := setting.Resolve(ctx)
	if err != nil || color == "" {
		return "", err
	}
	if !colorName.MatchString(string(color)) {
		return "", fmt.Errorf("filament: unsupported stat color [%q]", color)
	}

	return color, nil
}

func statTextOrNull(text string) any {
	if strings.TrimSpace(text) == "" {
		return nil
	}

	return text
}
