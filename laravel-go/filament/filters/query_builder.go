package filters

import "github.com/filamentphp/filament-laravel-go"

// QueryBuilder combines comparisons in nested AND and OR groups.
type QueryBuilder = filament.QueryBuilder

// Constraint defines the operators available for an attribute.
type Constraint = filament.Constraint

// Operator defines a comparison, its form and its inverse.
type Operator = filament.Operator

// Rule gives callbacks the current comparison and its validated settings.
type Rule = filament.Rule

// NewQueryBuilder offers nested groups of conditions on readable attributes.
func NewQueryBuilder() *QueryBuilder { return filament.NewQueryBuilder() }

// NewConstraint starts a constraint without any operators.
func NewConstraint(name string) *Constraint { return filament.NewConstraint(name) }

// NewConstraintFromAttribute inherits the attribute's name, label and view decision.
func NewConstraintFromAttribute(attributeCase filament.HasAttribute) *Constraint {
	return filament.FromAttribute(attributeCase, NewConstraint)
}

// NewTextConstraint offers the standard text comparisons.
func NewTextConstraint(name string) *Constraint { return filament.NewTextConstraint(name) }

// NewTextConstraintFromAttribute offers text comparisons subject to the attribute's view decision.
func NewTextConstraintFromAttribute(attributeCase filament.HasAttribute) *Constraint {
	return filament.FromAttribute(attributeCase, NewTextConstraint)
}

// NewNumberConstraint offers the standard number comparisons, including on a
// related value or aggregate column the table reads.
func NewNumberConstraint(name string) *Constraint { return filament.NewNumberConstraint(name) }

// NewNumberConstraintFromAttribute offers number comparisons subject to the attribute's view decision.
func NewNumberConstraintFromAttribute(attributeCase filament.HasAttribute) *Constraint {
	return filament.FromAttribute(attributeCase, NewNumberConstraint)
}

// NewDateConstraint offers the standard date comparisons.
func NewDateConstraint(name string) *Constraint { return filament.NewDateConstraint(name) }

// NewDateConstraintFromAttribute offers date comparisons subject to the attribute's view decision.
func NewDateConstraintFromAttribute(attributeCase filament.HasAttribute) *Constraint {
	return filament.FromAttribute(attributeCase, NewDateConstraint)
}

// NewBooleanConstraint offers the standard boolean comparisons.
func NewBooleanConstraint(name string) *Constraint { return filament.NewBooleanConstraint(name) }

// NewBooleanConstraintFromAttribute offers true and false comparisons subject to the attribute's view decision.
func NewBooleanConstraintFromAttribute(attributeCase filament.HasAttribute) *Constraint {
	return filament.FromAttribute(attributeCase, NewBooleanConstraint)
}

// NewOperator starts a custom comparison and its inverse.
func NewOperator(name string) *Operator { return filament.NewOperator(name) }

// NewContainsOperator matches text anywhere in the value.
func NewContainsOperator() *Operator { return filament.NewContainsOperator() }

// NewStartsWithOperator matches a literal prefix.
func NewStartsWithOperator() *Operator { return filament.NewStartsWithOperator() }

// NewEndsWithOperator matches a literal suffix.
func NewEndsWithOperator() *Operator { return filament.NewEndsWithOperator() }

// NewEqualsOperator matches the entire text.
func NewEqualsOperator() *Operator { return filament.NewEqualsOperator() }

// NewIsFilledOperator treats null and empty strings as blank.
func NewIsFilledOperator() *Operator { return filament.NewIsFilledOperator() }

// NewIsMinOperator matches numbers greater than or equal to a number.
func NewIsMinOperator() *Operator { return filament.NewIsMinOperator() }

// NewIsMaxOperator matches numbers less than or equal to a number.
func NewIsMaxOperator() *Operator { return filament.NewIsMaxOperator() }

// NewIsBetweenOperator matches numbers from the first to the second, including both.
func NewIsBetweenOperator() *Operator { return filament.NewIsBetweenOperator() }

// NewNumberEqualsOperator matches one number.
func NewNumberEqualsOperator() *Operator { return filament.NewNumberEqualsOperator() }

// NewIsAfterOperator matches values on or after a date, a time or the start of a rolling window.
func NewIsAfterOperator() *Operator { return filament.NewIsAfterOperator() }

// NewIsBeforeOperator matches values on or before a date, a time or the start of a rolling window.
func NewIsBeforeOperator() *Operator { return filament.NewIsBeforeOperator() }

// NewIsDateOperator matches one calendar day.
func NewIsDateOperator() *Operator { return filament.NewIsDateOperator() }

// NewIsMonthOperator matches a month of any year, read from the stored value.
func NewIsMonthOperator() *Operator { return filament.NewIsMonthOperator() }

// NewIsYearOperator matches a calendar year.
func NewIsYearOperator() *Operator { return filament.NewIsYearOperator() }

// NewIsTrueOperator matches true values, or false values when inverted. Neither matches null.
func NewIsTrueOperator() *Operator { return filament.NewIsTrueOperator() }
