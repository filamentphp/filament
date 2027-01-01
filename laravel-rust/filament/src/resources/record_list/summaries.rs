use std::sync::Arc;

#[cfg(feature = "database")]
use std::any::TypeId;
#[cfg(feature = "database")]
use std::collections::{BTreeMap, BTreeSet};
#[cfg(feature = "database")]
use std::fmt;
#[cfg(feature = "database")]
use std::marker::PhantomData;
#[cfg(feature = "database")]
use std::pin::Pin;

#[cfg(feature = "database")]
use laravel::db::{self, Builder, Condition, Decode, Driver, Expr, FromRow, Row, Selection};
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use laravel::numeric::Decimal;
#[cfg(feature = "database")]
use laravel::time::Timestamp;
#[cfg(feature = "database")]
use laravel::time::civil::{Date, DateTime, Time};
#[cfg(feature = "database")]
use laravel_database::db::BuilderInternals;
#[cfg(feature = "database")]
use serde::Serialize;
#[cfg(feature = "database")]
use serde::de::DeserializeOwned;
#[cfg(feature = "database")]
use serde_json::{Map, Value, json};

#[cfg(feature = "database")]
use crate::forms::BoxFuture;

use super::{AttributeName, ListLayers, PaginationMode, RecordList, Rule};
#[cfg(feature = "database")]
use super::{
    GroupInput, ListQuery, ListSource, Paginate, RecordPage, ResolvedList, invalid_selection,
};
#[cfg(feature = "database")]
use crate::resources::attribute::Scalar;
#[cfg(feature = "database")]
use crate::resources::attribute::SelectedField;
#[cfg(feature = "database")]
use crate::resources::display::DisplayPlan;
#[cfg(feature = "database")]
use crate::tables::summarizers::Kind;
use crate::tables::summarizers::{IntoSummarizers, Settings};
#[cfg(feature = "database")]
use crate::tables::{Column, Direction, Group};

/// A summary a list declares: its ID, attribute and summarizer.
pub(crate) type Declared<A> = (String, AttributeName, Arc<Settings<A>>);

impl<A> RecordList<A> {
    /// Adds summaries of an attribute, shown under the table column with the same name. A
    /// summary replaces an earlier one with the same ID.
    ///
    /// # Panics
    ///
    /// Panics if a summary ID contains anything but letters, numbers, `_` and `-`, or only
    /// digits.
    #[must_use]
    pub fn summarize<Shape>(
        mut self,
        attribute: impl Into<AttributeName>,
        summarizers: impl IntoSummarizers<A, Shape>,
    ) -> Self {
        let attribute = attribute.into();
        assert!(
            !attribute.name.trim().is_empty(),
            "expected an attribute to summarize"
        );
        for summarizer in summarizers.into_summarizers() {
            let id = summarizer
                .id
                .clone()
                .unwrap_or_else(|| summarizer.default_id(attribute.name));
            assert!(
                is_summary_id(&id),
                "summary IDs may contain only letters, numbers, underscores and hyphens, and not only digits: [{id}]"
            );
            self.summarizers.retain(|(other, _, _)| *other != id);
            self.summarizers.push((id, attribute, Arc::new(summarizer)));
        }
        self
    }

    /// Chooses whether tables summarize the current page, which they do by default.
    #[must_use]
    pub fn summaries_page_condition(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.page_summary = Some(condition.into());
        self
    }

    /// Chooses whether tables and the API summarize all matching records. By default, numbered
    /// pagination does, while simple and cursor pagination, which don't count every record,
    /// only summarize the page.
    #[must_use]
    pub fn summaries_all_table_condition(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.all_table_summary = Some(condition.into());
        self
    }
}

pub(crate) fn is_summary_id(id: &str) -> bool {
    id.starts_with(|character: char| character.is_ascii_alphanumeric())
        && !id.bytes().all(|byte| byte.is_ascii_digit())
        && id
            .chars()
            .all(|character| character.is_ascii_alphanumeric() || matches!(character, '_' | '-'))
}

impl<A> ListLayers<'_, A> {
    /// The summaries of the list, where a later definition replaces an inherited one by ID.
    pub(crate) fn summarizers(&self) -> laravel::Result<Vec<Declared<A>>> {
        if self
            .narrowed
            .as_ref()
            .is_some_and(|list| !list.summarizers.is_empty())
        {
            return Err(laravel::Error::msg(
                "define summaries on the source list, then limit them with only()",
            ));
        }
        let mut summarizers: Vec<Declared<A>> = Vec::new();
        for list in self.table.into_iter().chain(self.default).chain(self.named) {
            for (id, attribute, summarizer) in &list.summarizers {
                summarizers.retain(|(other, _, _)| other != id);
                summarizers.push((id.clone(), *attribute, Arc::clone(summarizer)));
            }
        }
        Ok(summarizers)
    }

    #[cfg(feature = "database")]
    pub(crate) fn has_summarizers(&self) -> bool {
        self.table
            .into_iter()
            .chain(self.default)
            .chain(self.named)
            .any(|list| !list.summarizers.is_empty())
    }

    pub(crate) fn has_page_summary(&self, access: &A) -> bool {
        self.summary_condition(access, |list| list.page_summary.as_ref())
            .unwrap_or(true)
            && self.narrowed_condition(access, |list| list.page_summary.as_ref())
    }

    pub(crate) fn has_all_table_summary(&self, access: &A, mode: PaginationMode) -> bool {
        // Simple and cursor pagination avoid reading every matching record unless asked.
        self.summary_condition(access, |list| list.all_table_summary.as_ref())
            .unwrap_or(mode == PaginationMode::Default)
            && self.narrowed_condition(access, |list| list.all_table_summary.as_ref())
    }

    fn summary_condition(
        &self,
        access: &A,
        condition: impl Fn(&RecordList<A>) -> Option<&Rule<A, bool>>,
    ) -> Option<bool> {
        self.page
            .into_iter()
            .chain(self.named)
            .chain(self.default)
            .chain(self.table)
            .find_map(&condition)
            .map(|rule| (rule.0)(access))
    }

    // An API or data source may turn a summary off, never on.
    fn narrowed_condition(
        &self,
        access: &A,
        condition: impl Fn(&RecordList<A>) -> Option<&Rule<A, bool>>,
    ) -> bool {
        self.narrowed
            .as_deref()
            .and_then(condition)
            .is_none_or(|rule| (rule.0)(access))
    }
}

/// One summary the caller may read, with the column it summarizes in the derived table.
#[cfg(feature = "database")]
pub(crate) struct ListSummary<A> {
    pub id: String,
    pub attribute: &'static str,
    pub summarizer: Arc<Settings<A>>,
    column: String,
    /// The type that decodes the ends of a range, from the summarized field.
    value_type: Option<TypeId>,
}

/// Which groups [`ListSummaries::groups()`] summarizes.
#[cfg(feature = "database")]
pub(crate) enum GroupWindow {
    /// The groups of the rows on this page.
    Page(Box<Condition>),
    /// The groups from `skip` to `skip + take`, in the order of their keys.
    Ordered {
        direction: Direction,
        skip: u64,
        take: u64,
    },
}

/// The values of one group's summaries.
#[cfg(feature = "database")]
pub(crate) struct GroupValues {
    pub key: Option<String>,
    /// The smallest record key in the group.
    pub record: Value,
    pub values: Vec<Value>,
}

#[cfg(feature = "database")]
impl<M: Model, A> ListQuery<M, A> {
    fn summary_query(&self, query: &Builder<M>) -> Builder {
        self.linked(query, self.list.direction)
            .unwrap_or_else(|| query.untyped())
    }

    pub(crate) fn summary_page(&self, page: &RecordPage<M::Key>) -> Condition {
        if self.links.is_some() {
            return db::col("filament_links.link_key").is_in(self.link_keys.clone());
        }
        M::META
            .key
            .expr()
            .is_in(page.records.iter().map(|record| record.key.clone()))
    }

    pub(crate) fn group_representatives(mut self, groups: &[GroupValues]) -> laravel::Result<Self> {
        let records: Vec<_> = groups.iter().map(|group| group.record.clone()).collect();
        let driver = self.query.driver()?;
        self.query = self.query.filter(group_records::<M>(driver, &records));
        // Each representative is a scoped model. Repeating its links could crowd out later groups.
        self.links = None;
        self.list.size = groups.len() as u64;
        Ok(self)
    }
}

#[cfg(feature = "database")]
enum GroupField {
    Column(String),
    Related(Expr),
    Custom(Expr),
}

#[cfg(feature = "database")]
struct GroupSource<A> {
    group: Group<A>,
    field: GroupField,
    numeric: bool,
    /// The type that decodes the group keys, from the grouped model field.
    value_type: Option<TypeId>,
}

/// What a table displays, which limits its summaries to visible columns.
#[cfg(feature = "database")]
pub(crate) struct SummaryDisplay<'a, 'p, M: Model, A> {
    pub plan: &'a DisplayPlan<'p, M>,
    pub columns: &'a [Column<A>],
    pub visible: BTreeSet<&'static str>,
}

/// Calculates a list's summaries in the database over the records a query matches, in a
/// fixed number of queries: one for the built-in summaries and one for each narrowed or
/// custom summary.
#[cfg(feature = "database")]
pub(crate) struct ListSummaries<'a, M: Model, A> {
    access: &'a A,
    rows: Builder,
    model: PhantomData<fn() -> M>,
    pub summaries: Vec<ListSummary<A>>,
    group: Option<GroupSource<A>>,
}

#[cfg(feature = "database")]
impl<'a, M: Model + Serialize, A: Sync> Paginate<'a, M, A> {
    /// Whether the list summarizes the page and all matching records.
    pub(crate) fn summary_scopes(&self, mode: PaginationMode) -> laravel::Result<(bool, bool)> {
        let layers = self.layers()?;
        Ok((
            layers.has_page_summary(self.access),
            layers.has_all_table_summary(self.access, mode),
        ))
    }

    /// The summaries of the prepared list the caller may read. A summary needs an attribute
    /// the caller may view without a specific record, since a per-record rule can't apply to
    /// a total. Tables may also summarize a related value they display through a readable
    /// to-one relationship.
    pub(crate) async fn list_summaries(
        &self,
        prepared: &ListQuery<M, A>,
        display: Option<&SummaryDisplay<'_, '_, M, A>>,
        requested: Option<&BTreeSet<String>>,
    ) -> laravel::Result<Option<ListSummaries<'a, M, A>>> {
        let Some(filtered) = &prepared.filtered else {
            return Ok(None);
        };
        let layers = self.layers()?;
        let (summaries, related) = self
            .available_summaries(
                &layers,
                &prepared.attributes,
                &prepared.list,
                display,
                requested,
            )
            .await?;
        if summaries.is_empty() {
            return Ok(None);
        }

        // Cursor pages don't know where a group starts or ends, and a per-record view rule on
        // the group's attribute can't apply to a group's key.
        let restricted = |group: &Group<A>| {
            prepared
                .list
                .grouping
                .restricted
                .contains(group.identifier())
                || display.is_some_and(|display| {
                    display.columns.iter().any(|column| {
                        column.cell.name.name == group.field().name
                            && column
                                .cell
                                .attribute_case
                                .as_ref()
                                .is_some_and(|case| case.restricts_view())
                    })
                })
        };
        let group = match (prepared.list.grouping.active(), &prepared.group_input) {
            (Some(group), Some(input))
                if prepared.mode != PaginationMode::Cursor
                    && group.can_summarize()
                    && !restricted(group) =>
            {
                let (field, numeric, value_type) =
                    if let Some(key) = group.summary_key_expression(self.access) {
                        (GroupField::Custom(key), false, None)
                    } else {
                        match input {
                            GroupInput::Field(field) => (
                                GroupField::Column(field.column.name.to_owned()),
                                field.value_type.and_then(Scalar::classify).is_some_and(
                                    |(scalar, _)| {
                                        matches!(
                                            scalar,
                                            Scalar::Boolean
                                                | Scalar::Integer
                                                | Scalar::Float
                                                | Scalar::Decimal
                                        )
                                    },
                                ),
                                // A date group's key is already a calendar day.
                                summary_type(field.value_type).filter(|_| !group.date),
                            ),
                            GroupInput::Related(expression, _) => {
                                (GroupField::Related(expression.clone()), false, None)
                            }
                        }
                    };
                Some(GroupSource {
                    group: group.clone(),
                    field,
                    numeric,
                    value_type,
                })
            }
            _ => None,
        };

        let mut selections: Vec<Selection> = vec![db::col(format!("{}.*", M::META.table)).into()];
        selections.extend(related);
        match group.as_ref().map(|group| &group.field) {
            Some(GroupField::Column(column)) => selections
                .push(db::col(format!("{}.{column}", M::META.table)).alias("filament_group_value")),
            Some(GroupField::Related(expression)) => {
                selections.push(expression.clone().alias("filament_group_value"));
            }
            Some(GroupField::Custom(_)) | None => {}
        }
        Ok(Some(ListSummaries {
            access: self.access,
            rows: prepared
                .summary_query(filtered)
                .unordered()
                .select(selections),
            model: PhantomData,
            summaries,
            group,
        }))
    }

    /// The summaries an API read of the list offers, by ID, and whether it offers them for
    /// each group.
    pub(in crate::resources) async fn offered_summaries(
        &self,
        layers: &ListLayers<'_, A>,
        attributes: &[SelectedField<M>],
        list: &ResolvedList<A>,
        mode: PaginationMode,
    ) -> laravel::Result<(Vec<(String, Arc<Settings<A>>)>, bool)> {
        let (summaries, _) = self
            .available_summaries(layers, attributes, list, None, None)
            .await?;
        let groups = mode != PaginationMode::Cursor
            && list.grouping.groups.iter().any(|group| {
                group.can_summarize() && !list.grouping.restricted.contains(group.identifier())
            });
        Ok((
            summaries
                .into_iter()
                .map(|summary| (summary.id, summary.summarizer))
                .collect(),
            groups,
        ))
    }

    async fn available_summaries(
        &self,
        layers: &ListLayers<'_, A>,
        attributes: &[SelectedField<M>],
        list: &ResolvedList<A>,
        display: Option<&SummaryDisplay<'_, '_, M, A>>,
        requested: Option<&BTreeSet<String>>,
    ) -> laravel::Result<(Vec<ListSummary<A>>, Vec<Selection>)> {
        let resource = match &self.source {
            ListSource::Resource(resource) => Some(*resource),
            ListSource::Query { resource, .. } => *resource,
        };
        let mut summaries = Vec::new();
        let mut related = Vec::new();
        for (id, attribute, summarizer) in layers.summarizers()? {
            if requested.is_some_and(|ids| !ids.contains(&id)) || summarizer.is_hidden(self.access)
            {
                continue;
            }
            attribute.resolve::<M>()?;
            let name = attribute.name;
            if list.denied_columns.contains(name)
                || list
                    .fields
                    .as_ref()
                    .is_some_and(|fields| !fields.contains(name) && !name.contains('.'))
            {
                continue;
            }
            if let Some(display) = display {
                if !display.visible.contains(name) {
                    continue;
                }
                if let Some(column) = display
                    .columns
                    .iter()
                    .find(|column| column.cell.name.name == name)
                    && (column.cell.aggregate.is_some()
                        || column
                            .cell
                            .attribute_case
                            .as_ref()
                            .is_some_and(|case| case.restricts_view())
                        || !column.cell.can_view_column().await?)
                {
                    continue;
                }
            }
            let (column, value_type) = if name.contains('.') {
                // A related value must be one value per record, through a relationship the
                // caller may read, which only tables display.
                let (Some(display), Some(resource)) = (display, resource) else {
                    continue;
                };
                let relationships = resource.allowed_relationships(self.access);
                if !layers.selects(name)
                    || !relationships.allows_group(name)
                    || display
                        .plan
                        .cases
                        .get(name)
                        .is_some_and(|case| case.restricts_view())
                {
                    continue;
                }
                let context = match self.context {
                    Some(context) => context.clone(),
                    None => crate::Context::current(),
                };
                let (expression, _) = relationships.group_input(&context, name)?;
                let alias = format!("filament_summary_{}", related.len());
                related.push(expression.alias(alias.clone()));
                (alias, None)
            } else {
                let Some(field) = attributes.iter().find(|field| field.column.field == name) else {
                    continue;
                };
                if field
                    .case
                    .as_ref()
                    .is_some_and(|case| case.restricts_view())
                {
                    continue;
                }
                (field.column.name.to_owned(), summary_type(field.value_type))
            };
            summaries.push(ListSummary {
                id,
                attribute: name,
                summarizer,
                column,
                value_type,
            });
        }
        Ok((summaries, related))
    }
}

#[cfg(feature = "database")]
impl<M: Model, A> ListSummaries<'_, M, A> {
    pub(crate) fn can_summarize_groups(&self) -> bool {
        self.group.is_some()
    }

    pub(crate) fn group(&self) -> Option<&Group<A>> {
        self.group.as_ref().map(|group| &group.group)
    }

    pub(crate) fn ids(&self) -> Vec<usize> {
        (0..self.summaries.len()).collect()
    }

    /// The summaries of every matching record.
    pub(crate) async fn all(&self, which: &[usize]) -> laravel::Result<Vec<Value>> {
        self.calculate(self.rows.clone(), which).await
    }

    /// The summaries of the records on a page.
    pub(crate) async fn page(
        &self,
        which: &[usize],
        page: Condition,
    ) -> laravel::Result<Vec<Value>> {
        self.calculate(self.rows.clone().filter(page), which).await
    }

    /// Summarizes the groups in `window`, and counts every group the window chooses from.
    pub(crate) async fn groups(
        &self,
        which: &[usize],
        window: GroupWindow,
    ) -> laravel::Result<(Vec<GroupValues>, u64)> {
        let source = self.group.as_ref().expect("a summarized grouping");
        let mut outer = Self::outer(self.rows.clone());
        let driver = outer.driver()?;
        let (_, grouped, group_key) = source.expressions(Self::group_field(), driver);
        if let GroupWindow::Page(page) = &window {
            outer = self.restrict_to(outer, &grouped, page);
        }
        let (mut selections, separate) = self.selects(which, false);
        selections.push(group_key.clone().alias("filament_group_key"));
        selections.push(
            comparable_key(Self::key_column(), driver)
                .min()
                .alias("filament_group_record"),
        );
        let mut query = outer
            .clone()
            .untyped()
            .select(selections)
            .group_by([grouped.clone()]);
        let mut total = None;
        if let GroupWindow::Ordered {
            direction,
            skip,
            take,
        } = &window
        {
            total = Some(
                outer
                    .clone()
                    .untyped()
                    .select([group_key.clone().alias("filament_group_key")])
                    .group_by([grouped.clone()])
                    .count()
                    .await?,
            );
            // Keys that a case-insensitive collation sorts as equal still belong to distinct
            // groups, so their records break the tie.
            query = query
                .order_by(db::col("filament_group_key").order(*direction))
                .order_by(db::col("filament_group_record").order(*direction))
                .offset(*skip)
                .limit(*take);
        }
        let mut groups = Vec::new();
        for row in query.get::<Selected>().await? {
            let key = row.get("filament_group_key", source.value_type);
            groups.push(GroupValues {
                key: source.group.summary_key(&key)?,
                record: row.get("filament_group_record", None),
                values: self.states(&row, which),
            });
        }
        let total = total.unwrap_or(groups.len() as u64);
        if matches!(window, GroupWindow::Ordered { .. }) && !separate.is_empty() {
            // Separate summaries only need the groups in the window, each found through one
            // of its records.
            let records: Vec<_> = groups.iter().map(|group| group.record.clone()).collect();
            outer = self.restrict_to(outer, &grouped, &group_records::<M>(driver, &records));
        }

        for &index in &separate {
            let position = which
                .iter()
                .position(|item| *item == index)
                .expect("requested");
            let summary = &self.summaries[index];
            if summary.summarizer.has_using() {
                // A custom calculation takes one query per group, so it only runs for the
                // groups in the window.
                for group in &mut groups {
                    group.values[position] = self
                        .calculate_group(summary, &outer, &grouped, group, driver)
                        .await?;
                }
                continue;
            }
            let mut narrowed = outer.clone();
            summary.summarizer.narrow(self.access, &mut narrowed)?;
            let (mut selections, _) = self.selects(&[index], true);
            selections.push(group_key.clone().alias("filament_group_key"));
            let mut states = Vec::new();
            for row in narrowed
                .untyped()
                .select(selections)
                .group_by([grouped.clone()])
                .get::<Selected>()
                .await?
            {
                let key = row.get("filament_group_key", source.value_type);
                states.push((source.group.summary_key(&key)?, self.states(&row, &[index])));
            }
            for group in &mut groups {
                group.values[position] = states
                    .iter()
                    .find(|(key, _)| *key == group.key)
                    .map_or_else(
                        || self.state(index, &Selected::default(), 0),
                        |(_, values)| values[0].clone(),
                    );
            }
        }
        Ok((groups, total))
    }

    /// Runs a custom calculation over the records of one group, which its representative
    /// record identifies.
    async fn calculate_group(
        &self,
        summary: &ListSummary<A>,
        outer: &Builder<M>,
        grouped: &Expr,
        group: &GroupValues,
        driver: Driver,
    ) -> laravel::Result<Value> {
        let scoped = if group.key.is_none() {
            outer.clone().filter(grouped.clone().is_null())
        } else {
            let representative = Self::outer(self.rows.clone())
                .untyped()
                .select([grouped.clone()])
                .filter(comparable_key(Self::key_column(), driver).eq(bind_value(&group.record)))
                .limit(1);
            outer
                .clone()
                .filter(db::raw!("({grouped}) = ({representative})"))
        };
        summary
            .summarizer
            .calculate(self.access, scoped, Self::column(summary))
            .await
    }

    /// Keeps the groups of the records `records` matches, with a semi-join on their group
    /// values.
    fn restrict_to(&self, outer: Builder<M>, grouped: &Expr, records: &Condition) -> Builder<M> {
        // Inside each subquery, the derived table's name refers to the page's rows.
        let page = || Self::outer(self.rows.clone().filter(records.clone())).untyped();
        let values = page().select([grouped.clone()]);
        let nulls = page()
            .select([Expr::from(db::raw!("1"))])
            .filter(grouped.clone().is_null());
        outer.filter(db::raw!(
            "(({grouped}) in {values} or (({grouped}) is null and exists {nulls}))"
        ))
    }

    fn key_column() -> Expr {
        db::col(format!("{}.{}", table_alias::<M>(), M::META.key.name()))
    }

    /// The group key of the record at `offset` in the ordered list, or `None` without one.
    pub(crate) async fn key_at(
        &self,
        ordered: &ListQuery<M, A>,
        offset: u64,
    ) -> laravel::Result<Option<Option<String>>> {
        let source = self.group.as_ref().expect("a summarized grouping");
        let field = match &source.field {
            GroupField::Column(column) => db::col(format!("{}.{column}", M::META.table)),
            GroupField::Related(expression) => expression.clone(),
            GroupField::Custom(_) => db::col("filament_unused"),
        };
        let (value, _, _) = source.expressions(field, ordered.query.driver()?);
        let Some(row) = ordered
            .summary_query(&ordered.query)
            .select([value.alias("filament_group_key")])
            .offset(offset)
            .limit(1)
            .first::<Selected>()
            .await?
        else {
            return Ok(None);
        };
        let key = row.get("filament_group_key", source.value_type);
        Ok(Some(source.group.summary_key(&key)?))
    }

    fn group_field() -> Expr {
        db::col(format!("{}.filament_group_value", table_alias::<M>()))
    }

    fn outer(rows: Builder) -> Builder<M> {
        // Name the derived table after the model's table, so `query()` and `using()` can refer
        // to its columns as usual.
        #[expect(
            clippy::disallowed_methods,
            reason = "summarize the tenant-scoped and filtered records in a derived table"
        )]
        let outer = Builder::new(rows.on.clone(), db::sub(rows, table_alias::<M>()));
        outer
    }

    fn column(summary: &ListSummary<A>) -> Expr {
        db::col(format!("{}.{}", table_alias::<M>(), summary.column))
    }

    async fn calculate(&self, rows: Builder, which: &[usize]) -> laravel::Result<Vec<Value>> {
        let outer = Self::outer(rows);
        let (selections, separate) = self.selects(which, false);
        let row = if selections.is_empty() {
            Selected::default()
        } else {
            outer
                .clone()
                .untyped()
                .select(selections)
                .first::<Selected>()
                .await?
                .unwrap_or_default()
        };
        let mut values = self.states(&row, which);
        for &index in &separate {
            let position = which
                .iter()
                .position(|item| *item == index)
                .expect("requested");
            let summary = &self.summaries[index];
            values[position] = if summary.summarizer.has_using() {
                summary
                    .summarizer
                    .calculate(self.access, outer.clone(), Self::column(summary))
                    .await?
            } else {
                let mut narrowed = outer.clone();
                summary.summarizer.narrow(self.access, &mut narrowed)?;
                let (selections, _) = self.selects(&[index], true);
                let row = narrowed
                    .untyped()
                    .select(selections)
                    .first::<Selected>()
                    .await?
                    .unwrap_or_default();
                self.state(index, &row, 0)
            };
        }
        Ok(values)
    }

    /// The built-in aggregates of `which`, together, and the summaries that run separately.
    fn selects(&self, which: &[usize], separately: bool) -> (Vec<Selection>, Vec<usize>) {
        let mut selections = Vec::new();
        let mut separate = Vec::new();
        for (position, &index) in which.iter().enumerate() {
            let summary = &self.summaries[index];
            if !separately && summary.summarizer.is_separate() {
                separate.push(index);
                continue;
            }
            let position = if separately { 0 } else { position };
            let column = Self::column(summary);
            let alias = |name: &str| format!("filament_{position}_{name}");
            match &summary.summarizer.kind {
                Kind::Custom => {}
                Kind::Count => {
                    selections.push(Expr::from(db::raw!("count(*)")).alias(alias("count")));
                }
                Kind::Sum => selections.push(column.sum().alias(alias("sum"))),
                Kind::Average => selections.push(column.avg().alias(alias("average"))),
                Kind::Range(range) => {
                    // Including `null` makes it the lowest value, as it sorts first.
                    let minimum = if range.excludes_null(self.access) {
                        column.clone().min()
                    } else {
                        db::raw!(
                            "case when count(*) > count({column}) then null else min({column}) end"
                        )
                        .into()
                    };
                    selections.push(minimum.alias(alias("minimum")));
                    selections.push(column.max().alias(alias("maximum")));
                }
            }
        }
        (selections, separate)
    }

    fn states(&self, row: &Selected, which: &[usize]) -> Vec<Value> {
        which
            .iter()
            .enumerate()
            .map(|(position, &index)| self.state(index, row, position))
            .collect()
    }

    fn state(&self, index: usize, row: &Selected, position: usize) -> Value {
        let summary = &self.summaries[index];
        let get = |name: &str| row.get(&format!("filament_{position}_{name}"), None);
        let typed =
            |name: &str| row.get(&format!("filament_{position}_{name}"), summary.value_type);
        match &summary.summarizer.kind {
            Kind::Custom => Value::Null,
            Kind::Count => number(&get("count")).unwrap_or_else(|| 0.into()),
            // The sum of no values is `null`, not zero.
            Kind::Sum => number(&get("sum")).unwrap_or_default(),
            Kind::Average => number(&get("average"))
                .and_then(|value| value.as_f64())
                .and_then(serde_json::Number::from_f64)
                .map_or(Value::Null, Value::Number),
            Kind::Range(_) => Value::Array(vec![typed("minimum"), typed("maximum")]),
        }
    }
}

#[cfg(feature = "database")]
impl<A> GroupSource<A> {
    /// The key each record is grouped by, the expression that groups by it, and the
    /// expression that selects the key of a group.
    fn expressions(&self, field: Expr, driver: Driver) -> (Expr, Expr, Expr) {
        if let GroupField::Custom(key) = &self.field {
            return (key.clone(), key.clone(), key.clone().min());
        }
        if self.group.date {
            return (field.clone().date(), field.clone().date(), field.date());
        }
        if self.numeric {
            return (field.clone(), field.clone(), field);
        }
        // Blanks share the null key, and keys differing only in case stay apart under a
        // case-insensitive collation.
        let whitespace = WHITESPACE;
        let value: Expr = match driver {
            Driver::Sqlite => db::raw!(
                "case when trim(cast({field} as text), {whitespace}) = '' then null else {field} end"
            )
            .into(),
            Driver::Postgres => db::raw!(
                "case when btrim(cast({field} as text), {whitespace}) = '' then null else {field} end"
            )
            .into(),
            Driver::MySql | Driver::MariaDb => {
                let nonblank = format!("[^{whitespace}]");
                db::raw!(
                    "case when cast({field} as char) not regexp {nonblank} then null else {field} end"
                )
                .into()
            }
        };
        // Every stored value in a group has the same bytes, so any of them is the key.
        match driver {
            Driver::Sqlite => {
                let grouped = db::raw!("{value} collate binary").into();
                (value.clone(), grouped, value)
            }
            Driver::Postgres => {
                let grouped = db::raw!("cast({value} as text) collate \"C\"").into();
                // PostgreSQL has no `min()` for some types, such as `uuid`.
                let key = db::raw!("min(cast({value} as text))").into();
                (value, grouped, key)
            }
            Driver::MySql | Driver::MariaDb => {
                let grouped = db::raw!("cast({value} as binary)").into();
                (value.clone(), grouped, value.min())
            }
        }
    }
}

#[cfg(feature = "database")]
const WHITESPACE: &str = " \t\n\r\u{b}\u{c}\u{85}\u{a0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200a}\u{2028}\u{2029}\u{202f}\u{205f}\u{3000}";

/// The model's table name without its schema, which names the derived table.
#[cfg(feature = "database")]
fn table_alias<M: Model>() -> &'static str {
    M::META.table.rsplit('.').next().unwrap_or(M::META.table)
}

/// A database number as an integer or float, keeping `None` for anything else.
#[cfg(feature = "database")]
fn number(value: &Value) -> Option<Value> {
    match value {
        Value::Number(_) => Some(value.clone()),
        Value::String(text) => {
            let digits = text.strip_prefix('-').unwrap_or(text);
            if !digits.is_empty()
                && digits.len() < 19
                && digits.bytes().all(|byte| byte.is_ascii_digit())
            {
                return text.parse::<i64>().ok().map(Value::from);
            }
            text.parse::<f64>()
                .ok()
                .and_then(serde_json::Number::from_f64)
                .map(Value::Number)
        }
        _ => None,
    }
}

#[cfg(feature = "database")]
pub(crate) fn bind_value(value: &Value) -> Expr {
    match value {
        Value::Number(number) => match (number.as_i64(), number.as_u64()) {
            (Some(integer), _) => db::expr(integer),
            (None, Some(integer)) => db::expr(integer),
            (None, None) => db::expr(number.as_f64().unwrap_or_default()),
        },
        Value::String(text) => db::expr(text.clone()),
        Value::Bool(flag) => db::expr(*flag),
        Value::Null => db::expr(None::<i64>),
        other => db::expr(other.to_string()),
    }
}

/// A record key that `min()` and comparisons with a decoded group record accept.
/// PostgreSQL has no `min()` for some key types, such as `uuid`.
#[cfg(feature = "database")]
fn comparable_key(key: Expr, driver: Driver) -> Expr {
    match driver {
        Driver::Postgres => db::raw!("cast({key} as text)").into(),
        _ => key,
    }
}

/// Matches the representative records of summarized groups.
#[cfg(feature = "database")]
fn group_records<M: Model>(driver: Driver, records: &[Value]) -> Condition {
    comparable_key(M::META.key.expr(), driver)
        .is_in(records.iter().map(bind_value).collect::<Vec<_>>())
}

/// A row of summary values, decoded as the database returns them. Group keys and the ends
/// of ranges are also decoded as each type a model field may have, for a value whose field's
/// type is known.
#[cfg(feature = "database")]
#[derive(Default)]
struct Selected(BTreeMap<String, (Value, Vec<(TypeId, Value)>)>);

#[cfg(feature = "database")]
impl Selected {
    /// The value of a column, decoded as the field with `value_type` decodes it, such as a
    /// whole-number decimal with its places or a date and time with its time.
    fn get(&self, name: &str, value_type: Option<TypeId>) -> Value {
        let Some((value, typed)) = self.0.get(name) else {
            return Value::Null;
        };
        value_type
            .and_then(|value_type| typed.iter().find(|(other, _)| *other == value_type))
            .map_or_else(|| value.clone(), |(_, value)| value.clone())
    }
}

#[cfg(feature = "database")]
impl FromRow for Selected {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        let mut values = BTreeMap::new();
        for (index, name) in row.column_names().into_iter().enumerate() {
            let value = decode(row, index);
            let mut typed = Vec::new();
            if name == "filament_group_key"
                || name.ends_with("_minimum")
                || name.ends_with("_maximum")
            {
                typed_as::<Decimal>(row, index, &value, &mut typed);
                typed_as::<Date>(row, index, &value, &mut typed);
                typed_as::<DateTime>(row, index, &value, &mut typed);
                typed_as::<Timestamp>(row, index, &value, &mut typed);
                typed_as::<Time>(row, index, &value, &mut typed);
            }
            values.insert(name.to_owned(), (value, typed));
        }
        Ok(Self(values))
    }
}

/// The type a field of `value_type` decodes a summary value as, without `Option`, for the
/// types the database may return in more than one form.
#[cfg(feature = "database")]
fn summary_type(value_type: Option<TypeId>) -> Option<TypeId> {
    let value_type = value_type?;
    [
        (TypeId::of::<Decimal>(), TypeId::of::<Option<Decimal>>()),
        (TypeId::of::<Date>(), TypeId::of::<Option<Date>>()),
        (TypeId::of::<DateTime>(), TypeId::of::<Option<DateTime>>()),
        (TypeId::of::<Timestamp>(), TypeId::of::<Option<Timestamp>>()),
        (TypeId::of::<Time>(), TypeId::of::<Option<Time>>()),
    ]
    .into_iter()
    .find(|(direct, optional)| *direct == value_type || *optional == value_type)
    .map(|(direct, _)| direct)
}

/// Adds a column decoded as `T`, as a model serializes it.
#[cfg(feature = "database")]
fn typed_as<T: Decode + Serialize + DeserializeOwned + 'static>(
    row: &Row,
    index: usize,
    value: &Value,
    typed: &mut Vec<(TypeId, Value)>,
) {
    // PostgreSQL returns some group keys as text.
    let Some(decoded) = row
        .try_get::<Option<T>>(index)
        .ok()
        .or_else(|| serde_json::from_value(value.clone()).ok())
    else {
        return;
    };
    if let Ok(decoded) = serde_json::to_value(decoded) {
        typed.push((TypeId::of::<T>(), decoded));
    }
}

#[cfg(feature = "database")]
fn decode(row: &Row, index: usize) -> Value {
    if let Ok(value) = row.try_get::<Option<i64>>(index) {
        return value.map_or(Value::Null, Value::from);
    }
    if let Ok(value) = row.try_get::<Option<f64>>(index) {
        return value
            .and_then(serde_json::Number::from_f64)
            .map_or(Value::Null, Value::Number);
    }
    if let Ok(Some(value)) = row.try_get::<Option<String>>(index) {
        return Value::String(value);
    }
    if let Ok(Some(value)) = row.try_get::<Option<Decimal>>(index) {
        return Value::String(value.to_string());
    }
    if let Ok(Some(value)) = row.try_get::<Option<bool>>(index) {
        return Value::Bool(value);
    }
    let temporal = row
        .try_get::<Option<Date>>(index)
        .map(|value| serde_json::to_value(value).ok())
        .or_else(|_| {
            row.try_get::<Option<DateTime>>(index)
                .map(|value| serde_json::to_value(value).ok())
        })
        .or_else(|_| {
            row.try_get::<Option<Timestamp>>(index)
                .map(|value| serde_json::to_value(value).ok())
        })
        .or_else(|_| {
            row.try_get::<Option<Time>>(index)
                .map(|value| serde_json::to_value(value).ok())
        });
    temporal.ok().flatten().unwrap_or_default()
}

#[cfg(feature = "database")]
fn unknown_summary(scope: &str) -> laravel::Error {
    invalid_selection(format!("summaries.{scope}"))
}

/// The summaries an API read requests for each scope: `all`, `page` and `groups`.
#[cfg(feature = "database")]
pub(crate) type RequestedSummaries = Vec<(&'static str, Vec<String>)>;

/// A page an API read returns, with the raw summaries it requested.
#[cfg(feature = "database")]
pub(crate) type SummarizedPage<K> = (RecordPage<K>, Option<Value>);

/// An API list read with the summaries it requests, for models and data sources alike.
#[cfg(feature = "database")]
pub(crate) trait ReadWithSummaries<'a, K> {
    /// Reads a page with the raw summaries an API read requests. Each requested summary must
    /// be one the list offers for that scope.
    fn read_with_summaries(self, requested: RequestedSummaries)
    -> BoxFuture<'a, SummarizedPage<K>>;
}

#[cfg(feature = "database")]
impl<'a, M: Model + Serialize, A: Sync> ReadWithSummaries<'a, M::Key> for Paginate<'a, M, A> {
    fn read_with_summaries(
        self,
        requested: RequestedSummaries,
    ) -> BoxFuture<'a, SummarizedPage<M::Key>> {
        Box::pin(async move { self.summarize_api_page(&requested).await })
    }
}

#[cfg(feature = "database")]
impl<'a> ReadWithSummaries<'a, String>
    for Paginate<'a, crate::resources::Record<String>, crate::Context>
{
    fn read_with_summaries(
        self,
        requested: RequestedSummaries,
    ) -> BoxFuture<'a, SummarizedPage<String>> {
        Box::pin(async move {
            // A data source has no summaries, so any requested scope is unknown.
            if let Some((scope, _)) = requested.first() {
                return Err(unknown_summary(scope));
            }
            Ok((self.await?, None))
        })
    }
}

#[cfg(feature = "database")]
impl<M: Model + Serialize, A: Sync> Paginate<'_, M, A> {
    async fn summarize_api_page(
        self,
        requested: &RequestedSummaries,
    ) -> laravel::Result<SummarizedPage<M::Key>> {
        if requested.is_empty() {
            return Ok((self.read(None).await?.0, None));
        }
        let prepared = self.prepare_page(None).await?;
        let ids = requested
            .iter()
            .flat_map(|(_, ids)| ids.iter().cloned())
            .collect();
        let summaries = self.list_summaries(&prepared, None, Some(&ids)).await?;
        let (has_page, has_all) = self.summary_scopes(prepared.mode)?;
        let mut chosen = Vec::new();
        for (scope, ids) in requested {
            let allowed = match *scope {
                "all" => has_all,
                "page" => has_page,
                _ => summaries
                    .as_ref()
                    .is_some_and(ListSummaries::can_summarize_groups),
            };
            let which = summaries.as_ref().map_or_else(Vec::new, |summaries| {
                ids.iter()
                    .filter_map(|id| {
                        summaries
                            .summaries
                            .iter()
                            .position(|summary| summary.id == *id)
                    })
                    .collect::<Vec<_>>()
            });
            if !allowed || which.len() != ids.len() {
                return Err(unknown_summary(scope));
            }
            chosen.push((*scope, which));
        }
        let summaries = summaries.expect("offered summaries");

        let (page, query, _) = self.read_prepared(prepared, None, false, None).await?;
        let mut result = Map::new();
        for (scope, which) in chosen {
            let keyed = |values: Vec<Value>| -> Value {
                which
                    .iter()
                    .zip(values)
                    .map(|(&index, value)| (summaries.summaries[index].id.clone(), value))
                    .collect::<Map<_, _>>()
                    .into()
            };
            let value = match scope {
                "all" => keyed(summaries.all(&which).await?),
                "page" => keyed(summaries.page(&which, query.summary_page(&page)).await?),
                _ => {
                    let id = summaries.group().map_or("", Group::identifier);
                    let window = GroupWindow::Page(Box::new(query.summary_page(&page)));
                    let (mut calculated, _) = summaries.groups(&which, window).await?;
                    let mut groups = Vec::new();
                    // The groups on the page, in the order they appear.
                    for record in &page.records {
                        let Some(key) = record.group.as_ref().map(|group| &group.key) else {
                            continue;
                        };
                        if let Some(index) = calculated.iter().position(|group| group.key == *key) {
                            let group = calculated.swap_remove(index);
                            groups.push(json!({
                                "id": id, "key": group.key, "values": keyed(group.values),
                            }));
                        }
                    }
                    Value::Array(groups)
                }
            };
            result.insert(scope.to_owned(), value);
        }
        Ok((page, Some(Value::Object(result))))
    }
}

/// Summary IDs for [`Resource::summarize()`](crate::resources::Resource::summarize): one ID
/// for its value, or an array or `Vec` of IDs for their values keyed by ID.
#[cfg(feature = "database")]
pub trait IntoSummaryIds {
    /// What the summaries resolve to.
    type Output;

    #[doc(hidden)]
    fn into_summary_ids(self) -> Vec<String>;

    #[doc(hidden)]
    fn output(values: Map<String, Value>) -> Self::Output;
}

#[cfg(feature = "database")]
impl IntoSummaryIds for &str {
    type Output = Value;

    fn into_summary_ids(self) -> Vec<String> {
        vec![self.to_owned()]
    }

    fn output(values: Map<String, Value>) -> Value {
        values.into_values().next().unwrap_or_default()
    }
}

#[cfg(feature = "database")]
impl<const N: usize> IntoSummaryIds for [&str; N] {
    type Output = Map<String, Value>;

    fn into_summary_ids(self) -> Vec<String> {
        self.into_iter().map(str::to_owned).collect()
    }

    fn output(values: Map<String, Value>) -> Map<String, Value> {
        values
    }
}

#[cfg(feature = "database")]
impl IntoSummaryIds for Vec<String> {
    type Output = Map<String, Value>;

    fn into_summary_ids(self) -> Vec<String> {
        self
    }

    fn output(values: Map<String, Value>) -> Map<String, Value> {
        values
    }
}

/// A pending summary of every record a resource list matches, from
/// [`Resource::summarize()`](crate::resources::Resource::summarize).
#[cfg(feature = "database")]
#[must_use = "the query only runs when awaited"]
pub struct Summarize<'a, M: Model, A, I> {
    read: Paginate<'a, M, A>,
    ids: I,
}

#[cfg(feature = "database")]
impl<'a, M: Model, A, I> Summarize<'a, M, A, I> {
    pub(crate) fn new(read: Paginate<'a, M, A>, ids: I) -> Self {
        Self { read, ids }
    }

    /// Summarizes a named list instead of the default list.
    pub fn list(mut self, name: impl Into<String>) -> Self {
        self.read = self.read.list(name);
        self
    }

    /// Applies a declared filter by name. A model column supplies its Rust field name.
    pub fn filter(
        mut self,
        name: impl Into<AttributeName<String>>,
        value: impl Into<Value>,
    ) -> Self {
        self.read = self.read.filter(name, value);
        self
    }

    /// Searches the list's globally searchable attributes.
    pub fn search(mut self, term: impl Into<String>) -> Self {
        self.read = self.read.search(term);
        self
    }

    /// Searches one individually searchable field.
    pub fn column_search(
        mut self,
        name: impl Into<AttributeName<String>>,
        term: impl Into<String>,
    ) -> Self {
        self.read = self.read.column_search(name, term);
        self
    }
}

#[cfg(feature = "database")]
impl<M: Model, A, I> fmt::Debug for Summarize<'_, M, A, I> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Summarize").finish_non_exhaustive()
    }
}

#[cfg(feature = "database")]
impl<'a, M: Model + Serialize, A: Sync, I: IntoSummaryIds + Send + 'a> IntoFuture
    for Summarize<'a, M, A, I>
{
    type Output = laravel::Result<I::Output>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let mut ids = Vec::new();
            for id in self.ids.into_summary_ids() {
                if !ids.contains(&id) {
                    ids.push(id);
                }
            }
            let requested = ids.iter().cloned().collect();
            let prepared = self.read.prepare_page(None).await?;
            let Some(summaries) = self
                .read
                .list_summaries(&prepared, None, Some(&requested))
                .await?
            else {
                return Err(invalid_selection("summaries"));
            };
            let which: Vec<_> = ids
                .iter()
                .filter_map(|id| {
                    summaries
                        .summaries
                        .iter()
                        .position(|summary| summary.id == *id)
                })
                .collect();
            if which.len() != ids.len() {
                return Err(invalid_selection("summaries"));
            }
            let values = summaries.all(&which).await?;
            Ok(I::output(ids.into_iter().zip(values).collect()))
        })
    }
}
