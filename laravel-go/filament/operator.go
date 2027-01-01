package filament

import (
	"cmp"
	"context"
	"errors"
	"strings"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// Rule describes one comparison. Settings are populated after validation;
// Column is the qualified attribute when applying a model query.
type Rule struct {
	Constraint, Attribute, Operator string
	IsInverse                       bool
	Settings                        map[string]any
	Column                          string
}

// Operator defines a comparison and its inverse.
type Operator struct {
	name             string
	label, summary   func(context.Context, Rule) (string, error)
	hidden, visible  func(context.Context) (bool, error)
	form             func(context.Context) ([]Component, error)
	query, baseQuery any
	castToString     func(context.Context) (bool, error)
	textPattern      func(string) string
	comparison       operatorComparison
	translationKey   string
}

// operatorComparison is a built-in operator's condition, which data sources other
// than models receive as a description instead.
type operatorComparison interface {
	// form returns the settings fields when the operator has no Form of its own.
	form(ctx context.Context, constraint *Constraint) ([]Component, error)
	// validate returns the settings field to reject, with the reason.
	validate(ctx context.Context, constraint *Constraint, settings map[string]any) (field, message string, err error)
	// summary returns the attribute label and the other replacements of the
	// default summary.
	summary(ctx context.Context, constraint *Constraint, rule Rule, attribute string) (string, []any, error)
	describe(ctx context.Context, constraint *Constraint, rule Rule) (map[string]any, error)
	condition(ctx context.Context, constraint *Constraint, rule Rule) (func(*db.Query) *db.Query, error)
}

// NewOperator starts a named comparison with no fields or database callback.
func NewOperator(name string) *Operator {
	if strings.TrimSpace(name) == "" || strings.HasSuffix(name, ".inverse") {
		panic("filament: an operator needs a name without the reserved .inverse suffix")
	}

	return (&Operator{name: name}).Label(defaultLabel(name)).Hidden(false).Visible(true)
}

// NewContainsOperator matches literal text anywhere in the value.
func NewContainsOperator() *Operator {
	return textOperator("contains", "contains", "%", "%")
}

// NewStartsWithOperator matches a literal prefix.
func NewStartsWithOperator() *Operator {
	return textOperator("startsWith", "starts_with", "", "%")
}

// NewEndsWithOperator matches a literal suffix.
func NewEndsWithOperator() *Operator {
	return textOperator("endsWith", "ends_with", "%", "")
}

// NewEqualsOperator matches the entire text.
func NewEqualsOperator() *Operator {
	return textOperator("equals", "equals", "", "")
}

// NewIsFilledOperator treats null and empty strings as blank.
func NewIsFilledOperator() *Operator {
	operator := NewOperator("isFilled")
	key := "filament-query-builder::query-builder.operators.is_filled"
	operator.Label(operatorLabels(key))
	operator.translationKey = key
	operator.castToString = resourceSetting[bool](false)

	return operator
}

// Name identifies the comparison without the inverse suffix.
func (o *Operator) Name() string { return o.name }

// Label sets the choice shown for this operator and its inverse.
func (o *Operator) Label[V string | func(context.Context) (string, error) | func(context.Context, Rule) (string, error)](label V) *Operator {
	o.label = operatorSetting[string](label)
	o.translationKey = ""

	return o
}

// Summary describes an applied comparison in the filter indicator.
func (o *Operator) Summary[V string | func(context.Context) (string, error) | func(context.Context, Rule) (string, error)](summary V) *Operator {
	o.summary = operatorSetting[string](summary)
	return o
}

// WithoutSummary restores the default rule summary.
func (o *Operator) WithoutSummary() *Operator {
	o.summary = nil
	return o
}

// Hidden excludes both choices even if Visible returns true.
func (o *Operator) Hidden[V bool | func(context.Context) (bool, error)](condition V) *Operator {
	o.hidden = resourceSetting[bool](condition)
	return o
}

// Visible controls whether callers can submit this comparison.
func (o *Operator) Visible[V bool | func(context.Context) (bool, error)](condition V) *Operator {
	o.visible = resourceSetting[bool](condition)
	return o
}

// Form validates each rule with its own direct-submit schema.
func (o *Operator) Form[V []Component | func(context.Context) ([]Component, error)](schema V) *Operator {
	o.form = resourceSetting[[]Component](schema)
	return o
}

// WithoutForm removes the custom settings fields, restoring a built-in date
// or number operator's own.
func (o *Operator) WithoutForm() *Operator {
	o.form = nil
	return o
}

// CastToString makes the filled operator compare a non-text attribute as text.
func (o *Operator) CastToString[V bool | func(context.Context) (bool, error)](condition V) *Operator {
	if o.castToString != nil {
		o.castToString = resourceSetting[bool](condition)
	}

	return o
}

type operatorQuery[T any] interface {
	func(context.Context, *model.Builder[T]) *model.Builder[T] | func(context.Context, *model.Builder[T], Rule) *model.Builder[T]
}

// Query adds conditions inside this rule's branch of the group.
func (o *Operator) Query[T any, V operatorQuery[T]](query V) *Operator {
	o.query = query
	return o
}

// ModifyQueryUsing sets the same callback as Query.
func (o *Operator) ModifyQueryUsing[T any, V operatorQuery[T]](query V) *Operator {
	return o.Query[T](query)
}

// WithoutQuery removes the column callback.
func (o *Operator) WithoutQuery() *Operator {
	o.query = nil
	return o
}

// BaseQuery takes precedence over Query and stays inside the same branch.
func (o *Operator) BaseQuery[T any, V operatorQuery[T]](query V) *Operator {
	o.baseQuery = query
	return o
}

// ModifyBaseQueryUsing sets the same callback as BaseQuery.
func (o *Operator) ModifyBaseQueryUsing[T any, V operatorQuery[T]](query V) *Operator {
	return o.BaseQuery[T](query)
}

// WithoutBaseQuery restores the column callback or built-in comparison.
func (o *Operator) WithoutBaseQuery() *Operator {
	o.baseQuery = nil
	return o
}

func operatorSetting[T any](value any) func(context.Context, Rule) (T, error) {
	if callback, ok := value.(func(context.Context, Rule) (T, error)); ok {
		return callback
	}
	setting := resourceSetting[T](value)

	return func(ctx context.Context, _ Rule) (T, error) { return setting(ctx) }
}

func operatorLabels(key string) func(context.Context, Rule) (string, error) {
	return func(ctx context.Context, rule Rule) (string, error) {
		if rule.IsInverse {
			return localization.Get(ctx, key+".label.inverse"), nil
		}

		return localization.Get(ctx, key+".label.direct"), nil
	}
}

var escapePattern = strings.NewReplacer("!", "!!", "%", "!%", "_", "!_", "[", "![")

func textOperator(name, key, prefix, suffix string) *Operator {
	operator := NewOperator(name)
	key = "filament-query-builder::query-builder.operators.text." + key
	operator.Label(operatorLabels(key)).Form([]Component{NewTextInput("text").Label(translated("filament-query-builder::query-builder.operators.text.form.text.label")).Required(true).Trim(true)})
	operator.translationKey = key
	operator.textPattern = func(text string) string { return prefix + escapePattern.Replace(text) + suffix }

	return operator
}

func (o *Operator) isVisible(ctx context.Context) (bool, error) {
	hidden, err := o.hidden(ctx)
	if err != nil || hidden {
		return false, err
	}

	return o.visible(ctx)
}

func (o *Operator) settingsForm(ctx context.Context, constraint *Constraint) (*formSettings, error) {
	var schema []Component
	var err error
	switch {
	case o.form != nil:
		schema, err = o.form(ctx)
	case o.comparison != nil:
		schema, err = o.comparison.form(ctx, constraint)
	}
	if err != nil || len(schema) == 0 {
		return nil, err
	}

	return NewForm("settings").SubmitAction(false).SubmitDirectly(true).Schema(schema).formBase(), nil
}

func (o *Operator) describe(ctx context.Context, rule Rule, constraint *Constraint) (string, error) {
	if o.summary != nil {
		return o.summary(ctx, rule)
	}
	var attribute string
	var err error
	if constraint.attributeLabel != nil {
		attribute, err = constraint.attributeLabel(ctx, rule)
	} else {
		attribute, err = constraint.label.Resolve(newContext(ctx, nil))
	}
	if err != nil {
		return "", err
	}
	var values []any
	if o.comparison != nil {
		if attribute, values, err = o.comparison.summary(ctx, constraint, rule, attribute); err != nil {
			return "", err
		}
	} else if o.textPattern != nil {
		values = []any{"text", rule.Settings["text"]}
	}
	if o.translationKey != "" {
		direction := ".summary.direct"
		if rule.IsInverse {
			direction = ".summary.inverse"
		}

		return localization.Get(ctx, o.translationKey+direction, append([]any{"attribute", attribute}, values...)...), nil
	}
	label, err := o.label(ctx, rule)
	if err != nil {
		return "", err
	}
	summary := attribute + " " + changeFirst(label, unicode.ToLower)
	for index := 1; index < len(values); index += 2 {
		if value, ok := values[index].(string); ok {
			summary += " " + value
		}
	}

	return summary, nil
}

func (o *Operator) apply[T any](ctx context.Context, query *db.Query, source *model.Builder[T], key string, rule Rule, constraint *Constraint, mode PaginationMode) (*db.Query, error) {
	rule.Column = modelTable[T]() + "." + rule.Attribute
	if callback := cmp.Or(o.baseQuery, o.query); callback != nil {
		// WhereGroup supplies an empty builder. Give application code the
		// scoped source instead, then constrain only this branch by its keys.
		matched := source.Scope(func(scoped *model.Builder[T]) *model.Builder[T] {
			if modify, ok := callback.(func(context.Context, *model.Builder[T]) *model.Builder[T]); ok {
				return modify(ctx, scoped)
			}

			return callback.(func(context.Context, *model.Builder[T], Rule) *model.Builder[T])(ctx, scoped, rule)
		})

		keys := matched.Reorder().Select(key)
		if mode == PaginationModeDefault {
			return query.WhereIn(modelTable[T]()+"."+key, keys), nil
		}

		return query.WhereExists(correlatedKeys[T](keys, key)), nil
	}

	if o.comparison != nil {
		condition, err := o.comparison.condition(ctx, constraint, rule)
		if err != nil {
			return nil, err
		}

		return query.WhereGroup(condition), nil
	}
	// On() can select a different driver from the request's default connection.
	// Quote identifiers and choose casts when the query is compiled.
	if o.textPattern != nil {
		pattern := o.textPattern(rule.Settings["text"].(string))
		comparison := " like "
		if rule.IsInverse {
			comparison = " not like "
		}

		return query.WhereGroupOn(func(conn *db.DB, branch *db.Query) *db.Query {
			column, parameter := conn.Dialect().Quote(rule.Column), "?"
			if conn.Dialect() == db.Postgres {
				column, parameter = "lower("+column+"::text)", "lower(?)"
			}

			return branch.WhereRaw(column+comparison+parameter+" escape '!'", pattern)
		}), nil
	}
	if o.castToString == nil {
		return nil, errors.New("filament: an operator on a model needs a query")
	}
	cast, err := o.castToString(ctx)
	if err != nil {
		return nil, err
	}

	return query.WhereGroupOn(func(conn *db.DB, branch *db.Query) *db.Query {
		dialect := conn.Dialect()
		column := dialect.Quote(rule.Column)
		if dialect == db.Postgres {
			column += "::text"
		} else if cast && (dialect == db.MySQL || dialect == db.MariaDB) {
			column = "cast(" + column + " as char)"
		}
		if rule.IsInverse {
			return branch.WhereNull(rule.Column).OrWhereRaw(column + " = ''")
		}

		return branch.WhereNotNull(rule.Column).WhereRaw(column + " <> ''")
	}), nil
}
