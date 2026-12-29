package forms

import (
	"errors"
	"fmt"
	"math"
	"math/big"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/dates"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/date"
)

var (
	errPickerStep = errors.New("filament: a picker step must be positive or `any`")
	pickerOffset  = regexp.MustCompile(`(Z|[+-]\d{2}:\d{2})$`)
	decimalStep   = regexp.MustCompile(`^([0-9]+(\.[0-9]+)?|\.[0-9]+)([eE][+-]?[0-9]+)?$`)
)

type clockSteps struct{ hours, minutes, seconds int }

// ValidateState checks the browser value, bounds, excluded dates and selection intervals.
func (p *picker[Self]) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil || p.period == nil && value == "" {
		return field.RequiredError(nil), nil
	}
	state, err := p.state(ctx)
	if err != nil {
		return "", err
	}
	start, end, ok := state.selection(value)
	if !ok {
		return field.ValidationMessage("date", localization.Get(ctx, "The :attribute field must be a valid date.")), nil
	}
	minimum, maximum, err := p.limits(ctx, state)
	if err != nil {
		return "", err
	}
	if minimum.local != "" && minimum.compare(start, state.layout) > 0 {
		message := field.ValidationMessage("after_or_equal", localization.Get(ctx, "The :attribute field must be a date after or equal to :date."))

		return localization.Replace(message, "date", minimum.local), nil
	}
	if maximum.local != "" && maximum.compare(end, state.layout) < 0 {
		message := field.ValidationMessage("before_or_equal", localization.Get(ctx, "The :attribute field must be a date before or equal to :date."))

		return localization.Replace(message, "date", maximum.local), nil
	}
	if state.hasDate {
		unavailable, err := p.unavailable(ctx)
		if err != nil {
			return "", err
		}
		first, last := start.Format(time.DateOnly), end.Format(time.DateOnly)
		for _, day := range unavailable {
			if day >= first && day <= last {
				return field.ValidationMessage("not_in", localization.Get(ctx, "The selected :attribute is invalid.")), nil
			}
		}
	}
	if p.period != nil {
		return p.period.validateDays(ctx, field, date.Of(start).DaysUntil(date.Of(end))+1)
	}

	native, err := p.native.Resolve(ctx)
	if err != nil {
		return "", err
	}
	if native {
		step, err := p.nativeStep(ctx, state)
		if err != nil {
			return "", err
		}
		ok = state.onStep(start, minimum.local, step)
	} else if state.hasTime {
		steps, err := p.clockSteps(ctx)
		if err != nil {
			return "", err
		}
		ok = start.Hour()%steps.hours == 0 && start.Minute()%steps.minutes == 0 && (!state.seconds || start.Second()%steps.seconds == 0)
	}
	if !ok {
		return field.ValidationMessage("in", localization.Get(ctx, "The selected :attribute is invalid.")), nil
	}

	return "", nil
}

func (r *dateRangeSettings) validateDays(ctx *filament.Context, field filament.ResolvedField, days int) (string, error) {
	if r.minDays != nil {
		minimum, err := r.minDays.Resolve(ctx)
		if err != nil {
			return "", err
		}
		if days < minimum {
			message := field.ValidationMessage("min", localization.Get(ctx, "filament-forms::components.date_range_picker.validation.min_days"))

			return localization.Replace(message, "min", minimum), nil
		}
	}
	if r.maxDays != nil {
		maximum, err := r.maxDays.Resolve(ctx)
		if err != nil {
			return "", err
		}
		if days > maximum {
			message := field.ValidationMessage("max", localization.Get(ctx, "filament-forms::components.date_range_picker.validation.max_days"))

			return localization.Replace(message, "max", maximum), nil
		}
	}

	return "", nil
}

type dateLimit struct {
	local, utc string
}

func (limit dateLimit) repeated(state dateTimeState) bool {
	if limit.utc == "" {
		return false
	}
	wall, err := time.Parse(state.layout, limit.local)

	return err == nil && len(state.instants(wall)) > 1
}

func (limit dateLimit) compare(value time.Time, layout string) int {
	// Distinguish the two occurrences of a repeated hour for an explicit instant.
	if limit.utc != "" {
		return strings.Compare(limit.utc, value.UTC().Format(layout))
	}

	return strings.Compare(limit.local, value.Format(layout))
}

func (p *picker[Self]) limits(ctx *filament.Context, state dateTimeState) (dateLimit, dateLimit, error) {
	limit := func(setting filament.Prop[string]) (dateLimit, error) {
		value, err := setting.Resolve(ctx)
		if err != nil || strings.TrimSpace(value) == "" {
			return dateLimit{}, err
		}
		moment, ok := state.read(value, state.layout)
		if !ok {
			return dateLimit{}, fmt.Errorf("filament: invalid picker limit %q", value)
		}
		var bound dateLimit
		if state.hasTime && pickerOffset.MatchString(value) {
			moment = moment.In(state.zone)
			if state.hasDate {
				bound.utc = moment.UTC().Format(state.layout)
			}
		}
		bound.local = moment.Format(state.layout)

		return bound, nil
	}
	minimum, err := limit(p.minDate)
	if err != nil {
		return dateLimit{}, dateLimit{}, err
	}
	maximum, err := limit(p.maxDate)

	return minimum, maximum, err
}

func (p *picker[Self]) unavailable(ctx *filament.Context) ([]string, error) {
	values, err := p.disabledDates.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	days := make([]string, len(values))
	for index, value := range values {
		day, ok := dates.Parse(value)
		if !ok || day.Year() < 1 {
			return nil, fmt.Errorf("filament: invalid disabled date %q", value)
		}
		days[index] = day.Format(time.DateOnly)
	}

	return days, nil
}

func (p *picker[Self]) clockSteps(ctx *filament.Context) (clockSteps, error) {
	hours, err := p.hoursStep.Resolve(ctx)
	if err != nil {
		return clockSteps{}, err
	}
	minutes, err := p.minutesStep.Resolve(ctx)
	if err != nil {
		return clockSteps{}, err
	}
	seconds, err := p.secondsStep.Resolve(ctx)

	return clockSteps{max(1, hours), max(1, minutes), max(1, seconds)}, err
}

func (p *picker[Self]) nativeStep(ctx *filament.Context, state dateTimeState) (any, error) {
	step, err := p.step.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if step != nil && step != "" {
		if !validPickerStep(step) {
			return nil, errPickerStep
		}

		return step, nil
	}
	if !state.hasTime {
		return nil, nil
	}
	steps, err := p.clockSteps(ctx)
	if err != nil {
		return nil, err
	}
	switch {
	case steps.seconds > 1:
		return steps.seconds, nil
	case steps.minutes > 1:
		return steps.minutes * 60, nil
	case steps.hours > 1:
		return steps.hours * 3600, nil
	case state.seconds:
		return 1, nil
	default:
		return nil, nil
	}
}

func validPickerStep(step any) bool {
	if step == nil || step == "" || step == "any" {
		return true
	}
	text := fmt.Sprint(step)
	number, err := strconv.ParseFloat(text, 64)

	return err == nil && number > 0 && !math.IsInf(number, 0) && decimalStep.MatchString(text)
}

func (s dateTimeState) onStep(moment time.Time, minimum string, step any) bool {
	if step == nil || step == "any" {
		return true
	}
	// Native inputs count wall-clock seconds (days for dates), not elapsed time across a DST change.
	wall := func(moment time.Time) int64 {
		year, month, day := moment.Date()
		if !s.hasDate {
			year, month, day = 1970, 1, 1
		}

		return time.Date(year, month, day, moment.Hour(), moment.Minute(), moment.Second(), moment.Nanosecond(), time.UTC).UnixMilli()
	}
	delta := wall(moment)
	if minimum != "" {
		base, err := time.Parse(s.layout, minimum)
		if err != nil {
			return false
		}
		delta -= wall(base)
	}
	unit := int64(1000)
	if !s.hasTime {
		unit = (24 * time.Hour).Milliseconds()
	}
	interval, ok := new(big.Rat).SetString(fmt.Sprint(step))

	return ok && interval.Sign() > 0 && new(big.Rat).Quo(big.NewRat(delta, unit), interval).IsInt()
}
