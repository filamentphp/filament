package filament

import (
	"context"

	"go.laravel.com/db"
)

// NewIsTrueOperator matches true values, or false values when inverted. Neither
// matches null.
func NewIsTrueOperator() *Operator {
	operator := NewOperator("isTrue")
	key := "filament-query-builder::query-builder.operators.boolean.is_true"
	operator.Label(operatorLabels(key))
	operator.translationKey, operator.comparison = key, booleanOperator{}

	return operator
}

// booleanOperator matches the stored true or false value and takes no settings.
type booleanOperator struct{}

var _ operatorComparison = booleanOperator{}

func (booleanOperator) form(context.Context, *Constraint) ([]Component, error) { return nil, nil }

func (booleanOperator) validate(context.Context, *Constraint, map[string]any) (string, string, error) {
	return "", "", nil
}

func (booleanOperator) summary(_ context.Context, _ *Constraint, _ Rule, attribute string) (string, []any, error) {
	return attribute, nil, nil
}

func (booleanOperator) describe(_ context.Context, _ *Constraint, rule Rule) (map[string]any, error) {
	return map[string]any{"value": !rule.IsInverse}, nil
}

func (booleanOperator) condition(_ context.Context, _ *Constraint, rule Rule) (func(*db.Query) *db.Query, error) {
	return func(branch *db.Query) *db.Query { return branch.Where(rule.Column, "=", !rule.IsInverse) }, nil
}
