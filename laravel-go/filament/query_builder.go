package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// QueryBuilder filters records by nested groups of caller-selected rules.
type QueryBuilder struct {
	filter                    Filter
	constraints               []*Constraint
	groups                    []string
	maxRules, maxNestingDepth func(context.Context) (int, error)

	// Only a request-local copy has authorized targets and operators.
	available    map[string]constraintChoices
	limit, depth int
	table        bool
}

type constraintChoices struct {
	constraint *Constraint
	attribute  string
	operators  map[string]*Operator
	names      []string
}

var _ ListFilter = (*QueryBuilder)(nil)

// NewQueryBuilder infers text constraints for readable model strings without
// options, number constraints for integers, floats, decimals and a table's
// count and aggregate columns, date constraints for calendar dates and times,
// and boolean constraints for bools.
func NewQueryBuilder() *QueryBuilder {
	return (&QueryBuilder{filter: *NewFilter("queryBuilder")}).Label(func(ctx context.Context) (string, error) {
		return localization.Get(ctx, "filament-query-builder::query-builder.label"), nil
	}).WithoutMaxRules().WithoutMaxNestingDepth()
}

// Name is the key callers pass in ListOptions.Filters.
func (q *QueryBuilder) Name() string { return q.filter.name }

// Column is empty because each constraint has its own target.
func (q *QueryBuilder) Column() string { return "" }

// Clone copies the builder for a list to customize.
func (q *QueryBuilder) Clone() ListFilter {
	clone := *q
	clone.constraints, clone.groups = slices.Clone(q.constraints), slices.Clone(q.groups)

	return &clone
}

// Key changes the name callers pass in ListOptions.Filters.
func (q *QueryBuilder) Key(name string) *QueryBuilder {
	q.filter.name = name
	return q
}

// Label replaces the heading above the rules.
func (q *QueryBuilder) Label[V string | func(context.Context) (string, error)](label V) *QueryBuilder {
	q.filter.Label(label)
	return q
}

// Indicator replaces the default summary of applied rules.
func (q *QueryBuilder) Indicator[V string | *Indicator | func(context.Context) (string, error)](indicator V) *QueryBuilder {
	q.filter.Indicator(indicator)
	return q
}

// IndicateUsing builds indicators from the validated group.
func (q *QueryBuilder) IndicateUsing(indicate func(context.Context, map[string]any) ([]*Indicator, error)) *QueryBuilder {
	q.filter.IndicateUsing(indicate)
	return q
}

// Query replaces the default comparisons with a callback on the validated group.
func (q *QueryBuilder) Query[T any, V filterQuery[T]](query V) *QueryBuilder {
	q.filter.Query[T](query)
	return q
}

// ModifyQueryUsing sets the same callback as Query.
func (q *QueryBuilder) ModifyQueryUsing[T any, V filterQuery[T]](query V) *QueryBuilder {
	return q.Query[T](query)
}

// WithoutQuery restores the operators' comparisons.
func (q *QueryBuilder) WithoutQuery() *QueryBuilder {
	q.filter.query = nil
	return q
}

// BaseQuery modifies the scoped model query before applying the rules.
func (q *QueryBuilder) BaseQuery[T any, V filterQuery[T]](query V) *QueryBuilder {
	q.filter.BaseQuery[T](query)
	return q
}

// ModifyBaseQueryUsing sets the same callback as BaseQuery.
func (q *QueryBuilder) ModifyBaseQueryUsing[T any, V filterQuery[T]](query V) *QueryBuilder {
	return q.BaseQuery[T](query)
}

// WithoutBaseQuery removes the base query modifier.
func (q *QueryBuilder) WithoutBaseQuery() *QueryBuilder {
	q.filter.baseQuery = nil
	return q
}

// Constraints disables inference and adds or replaces constraints by name.
func (q *QueryBuilder) Constraints(constraints ...*Constraint) *QueryBuilder {
	if q.constraints == nil {
		q.constraints = []*Constraint{}
	}
	for _, constraint := range constraints {
		if constraint.group != "" && !slices.Contains(q.groups, constraint.group) {
			q.groups = append(q.groups, constraint.group)
		}
		index := slices.IndexFunc(q.constraints, func(other *Constraint) bool { return other.name == constraint.name })
		if index < 0 {
			q.constraints = append(q.constraints, constraint)
		} else {
			q.constraints[index] = constraint
		}
	}

	return q
}

// MaxRules limits the total number of comparisons across all groups.
func (q *QueryBuilder) MaxRules[V int | func(context.Context) (int, error)](count V) *QueryBuilder {
	q.maxRules = resourceSetting[int](count)
	return q
}

// WithoutMaxRules restores the default rule limit.
func (q *QueryBuilder) WithoutMaxRules() *QueryBuilder { return q.MaxRules(50) }

// MaxNestingDepth counts the outermost group as depth one.
func (q *QueryBuilder) MaxNestingDepth[V int | func(context.Context) (int, error)](depth V) *QueryBuilder {
	q.maxNestingDepth = resourceSetting[int](depth)
	return q
}

// WithoutMaxNestingDepth restores the default group depth.
func (q *QueryBuilder) WithoutMaxNestingDepth() *QueryBuilder { return q.MaxNestingDepth(5) }

// ResolveValue validates a rule tree against the list's authorized constraints.
func (q *QueryBuilder) ResolveValue(ctx context.Context, value any) (any, error) {
	input, err := wire.Normalize(value)
	if err != nil {
		return nil, InvalidSelection("filters." + q.Name())
	}
	remaining := q.limit
	group, _ := input.(map[string]any)

	return q.validateGroup(ctx, group, 1, &remaining, "")
}

func (q *QueryBuilder) condition() *Filter { return &q.filter }

// forFields offers the declared or inferred constraints on readable fields.
// Only number constraints compare the related values and aggregates in
// related, through their authorized, tenant-scoped subqueries. The table is
// nil for other lists.
func (q *QueryBuilder) forFields(ctx context.Context, fields map[string]resourceField, related map[string]*relatedValue, table *Table) (*QueryBuilder, error) {
	resolved := *q
	resolved.table = table != nil
	resolved.available = map[string]constraintChoices{}
	resolved.constraints = nil
	declared := q.constraints
	if declared == nil {
		for _, name := range slices.SortedFunc(maps.Keys(fields), func(left, right string) int {
			return cmp.Compare(fields[left].order, fields[right].order)
		}) {
			if constraint := fields[name].inferredConstraint(); constraint != nil {
				declared = append(declared, constraint)
			}
		}
		// Related values and aggregates follow the table's columns.
		columns := map[string]int{}
		if table != nil {
			for index, column := range table.columns {
				columns[column.columnBase().name] = index
			}
		}
		for _, name := range slices.SortedFunc(maps.Keys(related), func(left, right string) int {
			return cmp.Compare(columns[left], columns[right])
		}) {
			if constraint := related[name].inferredConstraint(); constraint != nil {
				declared = append(declared, constraint)
			}
		}
	}
	for _, constraint := range declared {
		// Freeze the target before checking it. Neither the browser nor a later
		// invocation of a callback can substitute a different column.
		target, err := constraint.attribute(ctx)
		if err != nil {
			return nil, err
		}
		value := related[target]
		if value != nil {
			if !constraint.number || strings.Contains(target, "->") {
				continue
			}
		} else if field, ok := fields[target]; !ok || field.related != nil || strings.Contains(target, ".") || strings.Contains(target, "->") {
			continue
		}
		denial, err := attributeDenial(ctx, constraint.attributeCase, false, nil)
		if err != nil {
			return nil, err
		}
		if denial != nil {
			continue
		}
		if value != nil {
			local := *constraint
			local.related = value
			constraint = &local
		}
		choices := constraintChoices{constraint: constraint, attribute: target, operators: map[string]*Operator{}}
		for _, operator := range constraint.operators {
			// Only number comparisons and base queries read a related value. Other
			// operators would read the target as a column of the model.
			if _, number := operator.comparison.(numberOperator); value != nil && operator.baseQuery == nil && (operator.query != nil || !number) {
				continue
			}
			visible, err := operator.isVisible(ctx)
			if err != nil {
				return nil, err
			}
			if visible {
				choices.operators[operator.name] = operator
				choices.names = append(choices.names, operator.name)
			}
		}
		if len(choices.names) > 0 {
			resolved.constraints = append(resolved.constraints, constraint)
			resolved.available[constraint.name] = choices
		}
	}
	if len(resolved.available) == 0 {
		return nil, nil
	}
	var err error
	resolved.limit, err = q.maxRules(ctx)
	if err != nil {
		return nil, err
	}
	resolved.depth, err = q.maxNestingDepth(ctx)
	if err != nil {
		return nil, err
	}
	if resolved.limit < 1 || resolved.depth < 1 {
		return nil, errors.New("filament: query builder limits must be positive")
	}

	return &resolved, nil
}

func (q *QueryBuilder) validateGroup(ctx context.Context, group map[string]any, depth int, remaining *int, path string) (map[string]any, error) {
	invalid := InvalidSelection("filters." + q.Name())
	boolean, _ := group["boolean"].(string)
	input, _ := group["rules"].([]any)
	if depth > q.depth || len(group) != 2 || boolean != "and" && boolean != "or" || len(input) == 0 || len(input) > *remaining {
		return nil, invalid
	}
	rules := make([]any, len(input))
	for index, item := range input {
		rule, _ := item.(map[string]any)
		prefix := fmt.Sprintf("%srules.%d.", path, index)
		if _, nested := rule["rules"]; nested {
			child, err := q.validateGroup(ctx, rule, depth+1, remaining, prefix)
			if err != nil {
				return nil, err
			}
			rules[index] = child

			continue
		}
		*remaining--
		settings := map[string]any{}
		if raw, supplied := rule["settings"]; supplied {
			var ok bool
			settings, ok = raw.(map[string]any)
			if !ok || len(rule) != 3 {
				return nil, invalid
			}
		} else if len(rule) != 2 {
			return nil, invalid
		}
		comparison, operator := q.comparison(rule)
		if *remaining < 0 || operator == nil {
			return nil, invalid
		}
		constraint := q.available[comparison.Constraint].constraint
		form, err := operator.settingsForm(ctx, constraint)
		if err != nil {
			return nil, err
		}
		if form != nil {
			settings, err = q.filter.validateForm(ctx, form, settings, q.table, false, prefix+"settings.")
			if err != nil {
				return nil, err
			}
		} else if len(settings) > 0 {
			return nil, invalid
		}
		var field, message string
		if operator.textPattern != nil {
			text, _ := settings["text"].(string)
			field = "text"
			switch {
			case text == "":
				message = localization.Get(ctx, "filament-query-builder::validation.text.required")
			case strings.ContainsRune(text, 0):
				message = localization.Get(ctx, "filament-query-builder::validation.text.null_bytes")
			case len(operator.textPattern(text)) > 50_000:
				message = localization.Get(ctx, "filament-query-builder::validation.text.pattern_too_long")
			}
		} else if operator.comparison != nil {
			field, message, err = operator.comparison.validate(ctx, constraint, settings)
			if err != nil {
				return nil, err
			}
		}
		if message != "" {
			if !q.table {
				return nil, invalid
			}
			field = "arguments.filters." + q.Name() + "." + prefix + "settings." + field
			failure := submissionErrors{Errors: map[string]any{field: message}}

			return nil, failure.inputError(field)
		}
		validated := map[string]any{"constraint": comparison.Constraint, "attribute": comparison.Attribute, "operator": rule["operator"]}
		if len(settings) > 0 {
			validated["settings"] = settings
		}
		rules[index] = validated
	}

	return map[string]any{"boolean": boolean, "rules": rules}, nil
}

func (q *QueryBuilder) comparison(rule map[string]any) (Rule, *Operator) {
	name, _ := rule["constraint"].(string)
	operator, _ := rule["operator"].(string)
	operator, inverse := strings.CutSuffix(operator, ".inverse")
	choices := q.available[name]

	return Rule{Constraint: name, Attribute: choices.attribute, Operator: operator, IsInverse: inverse}, choices.operators[operator]
}

func (q *QueryBuilder) validatedRule(data map[string]any) (Rule, *Operator) {
	rule, operator := q.comparison(data)
	if settings, ok := data["settings"].(map[string]any); ok {
		rule.Settings = cloneValue(settings).(map[string]any)
	}

	return rule, operator
}

func (q *QueryBuilder) summary(ctx context.Context, group map[string]any) (string, error) {
	var parts []string
	for _, item := range group["rules"].([]any) {
		data := item.(map[string]any)
		if _, nested := data["rules"]; nested {
			summary, err := q.summary(ctx, data)
			if err != nil {
				return "", err
			}
			parts = append(parts, "("+summary+")")

			continue
		}
		rule, operator := q.validatedRule(data)
		summary, err := operator.describe(ctx, rule, q.available[rule.Constraint].constraint)
		if err != nil {
			return "", err
		}
		parts = append(parts, summary)
	}

	separator := "filament-query-builder::query-builder.form.rules.item.and"
	if group["boolean"] == "or" {
		separator = "filament-query-builder::query-builder.form.or_groups.block.or"
	}

	return strings.Join(parts, " "+localization.Get(ctx, separator)+" "), nil
}

func (q *QueryBuilder) applyGroup[T any](ctx context.Context, query *db.Query, source *model.Builder[T], key string, group map[string]any, mode PaginationMode) (*db.Query, error) {
	for _, item := range group["rules"].([]any) {
		data := item.(map[string]any)
		join := query.WhereGroup
		if group["boolean"] == "or" {
			join = query.OrWhereGroup
		}
		var err error
		query = join(func(branch *db.Query) *db.Query {
			var result *db.Query
			if _, nested := data["rules"]; nested {
				result, err = q.applyGroup(ctx, branch, source, key, data, mode)
			} else {
				rule, operator := q.validatedRule(data)
				result, err = operator.apply(ctx, branch, source, key, rule, q.available[rule.Constraint].constraint, mode)
			}

			return cmp.Or(result, branch)
		})
		if err != nil {
			return query, err
		}
	}

	return query, nil
}

// describe adds each built-in comparison's description to a validated group
// for data sources other than models.
func (q *QueryBuilder) describe(ctx context.Context, group map[string]any) (map[string]any, error) {
	input := group["rules"].([]any)
	rules := make([]any, len(input))
	for index, item := range input {
		data := item.(map[string]any)
		if _, nested := data["rules"]; nested {
			described, err := q.describe(ctx, data)
			if err != nil {
				return nil, err
			}
			rules[index] = described

			continue
		}
		described := cloneValue(data).(map[string]any)
		if rule, operator := q.validatedRule(data); operator.comparison != nil {
			details, err := operator.comparison.describe(ctx, q.available[rule.Constraint].constraint, rule)
			if err != nil {
				return nil, err
			}
			maps.Copy(described, details)
		}
		rules[index] = described
	}

	return map[string]any{"boolean": group["boolean"], "rules": rules}, nil
}

func (q *QueryBuilder) apiValue(input any) (any, error) {
	raw, ok := input.(string)
	if !ok {
		return nil, InvalidSelection("filters." + q.Name())
	}
	value, err := wire.Object(json.RawMessage(raw))
	if err != nil {
		return nil, InvalidSelection("filters." + q.Name())
	}

	return value, nil
}
