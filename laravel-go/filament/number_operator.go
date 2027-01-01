package filament

import (
	"context"
	"errors"
	"fmt"
	"math/big"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/numbers"
	"go.laravel.com/db"
)

const numberOperatorKey = "filament-query-builder::query-builder.operators.number."

// numberAggregates are the aggregates a rule may compare instead of any of
// several related values, with their translation keys.
var numberAggregates = [][2]string{{"sum", "sum"}, {"avg", "average"}, {"max", "max"}, {"min", "min"}}

// NewIsMinOperator matches numbers greater than or equal to a number.
func NewIsMinOperator() *Operator { return numberOperator("isMin").operator("is_min") }

// NewIsMaxOperator matches numbers less than or equal to a number.
func NewIsMaxOperator() *Operator { return numberOperator("isMax").operator("is_max") }

// NewIsBetweenOperator matches numbers from the first to the second, including both.
func NewIsBetweenOperator() *Operator { return numberOperator("isBetween").operator("is_between") }

// NewNumberEqualsOperator matches one number.
func NewNumberEqualsOperator() *Operator { return numberOperator("equals").operator("equals") }

// numberOperator compares a number, a related value or an aggregate of related
// records with the numbers a rule holds, at their full precision.
type numberOperator string

var _ operatorComparison = numberOperator("")

func (n numberOperator) operator(key string) *Operator {
	operator := NewOperator(string(n))
	key = numberOperatorKey + key
	operator.Label(operatorLabels(key))
	operator.translationKey, operator.comparison = key, n

	return operator
}

// comparisons pairs each comparison with the setting holding its number.
// Inverse rules use the opposite comparisons, matching any of them.
func (n numberOperator) comparisons(inverse bool) [][2]string {
	switch {
	case n == "isMin" && inverse:
		return [][2]string{{"<", "number"}}
	case n == "isMin":
		return [][2]string{{">=", "number"}}
	case n == "isMax" && inverse:
		return [][2]string{{">", "number"}}
	case n == "isMax":
		return [][2]string{{"<=", "number"}}
	case n == "isBetween" && inverse:
		return [][2]string{{"<", "from"}, {">", "to"}}
	case n == "isBetween":
		return [][2]string{{">=", "from"}, {"<=", "to"}}
	case inverse:
		return [][2]string{{"!=", "number"}}
	default:
		return [][2]string{{"=", "number"}}
	}
}

func (n numberOperator) form(ctx context.Context, constraint *Constraint) ([]Component, error) {
	integer, err := constraint.isInteger(ctx)
	if err != nil {
		return nil, err
	}
	input := func(name string) Component {
		field := NewTextInput(name).Label(localization.Get(ctx, numberOperatorKey+"form."+name+".label")).Required(true)
		if integer {
			return field.Integer()
		}

		return field.Numeric()
	}
	schema := []Component{input("number")}
	if n == "isBetween" {
		schema = []Component{NewGrid().Schema([]Component{input("from"), input("to")})}
	}
	if !constraint.canAggregate() {
		return schema, nil
	}
	if fields.NewQueryBuilderField == nil {
		return nil, errors.New("filament: number constraints on related records need package github.com/filamentphp/filament-laravel-go/forms")
	}
	options := make([][2]string, len(numberAggregates))
	for index, aggregate := range numberAggregates {
		options[index] = [2]string{aggregate[0], localization.Get(ctx, numberOperatorKey+"aggregates."+aggregate[1]+".label")}
	}
	aggregate := fields.NewQueryBuilderField(fields.QueryBuilderField{Name: "aggregate", Label: localization.Get(ctx, numberOperatorKey+"form.aggregate.label"), Options: options})

	return append(schema, aggregate.(Component)), nil
}

func (n numberOperator) validate(ctx context.Context, _ *Constraint, settings map[string]any) (string, string, error) {
	if n != "isBetween" {
		return "", "", nil
	}
	from, err := operatorNumber(settings, "from")
	if err != nil {
		return "", "", err
	}
	to, err := operatorNumber(settings, "to")
	if err != nil {
		return "", "", err
	}
	// Compare the decimal text exactly, not as rounded floats.
	if exactNumber(from).Cmp(exactNumber(to)) > 0 {
		return "to", localization.Get(ctx, "filament-query-builder::validation.number.between", "from", formatRuleNumber(from)), nil
	}

	return "", "", nil
}

func (n numberOperator) summary(ctx context.Context, _ *Constraint, rule Rule, attribute string) (string, []any, error) {
	if aggregate := ruleAggregate(rule); aggregate != "" {
		for _, choice := range numberAggregates {
			if choice[0] == aggregate {
				attribute = localization.Get(ctx, numberOperatorKey+"aggregates."+choice[1]+".summary", "attribute", attribute)
			}
		}
	}
	var values []any
	for _, comparison := range n.comparisons(false) {
		number, err := operatorNumber(rule.Settings, comparison[1])
		if err != nil {
			return "", nil, err
		}
		values = append(values, comparison[1], formatRuleNumber(number))
	}

	return attribute, values, nil
}

func (numberOperator) describe(context.Context, *Constraint, Rule) (map[string]any, error) {
	return nil, nil
}

func (n numberOperator) condition(_ context.Context, constraint *Constraint, rule Rule) (func(*db.Query) *db.Query, error) {
	comparisons := n.comparisons(rule.IsInverse)
	values := make([]any, len(comparisons))
	for index, comparison := range comparisons {
		number, err := operatorNumber(rule.Settings, comparison[1])
		if err != nil {
			return nil, err
		}
		values[index] = number
	}
	// Each comparison joins the others with AND, or with OR for an inverse rule.
	compare := func(branch *db.Query, matches func(*db.Query, string, db.Expr) *db.Query) *db.Query {
		return branch.WhereGroupOn(func(conn *db.DB, group *db.Query) *db.Query {
			for index, comparison := range comparisons {
				parameter := numberParameter(conn.Dialect(), values[index])
				if index > 0 && rule.IsInverse {
					group = group.OrWhereGroup(func(alternative *db.Query) *db.Query {
						return matches(alternative, comparison[0], parameter)
					})
				} else {
					group = matches(group, comparison[0], parameter)
				}
			}

			return group
		})
	}
	related := constraint.related
	if related == nil {
		return func(branch *db.Query) *db.Query {
			return compare(branch, func(query *db.Query, operator string, parameter db.Expr) *db.Query {
				return query.Where(rule.Column, operator, parameter)
			})
		}, nil
	}
	aggregate := ruleAggregate(rule)
	// Without an aggregate, a rule on several related values matches when any of them does.
	if aggregate == "" && constraint.canAggregate() {
		rows, err := related.query()
		if err != nil {
			return nil, err
		}
		column := related.field.Column
		matching := compare(rows, func(query *db.Query, operator string, parameter db.Expr) *db.Query {
			return query.Where(column, operator, parameter)
		}).SelectRaw("1")

		return func(branch *db.Query) *db.Query { return branch.WhereExists(matching) }, nil
	}
	if aggregate != "" {
		aggregated := *related
		aggregated.operation = aggregate
		related = &aggregated
	}
	scalar, err := related.scalar()
	if err != nil {
		return nil, err
	}

	return func(branch *db.Query) *db.Query {
		return compare(branch, func(query *db.Query, operator string, parameter db.Expr) *db.Query {
			return query.WhereSub(scalar, operator, parameter)
		})
	}, nil
}

// ruleAggregate returns the rule's aggregate of related records, such as sum.
func ruleAggregate(rule Rule) string {
	aggregate, _ := rule.Settings["aggregate"].(string)
	for _, choice := range numberAggregates {
		if choice[0] == aggregate {
			return aggregate
		}
	}

	return ""
}

// operatorNumber returns the validated number in a setting: an int64, or
// decimal text such as "19.99".
func operatorNumber(settings map[string]any, key string) (any, error) {
	switch number := settings[key].(type) {
	case int64:
		return number, nil
	case string:
		if _, ok := new(big.Rat).SetString(number); ok && isDecimal(number) {
			return number, nil
		}
	}

	return nil, fmt.Errorf("filament: the number operator needs a %q setting", key)
}

func exactNumber(number any) *big.Rat {
	if whole, ok := number.(int64); ok {
		return new(big.Rat).SetInt64(whole)
	}
	exact, _ := new(big.Rat).SetString(number.(string))

	return exact
}

// formatRuleNumber keeps every decimal place the rule holds.
func formatRuleNumber(number any) string {
	var places int
	if text, ok := number.(string); ok {
		if _, fraction, found := strings.Cut(text, "."); found {
			places = len(fraction)
		}
	}

	return numbers.Grouped(exactNumber(number), places)
}

// numberParameter compares decimal text exactly, instead of as a rounded
// float or as text. Numbers too large for MySQL's widest decimal compare as
// floats.
func numberParameter(dialect db.Dialect, number any) db.Expr {
	text, ok := number.(string)
	if !ok {
		return db.Raw("?", number)
	}
	whole, fraction, _ := strings.Cut(strings.TrimPrefix(text, "-"), ".")
	switch {
	case dialect == db.SQLite:
		return db.Raw("cast(? as real)", text)
	case dialect == db.Postgres:
		return db.Raw("cast(? as numeric)", text)
	case (dialect == db.MySQL || dialect == db.MariaDB) && len(whole) <= 35 && len(fraction) <= 30:
		return db.Raw("cast(? as decimal(65, 30))", text)
	default:
		return db.Raw("?", text)
	}
}
