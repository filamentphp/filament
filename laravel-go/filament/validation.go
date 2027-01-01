package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"math/big"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// The shortcuts below add Laravel Go's rules, or Filament's own where Laravel
// Go compares with a Go struct field, to [FieldBase.Rules], with Laravel's
// messages, which [FieldBase.ValidationMessages] replaces by rule name, such
// as "starts_with". A path to another field resolves as [Context.Get] does:
// relative to the field's container, each leading `../` leaves one level and
// a leading `/` starts from the form. Messages name the other field by the
// last level of its path, with `_` as a space, so "/billing_email" reads
// "billing email". Add a shortcut's rule conditionally in a Rules callback,
// such as with rule.When.

// Alpha accepts only letters, as rule.Alpha does.
func (f *FieldBase[Self]) Alpha() Self { return f.Rule(rule.Alpha) }

// AlphaDash accepts only letters, numbers, dashes and underscores, as
// rule.AlphaDash does.
func (f *FieldBase[Self]) AlphaDash() Self { return f.Rule(rule.AlphaDash) }

// AlphaNum accepts only letters and numbers, as rule.AlphaNum does.
func (f *FieldBase[Self]) AlphaNum() Self { return f.Rule(rule.AlphaNum) }

// ASCII accepts only single-byte characters, as rule.ASCII does.
func (f *FieldBase[Self]) ASCII() Self { return f.Rule(rule.ASCII) }

// Confirmed requires the value to match the sibling named after the field
// with a `_confirmation` suffix, such as `password_confirmation`.
func (f *FieldBase[Self]) Confirmed() Self { return f.Rule(rule.Confirmed) }

// Filled requires a value that isn't blank when the browser sends the field.
func (f *FieldBase[Self]) Filled() Self { return f.Rule(rule.Filled) }

// HexColor accepts only hexadecimal colors, such as #ff8800.
func (f *FieldBase[Self]) HexColor() Self { return f.Rule(rule.HexColor) }

// IP accepts only IP addresses.
func (f *FieldBase[Self]) IP() Self { return f.Rule(rule.IP) }

// IPv4 accepts only IPv4 addresses.
func (f *FieldBase[Self]) IPv4() Self { return f.Rule(rule.IPv4) }

// IPv6 accepts only IPv6 addresses.
func (f *FieldBase[Self]) IPv6() Self { return f.Rule(rule.IPv6) }

// JSON accepts only valid JSON text.
func (f *FieldBase[Self]) JSON() Self { return f.Rule(rule.JSON) }

// MACAddress accepts only MAC addresses.
func (f *FieldBase[Self]) MACAddress() Self { return f.Rule(rule.MACAddress) }

// Prohibited requires the field to be blank.
func (f *FieldBase[Self]) Prohibited() Self { return f.Rule(rule.Prohibited) }

// String accepts only text.
func (f *FieldBase[Self]) String() Self { return f.Rule(rule.String) }

// ULID accepts only ULIDs.
func (f *FieldBase[Self]) ULID() Self { return f.Rule(rule.ULID) }

// UUID accepts only UUIDs.
func (f *FieldBase[Self]) UUID() Self { return f.Rule(rule.UUID) }

// Nullable lets the field be blank, the opposite of Required(true).
func (f *FieldBase[Self]) Nullable() Self { return f.Required(false) }

// StartsWith requires text that starts with one of prefixes.
func (f *FieldBase[Self]) StartsWith(prefixes ...string) Self {
	return f.Rule(rule.StartsWith(prefixes...))
}

// EndsWith requires text that ends with one of suffixes.
func (f *FieldBase[Self]) EndsWith(suffixes ...string) Self {
	return f.Rule(rule.EndsWith(suffixes...))
}

// DoesntStartWith requires text that starts with none of prefixes.
func (f *FieldBase[Self]) DoesntStartWith(prefixes ...string) Self {
	return f.Rule(rule.DoesntStartWith(prefixes...))
}

// DoesntEndWith requires text that ends with none of suffixes.
func (f *FieldBase[Self]) DoesntEndWith(suffixes ...string) Self {
	return f.Rule(rule.DoesntEndWith(suffixes...))
}

// In requires the value, or each of a list's values, to be one of values: a
// list, or a callback that works it out from ctx each time the form submits.
// No values add no rule. Calling it again replaces the values.
func (f *FieldBase[Self]) In[V []string | func(ctx *Context) ([]string, error)](values V) Self {
	f.in = NewProp[[]string](values)
	if fixedValues, ok := any(values).([]string); ok {
		f.in = fixed(slices.Clone(fixedValues))
	}

	return f.self
}

// NotIn requires the value, or each of a list's values, to be none of
// values, as In takes them.
func (f *FieldBase[Self]) NotIn[V []string | func(ctx *Context) ([]string, error)](values V) Self {
	setting := NewProp[[]string](values)
	if fixedValues, ok := any(values).([]string); ok {
		setting = fixed(slices.Clone(fixedValues))
	}

	return f.Rules(func(ctx *Context) ([]validation.Rule, error) {
		values, err := setting.Resolve(ctx)
		if err != nil || len(values) == 0 {
			return nil, err
		}

		return []validation.Rule{emptyListPasses{rule.NotIn(values...)}}, nil
	})
}

// MultipleOf requires a number that is a multiple of value.
func (f *FieldBase[Self]) MultipleOf(value float64) Self {
	return f.Rule(rule.MultipleOf(value))
}

// Regex requires text that matches pattern, in Go's regexp syntax without
// delimiters, such as `^[A-Z]{3}$`. It panics if pattern isn't valid. Calling
// it again replaces the pattern, and "" removes it.
func (f *FieldBase[Self]) Regex(pattern string) Self {
	f.regex = nil
	if pattern != "" {
		f.regex = rule.Regex(pattern)
	}

	return f.self
}

// NotRegex requires text that doesn't match pattern, as Regex takes it.
func (f *FieldBase[Self]) NotRegex(pattern string) Self {
	return f.Rule(rule.NotRegex(pattern))
}

// After requires a date after the one in the field at the path other, a
// fixed [time.Time] or [date.Date], or one a callback works out from ctx each
// time the form submits, such as date.Today(ctx).AddDays(1) for "tomorrow".
func (f *FieldBase[Self]) After[V string | time.Time | date.Date | func(ctx *Context) (date.Date, error) | func(ctx *Context) (time.Time, error)](other V) Self {
	return f.dateRule(any(other), rule.After, func(order int) bool { return order > 0 })
}

// AfterOrEqual requires a date on or after other, as After takes it.
func (f *FieldBase[Self]) AfterOrEqual[V string | time.Time | date.Date | func(ctx *Context) (date.Date, error) | func(ctx *Context) (time.Time, error)](other V) Self {
	return f.dateRule(any(other), rule.AfterOrEqual, func(order int) bool { return order >= 0 })
}

// Before requires a date before other, as After takes it.
func (f *FieldBase[Self]) Before[V string | time.Time | date.Date | func(ctx *Context) (date.Date, error) | func(ctx *Context) (time.Time, error)](other V) Self {
	return f.dateRule(any(other), rule.Before, func(order int) bool { return order < 0 })
}

// BeforeOrEqual requires a date on or before other, as After takes it.
func (f *FieldBase[Self]) BeforeOrEqual[V string | time.Time | date.Date | func(ctx *Context) (date.Date, error) | func(ctx *Context) (time.Time, error)](other V) Self {
	return f.dateRule(any(other), rule.BeforeOrEqual, func(order int) bool { return order <= 0 })
}

// Different requires a value that differs from the field at the path other.
func (f *FieldBase[Self]) Different(other string) Self {
	return f.Rule(comparison(other, rule.Different[any]))
}

// Same requires a value that matches the field at the path other.
func (f *FieldBase[Self]) Same(other string) Self {
	return f.Rule(comparison(other, rule.Same[any]))
}

// GT requires a size greater than the field at the path other's: a number's
// value, text's length or a list's count. A field whose [Field.IsNumeric]
// is true compares values that read as numbers as numbers.
func (f *FieldBase[Self]) GT(other string) Self {
	return f.Rule(sizeComparison("gt", other, rule.GT[any], func(order int) bool { return order > 0 }))
}

// GTE requires a size greater than or equal to the field at the path other's.
func (f *FieldBase[Self]) GTE(other string) Self {
	return f.Rule(sizeComparison("gte", other, rule.GTE[any], func(order int) bool { return order >= 0 }))
}

// LT requires a size less than the field at the path other's.
func (f *FieldBase[Self]) LT(other string) Self {
	return f.Rule(sizeComparison("lt", other, rule.LT[any], func(order int) bool { return order < 0 }))
}

// LTE requires a size less than or equal to the field at the path other's.
func (f *FieldBase[Self]) LTE(other string) Self {
	return f.Rule(sizeComparison("lte", other, rule.LTE[any], func(order int) bool { return order <= 0 }))
}

// RequiredIf requires a value while the field at the path other holds value,
// or one of its values when it's a slice, compared as text.
func (f *FieldBase[Self]) RequiredIf(other string, value any) Self {
	return f.Rule(valueComparison("required_if", other, value, true))
}

// RequiredUnless requires a value unless the field at the path other holds
// value, as RequiredIf takes it.
func (f *FieldBase[Self]) RequiredUnless(other string, value any) Self {
	return f.Rule(valueComparison("required_unless", other, value, false))
}

// ProhibitedIf requires the field to be blank while the field at the path
// other holds value, as RequiredIf takes it.
func (f *FieldBase[Self]) ProhibitedIf(other string, value any) Self {
	return f.Rule(valueComparison("prohibited_if", other, value, true))
}

// ProhibitedUnless requires the field to be blank unless the field at the
// path other holds value, as RequiredIf takes it.
func (f *FieldBase[Self]) ProhibitedUnless(other string, value any) Self {
	return f.Rule(valueComparison("prohibited_unless", other, value, false))
}

// RequiredIfAccepted requires a value while the field at the path other is
// accepted: "yes", "on", "1", 1, true or "true".
func (f *FieldBase[Self]) RequiredIfAccepted(other string) Self {
	return f.Rule(presenceComparison("required_if_accepted", []string{other}, func(others []validation.Field) bool {
		return slices.Contains([]string{"yes", "on", "1", "true"}, ruleText(others[0].Value))
	}))
}

// RequiredIfDeclined requires a value while the field at the path other is
// declined: "no", "off", "0", 0, false or "false".
func (f *FieldBase[Self]) RequiredIfDeclined(other string) Self {
	return f.Rule(presenceComparison("required_if_declined", []string{other}, func(others []validation.Field) bool {
		return slices.Contains([]string{"no", "off", "0", "false"}, ruleText(others[0].Value))
	}))
}

// RequiredWith requires a value while any of the fields at the paths others
// has one.
func (f *FieldBase[Self]) RequiredWith(others ...string) Self {
	return f.Rule(presenceComparison("required_with", others, func(others []validation.Field) bool {
		return slices.ContainsFunc(others, isFilled)
	}))
}

// RequiredWithAll requires a value while all of the fields at the paths
// others have one.
func (f *FieldBase[Self]) RequiredWithAll(others ...string) Self {
	return f.Rule(presenceComparison("required_with_all", others, func(others []validation.Field) bool {
		return !slices.ContainsFunc(others, validation.Field.Empty)
	}))
}

// RequiredWithout requires a value while any of the fields at the paths
// others is blank.
func (f *FieldBase[Self]) RequiredWithout(others ...string) Self {
	return f.Rule(presenceComparison("required_without", others, func(others []validation.Field) bool {
		return slices.ContainsFunc(others, validation.Field.Empty)
	}))
}

// RequiredWithoutAll requires a value while all of the fields at the paths
// others are blank.
func (f *FieldBase[Self]) RequiredWithoutAll(others ...string) Self {
	return f.Rule(presenceComparison("required_without_all", others, func(others []validation.Field) bool {
		return !slices.ContainsFunc(others, isFilled)
	}))
}

// Prohibits requires the fields at the paths others to be blank while this
// field has a value.
func (f *FieldBase[Self]) Prohibits(others ...string) Self {
	return f.Rule(otherFieldsRule{paths: others, bind: func(keys []string, _ []*any, _ bool) validation.Rule {
		return othersRule{name: "prohibits", keys: keys, check: func(field validation.Field, others []validation.Field) (bool, map[string]string) {
			return field.Empty() || !slices.ContainsFunc(others, isFilled), map[string]string{"other": joinLabels(others)}
		}}
	}})
}

// Distinct requires a value that differs from the same field's in the other
// items of the repeater around it, even through layout components. A bool
// allows one item to be true, failing "distinct.only_one_must_be_selected"
// otherwise, and when required with sibling items, needs one, failing
// "distinct.must_be_selected". A list fails "distinct" when it shares a
// value with another item's. A blank value, or a field outside a repeater,
// passes.
func (f *FieldBase[Self]) Distinct() Self {
	return f.distinctWhen(fixed(true))
}

// distinctWhen adds the rule Distinct adds, which applies while condition
// holds.
func (f *FieldBase[Self]) distinctWhen(condition Prop[bool]) Self {
	settings := &f.fieldSettings

	return f.Rules(func(ctx *Context) ([]validation.Rule, error) {
		if ctx.ParentRepeater() == nil {
			return nil, nil
		}

		if applies, err := condition.Resolve(ctx); err != nil || !applies {
			return nil, err
		}

		required, err := settings.required.Resolve(ctx)
		if err != nil {
			return nil, err
		}

		return []validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
			if blank(field.Value) {
				return nil
			}
			siblings := f.siblingRepeaterItemStates(ctx, ctx.where.validationValues)
			if ctx.where.validatingItem {
				if err := normalizeDistinctSiblings(ctx, siblings); err != nil {
					return err
				}
			}

			return distinctFailure(field.Value, slices.Collect(maps.Values(siblings)), required)
		})}, nil
	})
}

// An item action compares against the other items without validating or
// submitting them. Resolve only the matching fields, using each item's schema.
func normalizeDistinctSiblings(ctx *Context, siblings map[string]any) error {
	resolved := ctx.where.tree
	for path, value := range siblings {
		for _, index := range resolved.fieldsAt(path) {
			here := resolved.contextFor(ctx, index, ctx.State)
			if here.repeater.path != ctx.repeater.path || here.repeater.field.base() != ctx.repeater.field.base() {
				continue
			}
			field := resolved.entries[index].field
			cleaned, err := field.normalizeState(here, value)
			if err != nil {
				return err
			}
			if siblings[path], err = field.toSubmitted(here, ctx.State, cleaned); err != nil {
				return err
			}
		}
	}

	return nil
}

// siblingRepeaterItemStates returns the field's value in each other item of
// the repeater around it, even through layout components, keyed by the
// field's state path in that item. Outside a repeater it's empty.
func (f *FieldBase[Self]) siblingRepeaterItemStates(ctx *Context, state *FormState) map[string]any {
	if ctx.ParentRepeater() == nil {
		return nil
	}

	repeater, itemKey := ctx.ParentRepeaterStatePath(), ctx.ParentRepeaterItemKey()
	path := strings.TrimPrefix(cmp.Or(ctx.where.path, f.name), repeater+"."+itemKey+".")
	states := map[string]any{}

	items, _ := state.Get(repeater).(Items)
	for _, item := range items {
		if item.Key != itemKey {
			states[repeater+"."+item.Key+"."+path], _ = getPath(item.Values, path)
		}
	}

	return states
}

// siblingField is a field built on [FieldBase], which internal/fields reaches.
type siblingField interface {
	siblingRepeaterItemStates(ctx *Context, state *FormState) map[string]any
	distinctWhenCondition(condition Prop[bool])
}

func (f *FieldBase[Self]) distinctWhenCondition(condition Prop[bool]) { f.distinctWhen(condition) }

func init() {
	fields.SiblingRepeaterItemStates = func(ctx context.Context, field any, skipLaterUpdates bool) map[string]any {
		c, isContext := ctx.(*Context)
		sibling, isField := field.(siblingField)
		if !isContext || !isField {
			return nil
		}

		states := sibling.siblingRepeaterItemStates(c, c.State)
		if skipLaterUpdates {
			for _, path := range c.laterUpdates {
				delete(states, path)
			}
		}

		return states
	}
	fields.DistinctWhen = func(field any, condition any) {
		sibling, isField := field.(siblingField)
		prop, isProp := condition.(Prop[bool])
		if isField && isProp {
			sibling.distinctWhenCondition(prop)
		}
	}
}

// databaseRules holds what the setters prefixed Unique, Exists and Scoped set,
// which the rules of [FieldBase.Unique], [FieldBase.Exists] and their scoped
// forms read when the form submits, so the setters work in any order.
type databaseRules struct {
	// unique, exists, scopedUnique and scopedExists are 1 more than the
	// index in rules of the rules their methods add, or 0.
	unique, exists               int
	scopedUnique, scopedExists   int
	uniqueColumn                 string
	existsColumn                 string
	uniqueIgnoreRecord           *Prop[bool]
	uniqueIgnoresDefault         Prop[bool]
	uniqueIgnorable              any
	uniqueModifyRuleUsing        any
	existsModifyRuleUsing        any
	scopedUniqueModifyQueryUsing any
	scopedExistsModifyQueryUsing any
}

// setRules replaces the rules at index, 1 more than their index in rules,
// or adds them and sets index.
func (f *fieldSettings) setRules(index *int, rules func(ctx *Context) ([]validation.Rule, error)) {
	if *index > 0 {
		f.rules[*index-1] = NewProp[[]validation.Rule](rules)

		return
	}

	f.rules = append(f.rules, NewProp[[]validation.Rule](rules))
	*index = len(f.rules)
}

// setRuleWhen sets the rule at index to fieldRule while condition holds.
func (f *fieldSettings) setRuleWhen(index *int, fieldRule validation.Rule, condition Prop[bool]) {
	f.setRules(index, func(ctx *Context) ([]validation.Rule, error) {
		if applies, err := condition.Resolve(ctx); err != nil || !applies {
			return nil, err
		}

		return []validation.Rule{fieldRule}, nil
	})
}

// Unique requires a value that no row of T's table holds in the column
// UniqueColumn sets, or in the column of the field's [FieldBase.Attribute],
// or one named after the field, as model.Unique[T] does. While the form's
// subject is a T, its row is ignored, so a record keeps its own value,
// unless UniqueIgnoreRecord(false) turns that off. Calling it again replaces
// the model.
func (f *FieldBase[Self]) Unique[T any]() Self {
	settings := &f.fieldSettings

	settings.setRules(&settings.database.unique, func(ctx *Context) ([]validation.Rule, error) {
		database := &settings.database

		columns := []string{}
		if database.uniqueColumn != "" {
			columns = []string{database.uniqueColumn}
		} else if settings.attribute != "" {
			columns = []string{settings.attribute}
		}

		// tenantquery:allow model.Unique: Native uniqueness is table-wide unless the application narrows the rule.
		uniqueRule := model.Unique[T](columns...)

		ignorable, err := uniqueIgnorable[T](ctx, database)
		if err != nil {
			return nil, err
		}

		if ignorable != nil {
			if uniqueRule, err = ignoreRow(uniqueRule, ignorable); err != nil {
				return nil, err
			}
		}

		if database.uniqueModifyRuleUsing != nil {
			modifyRuleUsing, ok := database.uniqueModifyRuleUsing.(func(ctx *Context, rule model.UniqueRule[T]) (model.UniqueRule[T], error))
			if !ok {
				return nil, fmt.Errorf("filament: UniqueModifyRuleUsing takes a rule for another model than Unique[%s]", reflect.TypeFor[T]())
			}

			if uniqueRule, err = modifyRuleUsing(ctx, uniqueRule); err != nil {
				return nil, err
			}
		}

		return []validation.Rule{uniqueRule}, nil
	})

	return f.self
}

// UniqueColumn sets the column of T's table that Unique and ScopedUnique
// check.
func (f *FieldBase[Self]) UniqueColumn(column string) Self {
	f.database.uniqueColumn = column

	return f.self
}

// UniqueIgnoreRecord sets whether Unique and ScopedUnique ignore the row of
// the form's subject, which UniqueValidationIgnoresRecordByDefault decides
// until it's set: a bool, or a callback that works it out from ctx each time
// the form submits.
func (f *FieldBase[Self]) UniqueIgnoreRecord[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	ignores := NewProp[bool](condition)
	f.database.uniqueIgnoreRecord = &ignores

	return f.self
}

// UniqueIgnorable sets the row Unique and ScopedUnique ignore instead of the
// subject's: a T, a *T or an ID, as model.UniqueRule.Ignore takes them, or a
// callback func(ctx *Context) (R, error) that returns one each time the form
// submits. When it's nil, UniqueIgnoreRecord decides whether the subject's
// row is ignored. It panics for a function of another shape.
func (f *FieldBase[Self]) UniqueIgnorable(ignorable any) Self {
	if callback := reflect.ValueOf(ignorable); callback.Kind() == reflect.Func {
		callbackType := callback.Type()
		if callbackType.NumIn() != 1 || callbackType.In(0) != reflect.TypeFor[*Context]() || callbackType.NumOut() != 2 || callbackType.Out(1) != reflect.TypeFor[error]() {
			panic(fmt.Sprintf("filament: UniqueIgnorable takes a record, an ID or a func(*filament.Context) (R, error), not a %s", callbackType))
		}
	}

	f.database.uniqueIgnorable = ignorable

	return f.self
}

// UniqueModifyRuleUsing changes the rule Unique adds with modifyRuleUsing,
// such as to scope it with Where. T must be Unique's.
func (f *FieldBase[Self]) UniqueModifyRuleUsing[T any](modifyRuleUsing func(ctx *Context, rule model.UniqueRule[T]) (model.UniqueRule[T], error)) Self {
	f.database.uniqueModifyRuleUsing = modifyRuleUsing

	return f.self
}

// UniqueValidationIgnoresRecordByDefault sets whether Unique and ScopedUnique
// ignore the row of the form's subject when UniqueIgnoreRecord isn't set,
// which they do by default: a bool, or a callback that works it out from ctx each time the
// form submits.
func (f *FieldBase[Self]) UniqueValidationIgnoresRecordByDefault[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	f.database.uniqueIgnoresDefault = NewProp[bool](condition)

	return f.self
}

// Exists requires a value that a row of T's table holds in the column
// ExistsColumn sets, or in the column of the field's [FieldBase.Attribute],
// or one named after the field. Calling it again replaces the model.
func (f *FieldBase[Self]) Exists[T any]() Self {
	settings := &f.fieldSettings

	settings.setRules(&settings.database.exists, func(ctx *Context) ([]validation.Rule, error) {
		database := &settings.database

		column := cmp.Or(database.existsColumn, settings.attribute, settings.name)

		// tenantquery:allow model.Exists: Applications choose the lookup scope through ExistsModifyRuleUsing.
		existsRule := model.Exists[T](column)

		if database.existsModifyRuleUsing != nil {
			modifyRuleUsing, ok := database.existsModifyRuleUsing.(func(ctx *Context, rule model.ExistsRule[T]) (model.ExistsRule[T], error))
			if !ok {
				return nil, fmt.Errorf("filament: ExistsModifyRuleUsing takes a rule for another model than Exists[%s]", reflect.TypeFor[T]())
			}

			var err error
			if existsRule, err = modifyRuleUsing(ctx, existsRule); err != nil {
				return nil, err
			}
		}

		return []validation.Rule{existsRule}, nil
	})

	return f.self
}

// ExistsColumn sets the column of T's table that Exists and ScopedExists
// check.
func (f *FieldBase[Self]) ExistsColumn(column string) Self {
	f.database.existsColumn = column

	return f.self
}

// ExistsModifyRuleUsing changes the rule Exists adds with modifyRuleUsing,
// such as to scope it with Where. T must be Exists's.
func (f *FieldBase[Self]) ExistsModifyRuleUsing[T any](modifyRuleUsing func(ctx *Context, rule model.ExistsRule[T]) (model.ExistsRule[T], error)) Self {
	f.database.existsModifyRuleUsing = modifyRuleUsing

	return f.self
}

// ScopedUnique requires a value that no record of T returned by
// [Context.NewQuery] holds, as Unique does, so a panel that scopes T to its
// tenant only checks the current tenant's records. It reads the column and the
// ignored record from the same settings as Unique, and fails with Unique's
// message. Calling it again replaces the model.
func (f *FieldBase[Self]) ScopedUnique[T any]() Self {
	settings := &f.fieldSettings

	settings.setRules(&settings.database.scopedUnique, func(ctx *Context) ([]validation.Rule, error) {
		database := &settings.database

		lookup, err := newScopedLookup[T](ctx, cmp.Or(database.uniqueColumn, settings.attribute, settings.name), database.scopedUniqueModifyQueryUsing, "ScopedUniqueModifyQueryUsing")
		if err != nil {
			return nil, err
		}

		ignorable, err := uniqueIgnorable[T](ctx, database)
		if err != nil {
			return nil, err
		}

		if lookup.ignore, err = ignoredKey[T](ignorable); err != nil {
			return nil, err
		}

		lookup.rule, lookup.failIfFound = "unique", true

		return []validation.Rule{lookup}, nil
	})

	return f.self
}

// ScopedUniqueModifyQueryUsing changes the query ScopedUnique runs with
// modifyQueryUsing, such as to add a condition. modifyQueryUsing receives the
// tenant query filtered by the value, and ScopedUnique only counts the
// records it returns that the tenant query also returns, so an OrWhere or a
// union can't widen the tenant filter. It must not return nil. T must be
// ScopedUnique's.
func (f *FieldBase[Self]) ScopedUniqueModifyQueryUsing[T any](modifyQueryUsing func(ctx *Context, query *model.Builder[T]) *model.Builder[T]) Self {
	f.database.scopedUniqueModifyQueryUsing = modifyQueryUsing

	return f.self
}

// ScopedExists requires a value that a record of T returned by
// [Context.NewQuery] holds, as Exists does, so a panel that scopes T to its
// tenant rejects another tenant's records. It reads the column from the same
// setting as Exists, and fails with Exists's message. Calling it again
// replaces the model.
func (f *FieldBase[Self]) ScopedExists[T any]() Self {
	settings := &f.fieldSettings

	settings.setRules(&settings.database.scopedExists, func(ctx *Context) ([]validation.Rule, error) {
		database := &settings.database

		lookup, err := newScopedLookup[T](ctx, cmp.Or(database.existsColumn, settings.attribute, settings.name), database.scopedExistsModifyQueryUsing, "ScopedExistsModifyQueryUsing")
		if err != nil {
			return nil, err
		}

		lookup.rule = "exists"

		return []validation.Rule{lookup}, nil
	})

	return f.self
}

// ScopedExistsModifyQueryUsing changes the query ScopedExists runs, as
// [FieldBase.ScopedUniqueModifyQueryUsing] does. T must be ScopedExists's.
func (f *FieldBase[Self]) ScopedExistsModifyQueryUsing[T any](modifyQueryUsing func(ctx *Context, query *model.Builder[T]) *model.Builder[T]) Self {
	f.database.scopedExistsModifyQueryUsing = modifyQueryUsing

	return f.self
}

// scopedLookup is the rule ScopedUnique and ScopedExists add. It fails with
// rule when a record of the tenant query holds the field's value in column,
// or doesn't, as failIfFound says.
type scopedLookup[T any] struct {
	ctx         *Context
	column      string
	ignore      any
	modify      func(ctx *Context, query *model.Builder[T]) *model.Builder[T]
	rule        string
	failIfFound bool
}

func newScopedLookup[T any](ctx *Context, column string, modify any, setter string) (scopedLookup[T], error) {
	if _, err := persistenceColumn[T](column); err != nil {
		return scopedLookup[T]{}, err
	}

	lookup := scopedLookup[T]{ctx: ctx, column: column}
	if modify != nil {
		var ok bool
		if lookup.modify, ok = modify.(func(ctx *Context, query *model.Builder[T]) *model.Builder[T]); !ok {
			return scopedLookup[T]{}, fmt.Errorf("filament: %s takes a query for another model than %s", setter, reflect.TypeFor[T]())
		}
	}

	return lookup, nil
}

func (r scopedLookup[T]) Validate(ctx context.Context, field validation.Field) error {
	// A list, an object or an upload has no value to compare with a column.
	value := reflect.ValueOf(field.Value)
	if !value.IsValid() || value.Kind() > reflect.Float64 && value.Kind() != reflect.String && value.Type() != reflect.TypeFor[time.Time]() {
		return &validation.Failure{Rule: r.rule}
	}

	query, err := r.ctx.NewQuery[T]()
	if err != nil {
		return err
	}

	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return err
	}

	query = query.Where(r.column, "=", field.Value)
	if r.ignore != nil {
		query = query.Where(keyColumn[T](key), "<>", r.ignore)
	}

	if r.modify != nil {
		// The modifier narrows the filtered query, but it may union or replace
		// it, so only keep the keys it matches within the tenant query.
		modified := r.modify(r.ctx, query)
		if modified == nil {
			return errors.New("filament: a scoped rule's query modifier returned nil")
		}

		query = query.WhereIn(keyColumn[T](key), modified.Select(keyColumn[T](key)))
	}

	found, err := query.Exists(db.Writer(ctx))
	if err != nil || found != r.failIfFound {
		return err
	}

	return &validation.Failure{Rule: r.rule}
}

// uniqueIgnorable returns the record or ID that Unique and ScopedUnique
// ignore, or nil for none.
func uniqueIgnorable[T any](ctx *Context, database *databaseRules) (any, error) {
	ignorable, err := resolveIgnorable(ctx, database.uniqueIgnorable)
	if err != nil || ignorable != nil {
		return ignorable, err
	}

	ignores := database.uniqueIgnoresDefault
	if database.uniqueIgnoreRecord != nil {
		ignores = *database.uniqueIgnoreRecord
	}

	ignoresRecord, err := ignores.Resolve(ctx)
	if err != nil || !ignoresRecord || ctx.SubjectType() != reflect.TypeFor[T]() {
		return nil, err
	}

	record, err := ctx.Subject[T]()
	if err != nil || record == nil {
		return nil, err
	}

	return record, nil
}

// ignoredKey returns the key of ignorable, a T, a *T or an ID, as
// model.UniqueRule.Ignore takes them, or nil for none.
func ignoredKey[T any](ignorable any) (any, error) {
	switch record := ignorable.(type) {
	case nil:
		return nil, nil
	case T:
		return model.Keys([]T{record})[0], nil
	case *T:
		if record == nil {
			return nil, nil
		}

		return model.Keys([]T{*record})[0], nil
	}

	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return nil, err
	}

	if kind := reflect.Indirect(reflect.ValueOf(ignorable)).Kind(); kind == reflect.Struct && reflect.TypeOf(ignorable) != key.Type {
		return nil, fmt.Errorf("filament: UniqueIgnorable takes a %s, a *%[1]s or an ID, not a %T", reflect.TypeFor[T](), ignorable)
	}

	return ignorable, nil
}

// resolveIgnorable returns the record or ID UniqueIgnorable set, calling a
// callback, or nil for none.
func resolveIgnorable(ctx *Context, ignorable any) (any, error) {
	value := reflect.ValueOf(ignorable)
	if value.Kind() == reflect.Func {
		results := value.Call([]reflect.Value{reflect.ValueOf(ctx)})
		if err, _ := results[1].Interface().(error); err != nil {
			return nil, err
		}

		value = results[0]
	}

	if !value.IsValid() || (value.Kind() == reflect.Pointer || value.Kind() == reflect.Interface) && value.IsNil() {
		return nil, nil
	}

	return value.Interface(), nil
}

// ignoreRow returns uniqueRule ignoring target's row, or an error where
// model.UniqueRule.Ignore panics, for a record of another model.
func ignoreRow[T any](uniqueRule model.UniqueRule[T], target any) (ignoring model.UniqueRule[T], err error) {
	defer func() {
		if recovered := recover(); recovered != nil {
			err = fmt.Errorf("filament: UniqueIgnorable: %v", recovered)
		}
	}()

	return uniqueRule.Ignore(target), nil
}

// resolveValidation works out the field's ValidationAttribute,
// ValidationMessages and Rules into resolved, which only validation reads.
func (f *fieldSettings) resolveValidation(ctx context.Context, state *FormState, resolved *ResolvedField) error {
	var err error
	if resolved.attribute, err = f.attributeName.resolve(ctx, state); err != nil {
		return err
	}

	if resolved.messages, err = f.messages.resolve(ctx, state); err != nil {
		return err
	}

	if resolved.showAll, err = f.showAllMessages.resolve(ctx, state); err != nil {
		return err
	}

	in, err := f.in.resolve(ctx, state)
	if err != nil {
		return err
	}

	resolved.rules = nil
	if f.typeRule != nil {
		resolved.rules = append(resolved.rules, f.typeRule)
	}

	if len(in) > 0 {
		resolved.rules = append(resolved.rules, emptyListPasses{rule.In(in...)})
	}

	if f.regex != nil {
		resolved.rules = append(resolved.rules, f.regex)
	}

	for _, rules := range f.rules {
		resolvedRules, err := rules.resolve(ctx, state)
		if err != nil {
			return err
		}
		resolved.rules = append(resolved.rules, resolvedRules...)
	}

	return nil
}

// checkRules returns the message of the field's first failing Rule, or of
// each one that fails when the field shows them all, or none when they pass. values holds the form's values as rules see them,
// ruleValues the values that rules read for fields with items instead, by
// state path, and
// container the levels of the state path of the object around the field,
// which the rules check the field within, keyed by its name, so
// [validation.Field.Other] reads its siblings as [Context.Get] does.
func (f *formField) checkRules(ctx *Context, state, values *FormState, ruleValues map[string]any, container []string, resolved ResolvedField) (messages []string, err error) {
	rules := resolved.rules
	if len(rules) == 0 && len(resolved.nestedRules) == 0 {
		return nil, nil
	}

	data := values.values()
	if len(container) > 0 {
		around, _ := getPath(values, strings.Join(container, "."))
		data, _ = around.(map[string]any)
	}

	data, _ = ruleValue(data).(map[string]any)
	if data == nil {
		data = map[string]any{}
	}

	setRuleValues(data, ruleValues, strings.Join(container, "."))

	var paths []string
	for _, fieldRule := range rules {
		if comparing, ok := fieldRule.(otherFieldsRule); ok {
			paths = append(paths, comparing.paths...)
		}
	}

	target, pointer, others, err := ruleTarget(f.name, len(paths))
	if err != nil {
		return nil, err
	}

	numeric := false
	if len(paths) > 0 {
		if numeric, err = f.IsNumeric(newContext(ctx, state)); err != nil {
			return nil, err
		}
	}

	// Each other field's value joins the values under its own key, since the
	// rules only read within the field's container.
	fields := make([]validation.FieldRules, 0, len(others)+1)
	bound := make([]validation.Rule, 0, len(rules)+1)
	if !resolved.showAll {
		bound = append(bound, rule.Bail)
	}
	next := 0

	for _, fieldRule := range rules {
		if comparing, ok := fieldRule.(otherFieldsRule); ok {
			keys := make([]string, len(comparing.paths))
			for index, path := range comparing.paths {
				keys[index] = otherKey(next + index)
				path = relative(container, nil, path)

				if value, found := ruleValues[path]; found {
					data[keys[index]] = ruleValue(value)
				} else if value, found := getPath(values, path); found {
					data[keys[index]] = ruleValue(value)
				}

				fields = append(fields, rule.Field(others[next+index]).Label(pathLabel(path)))
			}

			fieldRule = comparing.bind(keys, others[next:next+len(keys)], numeric)
			next += len(keys)
		}

		fieldRule = withMessages(fieldRule, resolved.messages)

		bound = append(bound, fieldRule)
	}

	// Each item's messages name the field.
	if len(resolved.nestedRules) > 0 {
		nested := make([]validation.Rule, 0, len(resolved.nestedRules)+1)
		if !resolved.showAll {
			nested = append(nested, rule.Bail)
		}
		nested = append(nested, resolved.nestedRules...)
		// Only messages keyed with `*.` replace an item's.
		itemMessages := map[string]string{}
		for key, message := range resolved.messages {
			if itemKey, isItemKey := strings.CutPrefix(key, "*."); isItemKey {
				itemMessages[itemKey] = message
			}
		}
		bound = append(bound, withMessages(rule.Each(nested...).Label(resolved.ValidationLabel()), itemMessages))
	}

	fields = append(fields, rule.Field(pointer, bound...).Label(resolved.ValidationLabel()))

	// The host panics for rules it can't build, such as rule.Same pointing
	// at a Go field the target doesn't have, so the request fails naming
	// the field instead.
	defer func() {
		if recovered := recover(); recovered != nil {
			err = fmt.Errorf("filament: the rules of the field %q can't run: %v", resolved.path, recovered)
		}
	}()

	var validator validation.Validator

	failed, err := validator.Validate(ctx, validation.Input{
		Target: target,
		Data:   data,
		Fields: fields,
	})
	if err != nil {
		return nil, err
	}

	// The host orders the items of a value it holds as `any` by their keys'
	// text, which puts item 10 before item 2.
	if len(resolved.nestedRules) > 0 {
		slices.SortStableFunc(failed, func(a, b validation.FieldError) int {
			return cmp.Compare(itemPosition(f.name, a.Field), itemPosition(f.name, b.Field))
		})
	}

	for _, field := range failed {
		if len(field.Messages) > 0 && !resolved.showAll {
			return field.Messages[:1], nil
		}
		for _, message := range field.Messages {
			if !slices.Contains(messages, message) {
				messages = append(messages, message)
			}
		}
	}

	return messages, nil
}

// itemPosition returns the position of the item at path in the field name's
// list, or -1 for the field itself.
func itemPosition(name, path string) int {
	key, isItem := strings.CutPrefix(path, name+".")
	if !isItem {
		return -1
	}
	position, _ := strconv.Atoi(key)

	return position
}

// setRuleValues puts the values of the fields with items inside the object at
// container into data, which holds that object as rules read it. Sorted, so a
// field's value goes in before the fields inside it.
func setRuleValues(data map[string]any, ruleValues map[string]any, container string) {
	for _, path := range slices.Sorted(maps.Keys(ruleValues)) {
		name, inside := path, container == ""
		if !inside {
			name, inside = strings.CutPrefix(path, container+".")
		}
		if !inside {
			continue
		}

		segments := strings.Split(name, ".")
		level := data
		for _, segment := range segments[:len(segments)-1] {
			next, _ := level[segment].(map[string]any)
			if next == nil {
				next = map[string]any{}
				level[segment] = next
			}
			level = next
		}
		level[segments[len(segments)-1]] = ruleValue(ruleValues[path])
	}
}

// ruleTarget returns a pointer to a struct, built for the field name, whose
// value, which pointer points at, is at the name within the struct, with
// another count values at the top, keyed by otherKey, which others point at.
// The host takes a `.` in a JSON name as path syntax, so each level of a
// name such as `address.city` is a nested struct.
func ruleTarget(name string, count int) (target any, pointer *any, others []*any, err error) {
	segments := strings.Split(name, ".")
	valueType := reflect.TypeFor[any]()

	for index := len(segments) - 1; index >= 0; index-- {
		segment := segments[index]
		if segment == "" || segment == "*" || segment == "-" || strings.ContainsAny(segment, `,"`) {
			return nil, nil, nil, fmt.Errorf("filament: the field %q has Rules, which can't check a name with an empty level, `*`, `-`, `,` or `\"`", name)
		}

		structFields := []reflect.StructField{{
			Name: "Value",
			Type: valueType,
			Tag:  reflect.StructTag("json:" + strconv.Quote(segment)),
		}}

		if index == 0 {
			for other := range count {
				structFields = append(structFields, reflect.StructField{
					Name: "Other" + strconv.Itoa(other),
					Type: reflect.TypeFor[any](),
					Tag:  reflect.StructTag("json:" + strconv.Quote(otherKey(other))),
				})
			}
		}

		valueType = reflect.StructOf(structFields)
	}

	created := reflect.New(valueType)

	for other := range count {
		others = append(others, created.Elem().Field(other+1).Addr().Interface().(*any))
	}

	leaf := created.Elem()
	for leaf.Kind() == reflect.Struct {
		leaf = leaf.Field(0)
	}

	return created.Interface(), leaf.Addr().Interface().(*any), others, nil
}

// otherKey returns the key, which Filament reserves, of the index-th other
// field's value that a rule reads.
func otherKey(index int) string { return "__filament_other_" + strconv.Itoa(index) }

// pathLabel returns how messages name the field at the state path path: its
// last level in lowercase words, so `billing.contact_email` reads
// "contact email".
func pathLabel(path string) string {
	name := path[strings.LastIndex(path, ".")+1:]

	var label strings.Builder
	previous := ' '
	for _, character := range name {
		switch {
		case character == '_':
			character = ' '
		case unicode.IsUpper(character) && (unicode.IsLower(previous) || unicode.IsDigit(previous)):
			label.WriteRune(' ')
		}

		label.WriteRune(unicode.ToLower(character))
		previous = character
	}

	return label.String()
}

// otherFieldsRule is a shortcut's rule that reads the fields at paths,
// relative to the field's container, which checkRules binds to the keys
// and pointers of their values in the struct it checks, and whether the
// field is numeric, as [Field.IsNumeric] says.
type otherFieldsRule struct {
	paths []string
	bind  func(keys []string, pointers []*any, numeric bool) validation.Rule
}

func (otherFieldsRule) Validate(context.Context, validation.Field) error {
	return errors.New("filament: a rule that reads another field by its path only runs in a form")
}

// othersRule is a rule that reads other fields by their keys, for the
// shortcuts Laravel Go has no rule for. An implicit one runs on a blank
// value too.
type othersRule struct {
	name     string
	implicit bool
	keys     []string
	check    func(field validation.Field, others []validation.Field) (passes bool, replace map[string]string)
}

func (r othersRule) Validate(_ context.Context, field validation.Field) error {
	others := make([]validation.Field, len(r.keys))
	for index, key := range r.keys {
		others[index] = field.Other(key)
	}

	passes, replace := r.check(field, others)
	if passes {
		return nil
	}

	return &validation.Failure{Rule: r.name, Replace: replace}
}

func (r othersRule) Implicit() bool { return r.implicit }

// comparison returns the rule build makes, pointing at the field at path.
func comparison(path string, build func(other *any) rule.Check) validation.Rule {
	return otherFieldsRule{paths: []string{path}, bind: func(_ []string, pointers []*any, _ bool) validation.Rule {
		return build(pointers[0])
	}}
}

// sizeComparison returns the rule build makes, pointing at the field at
// path, which a numeric field checks by comparing the two values as numbers
// when both are, as Laravel does for a field with its `numeric` rule.
func sizeComparison(name, path string, build func(other *any) rule.Check, passes func(order int) bool) validation.Rule {
	return otherFieldsRule{paths: []string{path}, bind: func(keys []string, pointers []*any, numeric bool) validation.Rule {
		if !numeric {
			return build(pointers[0])
		}

		return numberComparison{name: name, key: keys[0], passes: passes, sized: build(pointers[0])}
	}}
}

// numberComparison compares a field's number with the one at key, or their
// sizes with sized when either isn't a number.
type numberComparison struct {
	name   string
	key    string
	passes func(order int) bool
	sized  validation.Rule
}

func (r numberComparison) Validate(ctx context.Context, field validation.Field) error {
	other := field.Other(r.key)

	value, ok := ruleNumber(field)
	limit, otherOK := ruleNumber(other)
	if !ok || !otherOK {
		return r.sized.Validate(ctx, field)
	}

	if r.passes(value.Cmp(limit)) {
		return nil
	}

	return &validation.Failure{Rule: r.name + ".numeric", Replace: map[string]string{"value": strings.TrimSpace(other.NumberText())}}
}

// ResolveField lets the host point the size comparison at the other field.
func (r numberComparison) ResolveField(resolve func(pointer any) string) validation.Rule {
	if resolver, ok := r.sized.(interface {
		ResolveField(resolve func(pointer any) string) validation.Rule
	}); ok {
		r.sized = resolver.ResolveField(resolve)
	}

	return r
}

// ruleNumber returns the field's value as a number, when it's a number or
// text that reads as one.
func ruleNumber(field validation.Field) (*big.Rat, bool) {
	if field.Value == nil {
		return nil, false
	}

	text := strings.TrimSpace(field.NumberText())
	if _, err := strconv.ParseFloat(text, 64); err != nil {
		return nil, false
	}

	return new(big.Rat).SetString(text)
}

// emptyListPasses passes an empty list, such as a multiple select with
// nothing chosen, which Laravel's `in` and `not_in` rules skip, and checks
// other values with inner.
type emptyListPasses struct{ inner validation.Rule }

func (r emptyListPasses) Validate(ctx context.Context, field validation.Field) error {
	if field.Empty() {
		return nil
	}

	return r.inner.Validate(ctx, field)
}

// dateRule returns the rule build makes, comparing with the field at the
// path other, or a fixed [time.Time], or a rule that compares the value's
// calendar date with a fixed [date.Date], as passes says of their order.
// dateRule adds the rule that dateRule returns, working out a callback's
// date each time the form submits.
func (f *FieldBase[Self]) dateRule(other any, build func(other any) rule.Check, passes func(order int) bool) Self {
	resolve := func(ctx *Context) (any, error) { return other, nil }
	switch other := other.(type) {
	case func(ctx *Context) (date.Date, error):
		resolve = func(ctx *Context) (any, error) { return other(ctx) }
	case func(ctx *Context) (time.Time, error):
		resolve = func(ctx *Context) (any, error) { return other(ctx) }
	default:
		return f.Rule(dateRule(other, build, passes))
	}

	return f.Rules(func(ctx *Context) ([]validation.Rule, error) {
		value, err := resolve(ctx)
		if err != nil {
			return nil, err
		}

		if value, ok := value.(date.Date); ok {
			if _, err := date.Parse(value.String()); err != nil {
				return nil, fmt.Errorf("filament: a date rule's callback returned an invalid date.Date %v", value)
			}
		}

		return []validation.Rule{dateRule(value, build, passes)}, nil
	})
}

func dateRule(other any, build func(other any) rule.Check, passes func(order int) bool) validation.Rule {
	switch other := other.(type) {
	case string:
		return comparison(other, func(pointer *any) rule.Check { return build(pointer) })
	case date.Date:
		if _, err := date.Parse(other.String()); err != nil {
			panic("filament: a date rule needs a valid date.Date, such as date.Date{Year: 2027, Month: time.January, Day: 1}")
		}

		return fixedDate{check: build(other), limit: other, passes: passes}
	}

	return build(other)
}

// fixedDate compares a value's calendar date with limit: a date as it is,
// and a timestamp by its date in UTC. A value that's neither fails check,
// which reports the rule's own message.
type fixedDate struct {
	check  rule.Check
	limit  date.Date
	passes func(order int) bool
}

func (r fixedDate) Validate(ctx context.Context, field validation.Field) error {
	text, _ := field.Value.(string)

	value, err := date.Parse(text)
	if err != nil {
		moment, err := time.Parse(time.RFC3339, text)
		if err != nil {
			return r.check.Validate(ctx, validation.Field{})
		}

		value = date.Of(moment.UTC())
	}

	if r.passes(value.In(time.UTC).Compare(r.limit.In(time.UTC))) {
		return nil
	}

	return r.check.Validate(ctx, validation.Field{})
}

// valueComparison returns the rule named name, which requires a value, or
// prohibits one for a `prohibited_` rule, while the field at path holds
// value, or one of a slice's values, or doesn't, unless matching, compared as
// text.
func valueComparison(name, path string, value any, matching bool) validation.Rule {
	var expected []string
	if list := reflect.ValueOf(value); (list.Kind() == reflect.Slice || list.Kind() == reflect.Array) && list.Type().Elem().Kind() != reflect.Uint8 {
		for index := range list.Len() {
			expected = append(expected, ruleText(list.Index(index).Interface()))
		}
	} else {
		expected = []string{ruleText(value)}
	}

	required := strings.HasPrefix(name, "required")

	return otherFieldsRule{paths: []string{path}, bind: func(keys []string, _ []*any, _ bool) validation.Rule {
		return othersRule{name: name, implicit: required, keys: keys, check: func(field validation.Field, others []validation.Field) (bool, map[string]string) {
			actual := ruleText(others[0].Value)
			if slices.Contains(expected, actual) != matching {
				return true, nil
			}

			if others[0].Value == nil {
				actual = "empty"
			}

			replace := map[string]string{"other": others[0].Label(), "value": actual, "values": strings.Join(expected, ", ")}
			if required {
				return !field.Empty(), replace
			}

			return field.Empty(), replace
		}}
	}}
}

// presenceComparison returns the implicit rule named name, which requires a
// value while applies reports true for the fields at paths.
func presenceComparison(name string, paths []string, applies func(others []validation.Field) bool) validation.Rule {
	return otherFieldsRule{paths: paths, bind: func(keys []string, _ []*any, _ bool) validation.Rule {
		return othersRule{name: name, implicit: true, keys: keys, check: func(field validation.Field, others []validation.Field) (bool, map[string]string) {
			if !applies(others) {
				return true, nil
			}

			return !field.Empty(), map[string]string{"other": others[0].Label(), "values": joinLabels(others)}
		}}
	}}
}

func isFilled(field validation.Field) bool { return !field.Empty() }

// distinctFailure returns the failure of value, which [FieldBase.Distinct]
// checks against the same field's values in the repeater's other items.
func distinctFailure(value any, siblings []any, required bool) error {
	switch value := value.(type) {
	case bool:
		selected := slices.Contains(siblings, any(true))

		switch {
		case value && selected:
			return &validation.Failure{Rule: "distinct.only_one_must_be_selected"}
		case !value && !selected && len(siblings) > 0 && required:
			return &validation.Failure{Rule: "distinct.must_be_selected"}
		}

		return nil
	case []any:
		chosen := make([]string, len(value))
		for index, item := range value {
			chosen[index] = ruleText(item)
		}

		for _, sibling := range siblings {
			if list, ok := sibling.([]any); ok && slices.ContainsFunc(list, func(item any) bool { return slices.Contains(chosen, ruleText(item)) }) {
				return &validation.Failure{Rule: "distinct"}
			}
		}

		return nil
	}

	for _, sibling := range siblings {
		switch sibling.(type) {
		case []any, map[string]any:
			continue
		}

		if !blank(sibling) && sameScalar(sibling, value) {
			return &validation.Failure{Rule: "distinct"}
		}
	}

	return nil
}

// sameScalar reports whether a and b are equal as text, or as numbers when
// both read as numbers, so "1.0" equals 1.
func sameScalar(a, b any) bool {
	first, second := ruleText(a), ruleText(b)
	if first == second {
		return true
	}

	firstNumber, firstOK := ruleNumber(validation.Field{Value: first})
	secondNumber, secondOK := ruleNumber(validation.Field{Value: second})

	return firstOK && secondOK && firstNumber.Cmp(secondNumber) == 0
}

// joinLabels returns the labels of fields joined with ` / `, as Laravel
// lists the fields of `required_with`.
func joinLabels(fields []validation.Field) string {
	labels := make([]string, len(fields))
	for index, field := range fields {
		labels[index] = field.Label()
	}

	return strings.Join(labels, " / ")
}

// ruleText returns value as `required_if` compares it: text as it is, true
// and false as words, nil as "null", and numbers in full.
func ruleText(value any) string {
	if value == nil {
		return "null"
	}

	if text := (validation.Field{Value: value}).String(); text != "" {
		return text
	}

	return fmt.Sprint(value)
}

// withMessages returns fieldRule with the messages that
// [FieldBase.ValidationMessages] sets, by rule name, replacing its default
// ones, and the ones of the rules inside a rule.Each or rule.When.
func withMessages(fieldRule validation.Rule, messages map[string]string) validation.Rule {
	switch fieldRule := fieldRule.(type) {
	case nil:
		return nil
	case interface {
		EachSpec() (rules []validation.Rule, label, invalid string)
	}:
		rules, label, invalid := fieldRule.EachSpec()

		return rule.Each(messageRules(rules, messages)...).Label(label).Invalid(invalid)
	case interface{ UnwrapRules() []validation.Rule }:
		return rule.When(true, messageRules(fieldRule.UnwrapRules(), messages)...)
	}

	return messageRule{inner: fieldRule, messages: messages}
}

func messageRules(rules []validation.Rule, messages map[string]string) []validation.Rule {
	wrapped := make([]validation.Rule, 0, len(rules))
	for _, fieldRule := range rules {
		wrapped = append(wrapped, withMessages(fieldRule, messages))
	}

	return wrapped
}

// messageRule reports a failure of inner with the message for its rule's
// name, or for a size rule such as `gt.numeric`, its name without the kind,
// unless inner has a message of its own or the message is blank. A rule
// Laravel Go has no message for gets Filament's.
type messageRule struct {
	inner    validation.Rule
	messages map[string]string
}

func (r messageRule) Validate(ctx context.Context, field validation.Field) error {
	err := r.inner.Validate(ctx, field)

	failure, ok := errors.AsType[*validation.Failure](err)
	if !ok || failure.Message != "" {
		return err
	}

	message := r.messages[failure.Rule]
	if name, kind, sized := strings.Cut(failure.Rule, "."); sized && strings.TrimSpace(message) == "" && slices.Contains([]string{"array", "file", "numeric", "string"}, kind) {
		message = r.messages[name]
	}

	if strings.TrimSpace(message) == "" {
		switch failure.Rule {
		case "distinct.must_be_selected", "distinct.only_one_must_be_selected":
			message = localization.Get(ctx, "filament-forms::validation."+failure.Rule)
		default:
			return err
		}
	}

	replaced := *failure
	replaced.Message = message

	return &replaced
}

func (r messageRule) Implicit() bool {
	implicit, ok := r.inner.(interface{ Implicit() bool })

	return ok && implicit.Implicit()
}

func (r messageRule) Bail() bool {
	bail, ok := r.inner.(interface{ Bail() bool })

	return ok && bail.Bail()
}

// ResolveField lets the host point inner at the field it compares with.
func (r messageRule) ResolveField(resolve func(pointer any) string) validation.Rule {
	if resolver, ok := r.inner.(interface {
		ResolveField(resolve func(pointer any) string) validation.Rule
	}); ok {
		r.inner = resolver.ResolveField(resolve)
	}

	return r
}

// ruleValue returns value as rules read it: each repeater's [Items] as an
// object of its items' values keyed by item key, as the browser sends them,
// so [validation.Field.Other] reads a path such as `members.k1.email` that
// [Context.Get] reads.
func ruleValue(value any) any {
	switch value := value.(type) {
	case Items:
		keyed := make(map[string]any, len(value))
		for _, item := range value {
			keyed[item.Key] = ruleValue(item.Values)
		}

		return keyed
	case map[string]any:
		if value == nil {
			return nil
		}

		converted := make(map[string]any, len(value))
		for key, inner := range value {
			converted[key] = ruleValue(inner)
		}

		return converted
	case []any:
		if value == nil {
			return nil
		}

		converted := make([]any, len(value))
		for index, inner := range value {
			converted[index] = ruleValue(inner)
		}

		return converted
	}

	return value
}
