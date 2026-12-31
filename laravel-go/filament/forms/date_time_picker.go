package forms

import (
	"errors"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/date"
	"go.laravel.com/lang"
)

// DateTimePicker edits a date and time in the user's time zone.
type DateTimePicker struct{ picker[*DateTimePicker] }

var _ filament.Field = (*DateTimePicker)(nil)

type pickerFlag interface {
	bool | func(ctx *filament.Context) (bool, error)
}
type pickerText interface {
	string | func(ctx *filament.Context) (string, error)
}
type pickerNumber interface {
	int | func(ctx *filament.Context) (int, error)
}
type pickerDate interface {
	pickerText | time.Time | date.Date | func(ctx *filament.Context) (time.Time, error) | func(ctx *filament.Context) (date.Date, error)
}
type dynamicPickerDefault[T any] interface {
	func(ctx *filament.Context) (T, error) | filament.Expression[T]
}

type picker[Self any] struct {
	filament.FieldBase[Self]
	Affixes[Self]

	self               Self
	name               string
	dateOnly, timeOnly bool
	period             *dateRangeSettings

	native                 filament.Prop[bool]
	hasDate                filament.Prop[bool]
	hasTime                filament.Prop[bool]
	seconds                filament.Prop[bool]
	closeOnDateSelection   filament.Prop[bool]
	readOnly               filament.Prop[bool]
	placeholder            filament.Prop[string]
	format                 filament.Prop[string]
	displayFormat          filament.Prop[string]
	timezone               filament.Prop[string]
	locale                 filament.Prop[string]
	dateDisplay            filament.Prop[string]
	dateTimeDisplay        filament.Prop[string]
	dateTimeSecondsDisplay filament.Prop[string]
	timeDisplay            filament.Prop[string]
	timeSecondsDisplay     filament.Prop[string]
	firstDay               int
	minDate                filament.Prop[string]
	maxDate                filament.Prop[string]
	focusedDate            filament.Prop[string]
	disabledDates          filament.Prop[[]string]
	datalist               filament.Prop[[]string]
	hoursStep              filament.Prop[int]
	minutesStep            filament.Prop[int]
	secondsStep            filament.Prop[int]
	step                   filament.Prop[any]
	loadingPlaceholder     filament.Prop[filament.HTMLString]
	triggerAttributes      []filament.Prop[map[string]string]
}

// NewDateTimePicker returns a native date and time input with seconds.
func NewDateTimePicker(name string) *DateTimePicker {
	field := &DateTimePicker{}
	field.init(field, name, "date-time-picker")

	return field
}

// NewDateTimePickerFromAttribute uses the attribute's name, label, rules and access.
func NewDateTimePickerFromAttribute(attributeCase filament.HasAttribute) *DateTimePicker {
	return filament.FromAttribute(attributeCase, NewDateTimePicker)
}

// NewDateTimePickerFromPivotAttribute returns a date and time picker for a value on the link
// to the parent record, named pivot.{name}, with its attribute's label and
// rules, as [filament.FromPivotAttribute] describes.
func NewDateTimePickerFromPivotAttribute(attributeCase filament.HasAttribute) *DateTimePicker {
	return filament.FromPivotAttribute(attributeCase, NewDateTimePicker)
}

func (p *picker[Self]) init(self Self, name, kind string) {
	*p = picker[Self]{
		FieldBase: filament.NewFieldBase(self, kind, name), Affixes: NewAffixes(self),
		self: self, name: name, firstDay: 1,
		native: filament.NewProp[bool](true), hasDate: filament.NewProp[bool](true),
		hasTime: filament.NewProp[bool](true), seconds: filament.NewProp[bool](true),
		dateDisplay:            filament.NewProp[string]("Jan 2, 2006"),
		dateTimeDisplay:        filament.NewProp[string]("Jan 2, 2006 15:04"),
		dateTimeSecondsDisplay: filament.NewProp[string]("Jan 2, 2006 15:04:05"),
		timeDisplay:            filament.NewProp[string]("15:04"), timeSecondsDisplay: filament.NewProp[string](time.TimeOnly),
	}
	fields.DescribeInputUsing(self, func(bool) map[string]any { return map[string]any{"type": "string"} }, nil, nil)
}

// Default sets the initial date or clock time in the storage format.
func (p *picker[Self]) Default[V string | date.Date | time.Time | dynamicPickerDefault[string] | dynamicPickerDefault[date.Date] | dynamicPickerDefault[time.Time] | dynamicPickerDefault[any]](value V) Self {
	switch value := any(value).(type) {
	case func(*filament.Context) (string, error):
		return p.FieldBase.Default(pickerCallback(value))
	case func(*filament.Context) (date.Date, error):
		return p.FieldBase.Default(pickerCallback(value))
	case func(*filament.Context) (time.Time, error):
		return p.FieldBase.Default(pickerCallback(value))
	default:
		return p.FieldBase.Default(value)
	}
}

// Native selects the browser's input instead of the custom picker.
func (p *picker[Self]) Native[V pickerFlag](condition V) Self {
	if p.period == nil {
		p.native = filament.NewProp[bool](condition)
	}

	return p.self
}

// Date includes a calendar date. A TimePicker never includes one.
func (p *picker[Self]) Date[V pickerFlag](condition V) Self {
	if !p.timeOnly && p.period == nil {
		p.hasDate = filament.NewProp[bool](condition)
	}

	return p.self
}

// Time includes a clock. A date-only picker never includes one.
func (p *picker[Self]) Time[V pickerFlag](condition V) Self {
	if !p.dateOnly {
		p.hasTime = filament.NewProp[bool](condition)
	}

	return p.self
}

// Seconds shows the seconds input and includes seconds in the default layouts.
func (p *picker[Self]) Seconds[V pickerFlag](condition V) Self {
	p.seconds = filament.NewProp[bool](condition)

	return p.self
}

// CloseOnDateSelection closes the custom picker when the user finishes selecting dates.
func (p *picker[Self]) CloseOnDateSelection[V pickerFlag](condition V) Self {
	p.closeOnDateSelection = filament.NewProp[bool](condition)

	return p.self
}

// ReadOnly prevents editing but still allows focus and submission.
func (p *picker[Self]) ReadOnly[V pickerFlag | filament.Expression[bool]](condition V) Self {
	p.readOnly = filament.NewProp[bool](condition)

	return p.self
}

// Placeholder sets the hint shown while the picker is empty.
func (p *picker[Self]) Placeholder[V pickerText | filament.Expression[string]](text V) Self {
	p.placeholder = filament.NewProp[string](text)

	return p.self
}

// Format sets the Go layout for stored values.
func (p *picker[Self]) Format[V pickerText](layout V) Self {
	p.format = filament.NewProp[string](layout)

	return p.self
}

// WithoutFormat restores the storage layout for the active inputs.
func (p *picker[Self]) WithoutFormat() Self { return p.Format("") }

// DisplayFormat sets the localized Go layout shown by the custom picker.
func (p *picker[Self]) DisplayFormat[V pickerText](layout V) Self {
	p.displayFormat = filament.NewProp[string](layout)

	return p.self
}

// WithoutDisplayFormat restores the display layout for the active inputs.
func (p *picker[Self]) WithoutDisplayFormat() Self { return p.DisplayFormat("") }

// DefaultDateDisplayFormat sets the fallback layout for a date.
func (p *picker[Self]) DefaultDateDisplayFormat[V pickerText](layout V) Self {
	p.dateDisplay = filament.NewProp[string](layout)

	return p.self
}

// DefaultDateTimeDisplayFormat sets the fallback layout for a date and time without seconds.
func (p *picker[Self]) DefaultDateTimeDisplayFormat[V pickerText](layout V) Self {
	p.dateTimeDisplay = filament.NewProp[string](layout)

	return p.self
}

// DefaultDateTimeWithSecondsDisplayFormat sets the fallback layout for a date and time with seconds.
func (p *picker[Self]) DefaultDateTimeWithSecondsDisplayFormat[V pickerText](layout V) Self {
	p.dateTimeSecondsDisplay = filament.NewProp[string](layout)

	return p.self
}

// DefaultTimeDisplayFormat sets the fallback layout for a clock without seconds.
func (p *picker[Self]) DefaultTimeDisplayFormat[V pickerText](layout V) Self {
	p.timeDisplay = filament.NewProp[string](layout)

	return p.self
}

// DefaultTimeWithSecondsDisplayFormat sets the fallback layout for a clock with seconds.
func (p *picker[Self]) DefaultTimeWithSecondsDisplayFormat[V pickerText](layout V) Self {
	p.timeSecondsDisplay = filament.NewProp[string](layout)

	return p.self
}

// Timezone sets the display location for timed values. Storage uses UTC.
func (p *picker[Self]) Timezone[V pickerText](name V) Self {
	p.timezone = filament.NewProp[string](name)

	return p.self
}

// WithoutTimezone restores UTC.
func (p *picker[Self]) WithoutTimezone() Self { return p.Timezone("") }

// Locale sets the custom calendar and display language for this field only.
func (p *picker[Self]) Locale[V pickerText](locale V) Self {
	p.locale = filament.NewProp[string](locale)

	return p.self
}

// WithoutLocale restores the request locale.
func (p *picker[Self]) WithoutLocale() Self { return p.Locale("") }

// FirstDayOfWeek starts the custom calendar on day, with Sunday at 0 or 7.
func (p *picker[Self]) FirstDayOfWeek(day int) Self {
	if day < 0 || day > 7 {
		day = 1
	}
	p.firstDay = day

	return p.self
}

// ResetFirstDayOfWeek restores the default Monday start.
func (p *picker[Self]) ResetFirstDayOfWeek() Self { return p.FirstDayOfWeek(1) }

// WeekStartsOnMonday starts each week on Monday.
func (p *picker[Self]) WeekStartsOnMonday() Self { return p.FirstDayOfWeek(1) }

// WeekStartsOnSunday starts each week on Sunday.
func (p *picker[Self]) WeekStartsOnSunday() Self { return p.FirstDayOfWeek(7) }

// DefaultFocusedDate focuses a date in an empty custom calendar without selecting it.
func (p *picker[Self]) DefaultFocusedDate[V pickerDate](value V) Self {
	p.focusedDate = pickerDateProp(value, time.RFC3339Nano)

	return p.self
}

// WithoutDefaultFocusedDate restores the calendar's initial focus.
func (p *picker[Self]) WithoutDefaultFocusedDate() Self { return p.DefaultFocusedDate("") }

// MinDate sets the earliest date or time allowed, inclusive.
func (p *picker[Self]) MinDate[V pickerDate](value V) Self {
	p.minDate = pickerDateProp(value, time.RFC3339Nano)

	return p.self
}

// WithoutMinDate removes the lower bound.
func (p *picker[Self]) WithoutMinDate() Self { return p.MinDate("") }

// MaxDate sets the latest date or time allowed, inclusive.
func (p *picker[Self]) MaxDate[V pickerDate](value V) Self {
	p.maxDate = pickerDateProp(value, time.RFC3339Nano)

	return p.self
}

// WithoutMaxDate removes the upper bound.
func (p *picker[Self]) WithoutMaxDate() Self { return p.MaxDate("") }

// DisabledDates excludes calendar dates, including those inside a range.
func (p *picker[Self]) DisabledDates[V []string | []date.Date | []time.Time | func(*filament.Context) ([]string, error) | func(*filament.Context) ([]date.Date, error) | func(*filament.Context) ([]time.Time, error)](values V) Self {
	switch values := any(values).(type) {
	case []date.Date:
		p.disabledDates = filament.NewProp[[]string](calendarDates(values))
	case []time.Time:
		p.disabledDates = filament.NewProp[[]string](calendarDates(values))
	case func(*filament.Context) ([]date.Date, error):
		p.disabledDates = calendarDatesUsing(values)
	case func(*filament.Context) ([]time.Time, error):
		p.disabledDates = calendarDatesUsing(values)
	default:
		p.disabledDates = filament.NewProp[[]string](values)
	}

	return p.self
}

// HoursStep sets the interval between hours.
func (p *picker[Self]) HoursStep[V pickerNumber](hours V) Self {
	p.hoursStep = filament.NewProp[int](hours)

	return p.self
}

// WithoutHoursStep restores one-hour intervals.
func (p *picker[Self]) WithoutHoursStep() Self { return p.HoursStep(1) }

// MinutesStep sets the interval between minutes.
func (p *picker[Self]) MinutesStep[V pickerNumber](minutes V) Self {
	p.minutesStep = filament.NewProp[int](minutes)

	return p.self
}

// WithoutMinutesStep restores one-minute intervals.
func (p *picker[Self]) WithoutMinutesStep() Self { return p.MinutesStep(1) }

// SecondsStep sets the interval between seconds.
func (p *picker[Self]) SecondsStep[V pickerNumber](seconds V) Self {
	p.secondsStep = filament.NewProp[int](seconds)

	return p.self
}

// WithoutSecondsStep restores one-second intervals.
func (p *picker[Self]) WithoutSecondsStep() Self { return p.SecondsStep(1) }

// Step overrides the native interval in seconds or, for a date, days. "any" disables it.
func (p *picker[Self]) Step[V pickerNumber | pickerText | float64 | func(*filament.Context) (float64, error)](interval V) Self {
	switch interval := any(interval).(type) {
	case func(*filament.Context) (int, error):
		p.step = filament.NewProp[any](pickerCallback(interval))
	case func(*filament.Context) (float64, error):
		p.step = filament.NewProp[any](pickerCallback(interval))
	case func(*filament.Context) (string, error):
		p.step = filament.NewProp[any](pickerCallback(interval))
	default:
		p.step = filament.NewProp[any](interval)
	}

	return p.self
}

// WithoutStep derives the native step from the clock settings again.
func (p *picker[Self]) WithoutStep() Self { return p.Step("") }

// Datalist suggests values on an editable native input without restricting it to them.
func (p *picker[Self]) Datalist[V []string | func(*filament.Context) ([]string, error)](values V) Self {
	p.datalist = filament.NewProp[[]string](values)

	return p.self
}

// WithoutDatalist removes the suggestions.
func (p *picker[Self]) WithoutDatalist() Self { return p.Datalist([]string{}) }

// LoadingPlaceholder shows trusted decorative HTML while the custom picker loads.
func (p *picker[Self]) LoadingPlaceholder[V filament.HTMLString | func(*filament.Context) (filament.HTMLString, error)](html V) Self {
	p.loadingPlaceholder = filament.NewProp[filament.HTMLString](html)

	return p.self
}

// WithoutLoadingPlaceholder restores the default loading placeholder.
func (p *picker[Self]) WithoutLoadingPlaceholder() Self {
	return p.LoadingPlaceholder(filament.HTMLString(""))
}

// ExtraTriggerAttributes replaces attributes on the custom picker's trigger.
func (p *picker[Self]) ExtraTriggerAttributes[V map[string]string | func(*filament.Context) (map[string]string, error)](attributes V) Self {
	p.triggerAttributes = nil

	return p.MergeExtraTriggerAttributes(attributes)
}

// MergeExtraTriggerAttributes joins classes and replaces other attributes by name.
func (p *picker[Self]) MergeExtraTriggerAttributes[V map[string]string | func(*filament.Context) (map[string]string, error)](attributes V) Self {
	p.triggerAttributes = append(p.triggerAttributes, filament.NewProp[map[string]string](attributes))

	return p.self
}

// Validate checks fixed picker settings without evaluating callbacks.
func (p *picker[Self]) Validate() error {
	if err := p.FieldBase.Validate(); err != nil {
		return err
	}
	hasDate, fixedDate := p.hasDate.Value()
	hasTime, fixedTime := p.hasTime.Value()
	if fixedDate && fixedTime && !hasDate && !hasTime {
		return errEmptyPicker
	}
	if step, fixed := p.step.Value(); fixed && !validPickerStep(step) {
		return errPickerStep
	}
	if p.period != nil {
		if presets, fixed := p.period.presets.Value(); fixed {
			_, err := resolvePresets(nil, presets)

			return err
		}
	}

	return nil
}

// Methods formats custom picker edits without changing form state.
func (p *picker[Self]) Methods() map[string]filament.Method {
	return map[string]filament.Method{"format": filament.NewMethod(func(ctx *filament.Context, arguments struct {
		Value any `json:"value,omitempty"`
	},
	) (any, error) {
		state, err := p.state(ctx)
		if err != nil {
			return nil, err
		}
		locale, err := p.displayLocale(ctx)
		if err != nil {
			return nil, err
		}

		return p.displayText(ctx, state, arguments.Value, locale)
	})}
}

// Props returns the native input settings or the custom picker's calendar and clock.
func (p *picker[Self]) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	state, err := p.state(ctx)
	if err != nil {
		return nil, err
	}
	native, err := p.native.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	readOnly, err := p.readOnly.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	minimum, maximum, err := p.limits(ctx, state)
	if err != nil {
		return nil, err
	}

	props := p.AffixProps()
	props["placeholder"] = filament.MapProp(p.placeholder, wire.TextOrNull)
	props["readOnly"] = filament.ResolvedProp(readOnly, p.readOnly)
	props["native"], props["date"], props["time"], props["seconds"] = native, state.hasDate, state.hasTime, state.seconds
	props["minDate"], props["maxDate"] = wire.TextOrNull(minimum.local), wire.TextOrNull(maximum.local)
	if native {
		props["datalist"] = []string{}
		if !fields.IsLocked(field) && (!readOnly || fields.PropExpression(p.readOnly) != nil) {
			props["datalist"] = filament.MapProp(p.datalist, func(values []string) any { return append([]string{}, values...) })
		}
		props["step"], err = p.nativeStep(ctx, state)
		// A native input can't order repeated times by instant or step from an omitted minimum.
		if minimum.repeated(state) {
			props["minDate"], props["step"] = nil, "any"
		}
		if maximum.repeated(state) {
			props["maxDate"] = nil
		}

		return props, err
	}

	locale, err := p.displayLocale(ctx)
	if err != nil {
		return nil, err
	}
	value := ctx.Get(p.name)
	text, err := p.displayText(ctx, state, value, locale)
	if err != nil {
		return nil, err
	}
	focus, err := p.focusedDate.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	steps, err := p.clockSteps(ctx)
	if err != nil {
		return nil, err
	}
	disabled, err := p.unavailable(ctx)
	if err != nil {
		return nil, err
	}
	attributes, err := fields.ResolveAttributes(ctx, p.triggerAttributes)
	if err != nil {
		return nil, err
	}
	if len(attributes) > 0 {
		props["extraTriggerAttributes"] = attributes
	}
	props["locale"], props["displayValue"], props["displayText"] = locale, value, text
	props["firstDayOfWeek"], props["closeOnDateSelection"] = p.firstDay, p.closeOnDateSelection
	props["hoursStep"], props["minutesStep"], props["secondsStep"] = steps.hours, steps.minutes, steps.seconds
	props["defaultFocusedDate"], props["disabledDates"] = state.fill(focus), disabled
	props["loadingPlaceholder"] = filament.MapProp(p.loadingPlaceholder, func(html filament.HTMLString) any { return wire.TextOrNull(string(html)) })
	if p.period != nil {
		err = p.period.addProps(ctx, props)
	}

	return props, err
}

var errEmptyPicker = errors.New("filament: a picker must include a date or time")

func pickerCallback[T any](callback func(*filament.Context) (T, error)) func(*filament.Context) (any, error) {
	return func(ctx *filament.Context) (any, error) { return callback(ctx) }
}

func (p *picker[Self]) displayLocale(ctx *filament.Context) (string, error) {
	locale, err := p.locale.Resolve(ctx)
	if err != nil || strings.TrimSpace(locale) != "" {
		return locale, err
	}

	return lang.Locale(ctx), nil
}
