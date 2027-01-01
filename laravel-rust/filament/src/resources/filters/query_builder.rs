mod rule_builder;

#[cfg(feature = "database")]
use std::any::TypeId;
use std::collections::BTreeMap;
use std::sync::Arc;

#[cfg(feature = "database")]
use jiff::civil::{Date, DateTime};
#[cfg(feature = "database")]
use jiff::{Timestamp, ZonedDateTime};
#[cfg(feature = "database")]
use laravel::db::{self, Builder, Condition};
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value, json};

use super::{Filter, Indicator};
use crate::Context;
use crate::forms::BoxFuture;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::query_builder::{BooleanConstraint, DateConstraint, NumberConstraint, TextConstraint};
use crate::query_builder::{Constraint, Operator, OperatorContext, Related};
#[cfg(feature = "database")]
use crate::resources::attribute::Scalar;
use crate::resources::record_list::filter_error;
use crate::resources::{AttributeName, InvalidSelection, Rule, invalid_selection};
#[cfg(feature = "database")]
use crate::resources::{DisplayPlan, SelectedField};
use crate::schemas::Component;
#[cfg(feature = "database")]
use crate::tables::{Column, PaginationMode};
use rule_builder::RuleBuilder;

/// A filter for nested groups of rules joined with AND or OR.
#[derive(Debug)]
pub struct QueryBuilder<A = Context> {
    pub(crate) filter: Box<Filter<A>>,
    constraints: Option<Vec<Arc<Constraint<A>>>>,
    groups: Vec<&'static str>,
    max_rules: Arc<Rule<A, u64>>,
    max_nesting_depth: Arc<Rule<A, u64>>,
    available: Vec<Available<A>>,
    limits: (u64, u64),
}

impl<A> QueryBuilder<A> {
    /// Infers constraints from the list's readable, typed string, number, date and boolean
    /// attributes without options, and from the table's count and aggregate columns.
    #[must_use]
    pub fn new() -> Self {
        Self::named("queryBuilder")
    }

    /// Creates a query builder with a different filter name.
    #[must_use]
    pub fn named(name: &'static str) -> Self {
        Self {
            filter: Box::new(Filter::new(name).label(Prop::translated(
                "filament-query-builder::query-builder.label",
            ))),
            constraints: None,
            groups: Vec::new(),
            max_rules: Arc::new(50.into()),
            max_nesting_depth: Arc::new(5.into()),
            available: Vec::new(),
            limits: (50, 5),
        }
    }

    /// Identifies the filter in table and API requests.
    #[must_use]
    pub fn name(&self) -> &'static str {
        self.filter.name()
    }

    /// Replaces the filter's label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.filter.label = label.into();
        self
    }

    /// Turns off inference and adds constraints, replacing earlier definitions by name.
    #[must_use]
    pub fn constraints(mut self, constraints: impl IntoIterator<Item = Constraint<A>>) -> Self {
        let declared = self.constraints.get_or_insert_default();
        for constraint in constraints {
            if let Some(group) = constraint.group
                && !self.groups.contains(&group)
            {
                self.groups.push(group);
            }
            if let Some(item) = declared
                .iter_mut()
                .find(|item| item.name() == constraint.name())
            {
                *item = Arc::new(constraint);
            } else {
                declared.push(Arc::new(constraint));
            }
        }
        self
    }

    /// Limits the number of individual rules across all groups to a positive count, 50 by default.
    #[must_use]
    pub fn max_rules(mut self, count: impl Into<Rule<A, u64>>) -> Self {
        self.max_rules = Arc::new(count.into());
        self
    }

    /// Restores the default limit of 50 rules.
    #[must_use]
    pub fn without_max_rules(self) -> Self {
        self.max_rules(50)
    }

    /// Limits group depth to a positive count, 5 by default. The outer group is level 1.
    #[must_use]
    pub fn max_nesting_depth(mut self, depth: impl Into<Rule<A, u64>>) -> Self {
        self.max_nesting_depth = Arc::new(depth.into());
        self
    }

    /// Restores the default depth of 5 levels.
    #[must_use]
    pub fn without_max_nesting_depth(self) -> Self {
        self.max_nesting_depth(5)
    }

    /// Replaces the summary of the applied query.
    #[must_use]
    pub fn indicator(mut self, indicator: impl Into<Indicator>) -> Self {
        *self.filter = self.filter.indicator(indicator);
        self
    }

    /// Builds indicators from the caller and the validated rule tree.
    #[must_use]
    pub fn indicate_using<I>(
        mut self,
        build: impl Fn(&A, &Value) -> I + Send + Sync + 'static,
    ) -> Self
    where
        I: IntoIterator<Item: Into<Indicator>>,
    {
        *self.filter = self.filter.indicate_using(build);
        self
    }

    /// Modifies the scoped query before applying the rules.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn base_query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &Value) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        *self.filter = self.filter.base_query(modify);
        self
    }

    /// Removes the filter's base query callback.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_base_query(mut self) -> Self {
        self.filter.base_query = None;
        self
    }

    /// Applies the validated rule tree instead of running its operators' comparisons.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn query<M: Model>(
        mut self,
        modify: impl Fn(&A, Builder<M>, &Value) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        *self.filter = self.filter.query(modify);
        self
    }

    /// Restores the operators' grouped comparisons.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_query(mut self) -> Self {
        self.filter.query = None;
        self
    }

    #[cfg(feature = "database")]
    pub(in crate::resources) fn infer<M: Model + serde::Serialize>(
        &mut self,
        attributes: &[SelectedField<M>],
        display: Option<&DisplayPlan<'_, M>>,
        columns: &[Column<A>],
    ) {
        self.constraints.get_or_insert_with(|| {
            // A related value's type belongs to another model, but a count or other aggregate is
            // always a number. They follow the table's columns.
            let mut aggregates: Vec<_> = display
                .into_iter()
                .flat_map(DisplayPlan::number_aggregates)
                .collect();
            aggregates.sort_by_key(|(name, ..)| {
                columns
                    .iter()
                    .position(|column| column.cell.name.name == *name)
            });
            let aggregates = aggregates.into_iter().map(|(name, counts, case)| {
                let mut constraint = NumberConstraint::new(name).integer(counts);
                if let Some(case) = case {
                    constraint = constraint.with_case(case);
                }
                Arc::new(constraint)
            });
            attributes
                .iter()
                .filter_map(|field| {
                    let case = field.case.as_ref();
                    let kind = case
                        .and_then(|case| case.value_type())
                        .or(field.value_type)?;
                    // Rules on the model's key aren't useful filters.
                    if field.column.field == M::META.key.name()
                        || case.is_some_and(|case| case.option_list().is_some())
                    {
                        return None;
                    }
                    let is = |types: [TypeId; 2]| types.contains(&kind);
                    let name = field.column.field;
                    let mut constraint = if is(type_ids::<String>()) {
                        TextConstraint::new(name)
                    } else if is(type_ids::<Date>()) {
                        DateConstraint::new(name)
                    } else if is(type_ids::<Timestamp>())
                        || is(type_ids::<ZonedDateTime>())
                        || is(type_ids::<DateTime>())
                    {
                        DateConstraint::new(name).time(true)
                    } else if is(type_ids::<bool>()) {
                        BooleanConstraint::new(name)
                    } else {
                        match Scalar::classify(kind)? {
                            (Scalar::Integer, _) => NumberConstraint::new(name).integer(true),
                            (Scalar::Float | Scalar::Decimal, _) => NumberConstraint::new(name),
                            (Scalar::String | Scalar::Boolean, _) => return None,
                        }
                    }
                    .nullable(true);
                    if let Some(case) = case {
                        constraint = constraint.with_case(case.clone());
                    }
                    Some(Arc::new(constraint))
                })
                .chain(aggregates)
                .collect()
        });
    }

    pub(in crate::resources) async fn resolve(
        &mut self,
        access: &A,
        allowed: impl Fn(AttributeName) -> laravel::Result<bool>,
        related: impl Fn(&str) -> Option<Related>,
    ) -> laravel::Result<bool> {
        for constraint in self.constraints.iter().flatten() {
            // Freeze the target and visible operators before validating or rendering any rules.
            let target = constraint.target(access);
            let related = related(target.name).filter(|_| constraint.number);
            if related.is_none()
                && (target.name.contains('.') || target.name.contains("->") || !allowed(target)?)
            {
                continue;
            }
            if let Some(case) = constraint.attribute_case()
                && !case
                    .view_authorization_response(None::<&()>)
                    .await?
                    .allowed()
            {
                continue;
            }
            // Only number comparisons read related values, through their authorized subqueries.
            let operators = constraint
                .operators
                .iter()
                .filter(|operator| {
                    operator.is_visible(access, constraint)
                        && (related.is_none() || operator.compares_related())
                })
                .map(|operator| constraint.resolve_operator(access, operator, related))
                .collect::<laravel::Result<Vec<_>>>()?;
            if !operators.is_empty() {
                self.available.push(Available {
                    constraint: constraint.clone(),
                    attribute: target.name,
                    related,
                    operators,
                });
            }
        }
        if self.available.is_empty() {
            return Ok(false);
        }
        self.available.sort_by_key(|item| {
            self.groups
                .iter()
                .position(|group| Some(*group) == item.constraint.group)
        });
        self.limits = (
            (self.max_rules.0)(access),
            (self.max_nesting_depth.0)(access),
        );
        if self.limits.0 == 0 || self.limits.1 == 0 {
            return Err(laravel::Error::msg("query builder limits must be positive"));
        }
        Ok(true)
    }

    #[cfg(feature = "database")]
    pub(in crate::resources) fn description(&self) -> Map<String, Value> {
        self.available
            .iter()
            .map(|item| {
                (
                    item.constraint.name().to_owned(),
                    Value::Array(
                        item.operators
                            .iter()
                            .map(|operator| operator.name().into())
                            .collect(),
                    ),
                )
            })
            .collect()
    }

    /// Whether a constraint compares a related value or aggregate.
    #[cfg(feature = "database")]
    fn is_related(&self, constraint: &str) -> bool {
        self.available
            .iter()
            .any(|item| item.constraint.name() == constraint && item.related.is_some())
    }

    fn operator<'a>(&self, rule: &'a Value) -> Option<(&Operator<A>, OperatorContext<'a>)> {
        let item = self
            .available
            .iter()
            .find(|item| rule["constraint"] == item.constraint.name())?;
        let name = rule["operator"].as_str()?;
        let inverse = name.strip_suffix(".inverse");
        let operator = item
            .operators
            .iter()
            .find(|operator| operator.name() == inverse.unwrap_or(name))?;
        Some((
            operator,
            OperatorContext {
                constraint: item.constraint.name(),
                attribute: item.attribute,
                operator: operator.name(),
                is_inverse: inverse.is_some(),
                settings: &rule["settings"],
            },
        ))
    }

    pub(in crate::resources) async fn validate(
        &self,
        context: &Context,
        input: &Value,
        table: bool,
    ) -> laravel::Result<Value> {
        let mut remaining = self.limits.0;
        self.validate_group(context, input, table, "", 1, &mut remaining)
            .await
    }

    fn validate_group<'a>(
        &'a self,
        context: &'a Context,
        group: &'a Value,
        table: bool,
        path: &'a str,
        depth: u64,
        remaining: &'a mut u64,
    ) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let invalid = || invalid_selection(format!("filters.{}", self.name()));
            let rules = group["rules"].as_array().ok_or_else(invalid)?;
            if depth > self.limits.1
                || group.as_object().is_none_or(|group| group.len() != 2)
                || !matches!(group["boolean"].as_str(), Some("and" | "or"))
                || rules.is_empty()
                || rules.len() as u64 > *remaining
            {
                return Err(invalid());
            }
            let mut validated = Vec::with_capacity(rules.len());
            for (index, rule) in rules.iter().enumerate() {
                let prefix = format!("{path}rules.{index}.");
                if rule.get("rules").is_some() {
                    validated.push(
                        self.validate_group(context, rule, table, &prefix, depth + 1, remaining)
                            .await?,
                    );
                    continue;
                }
                *remaining = remaining.checked_sub(1).ok_or_else(invalid)?;
                let (operator, selected) = self.operator(rule).ok_or_else(invalid)?;
                if rule.as_object().is_none_or(|rule| {
                    rule.keys()
                        .any(|key| !matches!(key.as_str(), "constraint" | "operator" | "settings"))
                }) {
                    return Err(invalid());
                }
                let empty = Map::new();
                let settings = match rule.get("settings") {
                    Some(Value::Object(settings)) => settings,
                    None => &empty,
                    _ => return Err(invalid()),
                };
                let mut leaf = json!({"constraint": selected.constraint, "attribute": selected.attribute, "operator": rule["operator"]});
                let context = context.for_filters();
                if let Some(form) = operator.resolve_form(&context).await? {
                    let data = Box::pin(form.filter_input(&context, settings))
                        .await
                        .map_err(|error| {
                            if error.downcast_ref::<InvalidSelection>().is_some() {
                                return invalid();
                            }
                            let name = self.name();
                            if table {
                                filter_error(error, &format!("{name}.{prefix}settings"), true)
                            } else {
                                filter_error(error, name, false)
                            }
                        })?;
                    if data.as_object().is_some_and(|fields| !fields.is_empty()) {
                        leaf["settings"] = data;
                    }
                } else if !settings.is_empty() {
                    return Err(invalid());
                }
                if let Some((field, message)) = operator.settings_error(&leaf["settings"]) {
                    if !table {
                        return Err(invalid());
                    }
                    let field =
                        format!("arguments.filters.{}.{prefix}settings.{field}", self.name());
                    return Err(InvalidInput::new().with(field, message).into());
                }
                validated.push(leaf);
            }
            Ok(json!({"boolean": group["boolean"], "rules": validated}))
        })
    }

    /// The related values and aggregates that the rules of a validated group compare.
    #[cfg(feature = "database")]
    pub(in crate::resources) fn related_targets(&self, group: &Value) -> Vec<&'static str> {
        let mut names = Vec::new();
        for rule in group["rules"].as_array().expect("validated group") {
            if rule.get("rules").is_some() {
                names.extend(self.related_targets(rule));
            } else if let Some((_, selected)) = self.operator(rule)
                && self.is_related(selected.constraint)
            {
                names.push(selected.attribute);
            }
        }
        names
    }

    #[cfg(feature = "database")]
    #[expect(
        clippy::too_many_arguments,
        reason = "each group needs the list's scope, fields and related values"
    )]
    pub(in crate::resources) fn condition<M: Model + serde::Serialize>(
        &self,
        access: &A,
        scope: &Builder<M>,
        mode: PaginationMode,
        group: &Value,
        attributes: &[SelectedField<M>],
        display: Option<&DisplayPlan<'_, M>>,
        required: &mut Vec<&'static str>,
    ) -> laravel::Result<Option<Condition>> {
        let mut conditions = Vec::new();
        for rule in group["rules"].as_array().expect("validated group") {
            if rule.get("rules").is_some() {
                conditions.extend(
                    self.condition(access, scope, mode, rule, attributes, display, required)?,
                );
                continue;
            }
            let (operator, selected) = self.operator(rule).expect("validated rule");
            if self.is_related(selected.constraint) {
                // The plan verified the related values when it prepared their subqueries.
                if self.filter.query.is_none() {
                    let related = display
                        .and_then(|plan| plan.related_query(selected.attribute))
                        .ok_or_else(|| {
                            laravel::Error::msg("unprepared related query builder value")
                        })?;
                    conditions.push(operator.related_condition(
                        access,
                        scope,
                        mode,
                        related.order.clone(),
                        related.values.as_ref(),
                        &selected,
                    )?);
                }
                continue;
            }
            // Even an override may only use attributes included by the model's serializer.
            required.push(selected.attribute);
            if self.filter.query.is_some() {
                continue;
            }
            let field = attributes
                .iter()
                .find(|field| field.column.field == selected.attribute)
                .ok_or_else(|| laravel::Error::msg("unavailable resource attribute"))?;
            let expression = db::col(format!("{}.{}", M::META.table, field.column.name));
            let value_type = field
                .case
                .as_ref()
                .and_then(|case| case.value_type())
                .or(field.value_type);
            conditions
                .push(operator.condition(access, scope, mode, expression, value_type, &selected)?);
        }
        Ok(if conditions.is_empty() {
            None
        } else if group["boolean"] == "and" {
            // tenantquery:allow all: Combine conditions with AND without executing a query.
            Some(db::all(conditions))
        } else {
            Some(db::any(conditions))
        })
    }

    /// Adds each operator's description to a validated rule tree for data sources other than
    /// models.
    pub(crate) fn describe(&self, group: &Value) -> Value {
        let rules: Vec<_> = group["rules"]
            .as_array()
            .expect("validated group")
            .iter()
            .map(|rule| {
                if rule.get("rules").is_some() {
                    return self.describe(rule);
                }
                let (operator, selected) = self.operator(rule).expect("validated rule");
                let mut described = rule.clone();
                if let Value::Object(fields) = &mut described {
                    fields.extend(operator.describe(&selected));
                }
                described
            })
            .collect();
        json!({"boolean": group["boolean"], "rules": rules})
    }

    pub(crate) async fn render(
        &self,
        context: &Context,
        access: &A,
        value: Option<&Value>,
        fields: &mut Vec<Component>,
        indicators: &mut Vec<Value>,
    ) -> laravel::Result<()> {
        let mut constraints = Vec::new();
        let mut labels = BTreeMap::new();
        for item in &self.available {
            let constraint = &item.constraint;
            let label = constraint.label.resolve(context).await?;
            labels.insert(constraint.name(), (constraint.as_ref(), label.clone()));
            let mut operators = Vec::new();
            for operator in &item.operators {
                let mut rule = OperatorContext {
                    constraint: constraint.name(),
                    attribute: item.attribute,
                    operator: operator.name(),
                    is_inverse: false,
                    settings: &json!({}),
                };
                let direct = operator.resolve_label(access, &rule);
                rule.is_inverse = true;
                let context = context.for_filters();
                let (schema, defaults) = if let Some(form) = operator.resolve_form(&context).await?
                {
                    let mut node = Box::pin(form.render(&context, "settings")).await?;
                    (
                        node.schema,
                        node.props.remove("state").unwrap_or_else(|| json!({})),
                    )
                } else {
                    (Vec::new(), json!({}))
                };
                operators.push(json!({"name": operator.name(), "label": direct, "inverseLabel": operator.resolve_label(access, &rule), "schema": schema, "defaults": defaults}));
            }
            constraints.push(json!({
                "name": constraint.name(), "label": label, "group": constraint.group,
                "icon": constraint.icon.resolve(context).await?, "operators": operators,
            }));
        }
        if let Some(value) = value {
            self.filter
                .render_indicators(
                    context,
                    access,
                    value,
                    || self.summary(access, value, &labels),
                    indicators,
                )
                .await?;
        }
        fields.push(
            RuleBuilder::new(
                self.name(),
                self.filter.label.resolve(context).await?,
                constraints,
                self.limits,
            )
            .into(),
        );
        Ok(())
    }

    fn summary(
        &self,
        access: &A,
        group: &Value,
        labels: &BTreeMap<&str, (&Constraint<A>, String)>,
    ) -> String {
        let mut parts = Vec::new();
        for rule in group["rules"].as_array().expect("validated group") {
            if rule.get("rules").is_some() {
                parts.push(format!("({})", self.summary(access, rule, labels)));
            } else {
                let (operator, selected) = self.operator(rule).expect("validated rule");
                let (constraint, label) = &labels[selected.constraint];
                parts.push(operator.resolve_summary(access, &selected, constraint, label));
            }
        }
        let separator = crate::localization::get(if group["boolean"] == "and" {
            "filament-query-builder::query-builder.form.rules.item.and"
        } else {
            "filament-query-builder::query-builder.form.or_groups.block.or"
        });
        parts.join(&format!(" {separator} "))
    }
}

impl<A> Default for QueryBuilder<A> {
    fn default() -> Self {
        Self::new()
    }
}

impl<A> Clone for QueryBuilder<A> {
    fn clone(&self) -> Self {
        Self {
            filter: self.filter.clone(),
            constraints: self.constraints.clone(),
            groups: self.groups.clone(),
            max_rules: self.max_rules.clone(),
            max_nesting_depth: self.max_nesting_depth.clone(),
            available: Vec::new(),
            limits: self.limits,
        }
    }
}

#[derive(Debug)]
struct Available<A> {
    constraint: Arc<Constraint<A>>,
    attribute: &'static str,
    related: Option<Related>,
    operators: Vec<Operator<A>>,
}

#[cfg(feature = "database")]
fn type_ids<T: 'static>() -> [TypeId; 2] {
    [TypeId::of::<T>(), TypeId::of::<Option<T>>()]
}
