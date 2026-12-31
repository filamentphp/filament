package filament

import (
	"context"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type ruleBuilder struct {
	FieldBase[*ruleBuilder]
	filter *QueryBuilder
}

var _ Field = (*ruleBuilder)(nil)

func newRuleBuilder(filter *QueryBuilder, label string) *ruleBuilder {
	field := &ruleBuilder{filter: filter}
	field.FieldBase = NewFieldBase(field, "rule-builder", filter.Name())

	return field.Label(label).ColumnSpanFull()
}

func (b *ruleBuilder) Props(ctx *Context, _ ResolvedField) (any, error) {
	var constraints []map[string]any
	for _, group := range append([]string{""}, b.filter.groups...) {
		for _, constraint := range b.filter.constraints {
			if constraint.group != group {
				continue
			}
			choices := b.filter.available[constraint.name]
			label, err := constraint.label.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			var icon string
			if constraint.icon != nil {
				icon, err = constraint.icon(ctx)
				if err != nil {
					return nil, err
				}
			}
			var operators []map[string]any
			for _, name := range choices.names {
				props, err := choices.operators[name].props(ctx, constraint, Rule{Constraint: constraint.name, Attribute: choices.attribute, Operator: name})
				if err != nil {
					return nil, err
				}
				operators = append(operators, props)
			}
			constraints = append(constraints, map[string]any{
				"name": constraint.name, "label": label, "group": wire.TextOrNull(group), "icon": wire.TextOrNull(icon), "operators": operators,
			})
		}
	}

	return map[string]any{"constraints": constraints, "maxRules": b.filter.limit, "maxNestingDepth": b.filter.depth}, nil
}

func (o *Operator) props(ctx context.Context, constraint *Constraint, rule Rule) (map[string]any, error) {
	label, err := o.label(ctx, rule)
	if err != nil {
		return nil, err
	}
	form, err := o.settingsForm(ctx, constraint)
	if err != nil {
		return nil, err
	}
	schema, defaults := []wireNode{}, map[string]any{}
	if form != nil {
		rendered, err := form.render(filterContext(ctx), "settings", nil)
		if err != nil {
			return nil, err
		}
		schema, defaults = rendered.Schema, rendered.Props.(formProps).State
	}
	rule.IsInverse = true
	inverseLabel, err := o.label(ctx, rule)
	if err != nil {
		return nil, err
	}

	return map[string]any{"name": o.name, "label": label, "inverseLabel": inverseLabel, "schema": schema, "defaults": defaults}, nil
}
