use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::db::{self, Builder, Driver, Expr};
use laravel::model::Model;
use laravel_database::db::BuilderInternals;
use serde::Serialize;
use serde_json::Value;

use super::{
    Grouping, ListLayers, ListSource, OrderMode, Paginate, ResolvedList, SelectedField, Sort,
    invalid_selection, project,
};
use crate::resources::Record;
use crate::resources::attribute::Scalar;
use crate::resources::display::{Load, RelatedRows, Relationships};
use crate::tables::{Column, Group, PaginationMode};
use crate::{Attribute, Context};

pub(in crate::resources) enum GroupInput<M: Model> {
    Field(SelectedField<M>),
    Related(Expr, Box<Load<M>>),
}

impl<M: Model + Serialize> GroupInput<M> {
    pub(super) fn order<A>(
        &self,
        access: &A,
        grouping: &Grouping<A>,
        query: &mut Builder<M>,
    ) -> laravel::Result<()> {
        let group = grouping.active().expect("selected grouping");
        if let Some(Sort::Query(order)) = group.order.as_deref() {
            return order(access, query, grouping.direction, OrderMode::Group);
        }
        let field = match self {
            Self::Field(field) => db::col(format!("{}.{}", M::META.table, field.column.name)),
            Self::Related(expression, _) => expression.clone(),
        };
        let direction = grouping.direction;
        if group.date {
            *query = query.clone().order_by(field.date().order(direction));
            return Ok(());
        }
        if let Self::Field(selected) = self
            && let Some((Scalar::Boolean | Scalar::Integer | Scalar::Float | Scalar::Decimal, _)) =
                selected.value_type.and_then(Scalar::classify)
        {
            *query = query.clone().order_by(field.order(direction));
            return Ok(());
        }

        // A named field or relationship has no Rust type information. Keep its native
        // order (especially for numbers), but give blank keys the same order as null
        // and break collation ties before the user's secondary sort can split a group.
        let whitespace = " \t\n\r\u{b}\u{c}\u{85}\u{a0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200a}\u{2028}\u{2029}\u{202f}\u{205f}\u{3000}";
        let driver = query.driver()?;
        let normalized = match driver {
            Driver::Sqlite => db::raw!(
                "case when trim(cast({field} as text), {whitespace}) = '' then null else {field} end collate binary"
            ),
            Driver::Postgres => db::raw!(
                "case when btrim(cast({field} as text), {whitespace}) = '' then null else {field} end"
            ),
            Driver::MySql | Driver::MariaDb => {
                let nonblank = format!("[^{whitespace}]");
                db::raw!(
                    "case when cast({field} as char) not regexp {nonblank} then null else {field} end"
                )
            }
        };
        *query = query
            .clone()
            .order_by(db::expr(&normalized).order(direction));
        let exact = match driver {
            Driver::Sqlite => return Ok(()),
            Driver::Postgres => db::raw!("cast({normalized} as text) collate \"C\""),
            Driver::MySql | Driver::MariaDb => db::raw!("cast({normalized} as binary)"),
        };
        *query = query.clone().order_by(db::expr(exact).order(direction));
        Ok(())
    }

    pub(super) async fn values<A>(
        &self,
        read: &Paginate<'_, M, A>,
        grouping: &Grouping<A>,
        models: &[M],
        records: &[Record<M::Key>],
        grouped: Option<Vec<Value>>,
    ) -> laravel::Result<Vec<Value>> {
        let name = grouping.active().expect("selected grouping").field().name;
        if let Self::Related(_, load) = self {
            let values = if let Some(values) = grouped {
                values
            } else {
                let current;
                let context = if let Some(context) = read.context {
                    context
                } else {
                    current = Context::current();
                    &current
                };
                load(context, models, None, RelatedRows::All).await?.values
            };
            let (_, field) = name.split_once('.').expect("related grouping");
            return values
                .into_iter()
                .map(|row| match row {
                    Value::Null => Ok(Value::Null),
                    row => row
                        .get(field)
                        .cloned()
                        .ok_or_else(|| invalid_selection("grouping")),
                })
                .collect();
        }
        models
            .iter()
            .zip(records)
            .map(|(model, record)| {
                if let Some(value) = record.attributes.get(name) {
                    return Ok(value.clone());
                }
                let Self::Field(field) = self else {
                    return Err(invalid_selection("grouping"));
                };
                project(model, std::slice::from_ref(field))?
                    .attributes
                    .remove(name)
                    .ok_or_else(|| invalid_selection("grouping"))
            })
            .collect()
    }

    pub(super) async fn describe<A: Sync>(
        &self,
        read: &Paginate<'_, M, A>,
        list: &ResolvedList<A>,
        models: &[M],
        records: &mut [Record<M::Key>],
        grouped: Option<Vec<Value>>,
    ) -> laravel::Result<()> {
        let grouping = &list.grouping;
        let name = grouping.active().expect("selected grouping").field().name;
        let column_case = read
            .sort_columns()
            .iter()
            .find(|column| column.cell.name.name == name)
            .and_then(|column| column.cell.attribute_case.as_ref())
            .filter(|column| {
                grouping
                    .case
                    .as_ref()
                    .is_none_or(|case| !Arc::ptr_eq(case, column))
            });
        let values = self
            .values(read, grouping, models, records, grouped)
            .await?;
        for ((model, record), value) in models.iter().zip(records).zip(values) {
            // Never pass a column's private requirements to a group callback, or expose an
            // undisplayed group value to record URLs, cells or sparse fieldsets.
            let mut input = Record::new(
                record.key.to_string(),
                record
                    .attributes
                    .iter()
                    .filter(|(key, _)| {
                        list.fields
                            .as_ref()
                            .is_none_or(|fields| fields.contains(key.as_str()))
                    })
                    .map(|(key, value)| (key.clone(), value.clone())),
            );
            input.attributes.insert(name.to_owned(), value);
            let mut shared = None;
            for case in grouping.case.iter().chain(column_case) {
                if !case.view_access_for(model, &mut shared).await?.allowed() {
                    input.attributes.remove(name);
                    break;
                }
            }
            record.group = grouping.describe(read.access, &input)?;
        }
        Ok(())
    }
}

impl<M: Model + Serialize, A: Sync> Paginate<'_, M, A> {
    #[expect(
        clippy::too_many_lines,
        reason = "the grouping is resolved, validated and paginated in order"
    )]
    pub(in crate::resources) async fn resolve_grouping(
        &self,
        layers: &ListLayers<'_, A>,
        list: &mut ResolvedList<A>,
        context: &Context,
        mode: PaginationMode,
    ) -> laravel::Result<Option<GroupInput<M>>> {
        if self.data.as_ref().is_some_and(|data| data.options) {
            return Ok(None);
        }
        let requested = self
            .grouping
            .as_ref()
            .map(|id| id.resolve::<M>())
            .transpose()
            .map_err(|_| invalid_selection("grouping"))?;
        let mut grouping = layers.grouping(self.access, mode, requested)?;
        if grouping.groups.is_empty() {
            grouping.select(requested, self.grouping_direction)?;
            return Ok(None);
        }
        let resource = match self.source {
            ListSource::Resource(resource) => Some(resource),
            ListSource::Query { resource, .. } => resource,
        };
        let fields = grouping.groups.iter().map(Group::field).collect::<Vec<_>>();
        let declared = resource.and_then(|resource| resource.attributes.as_ref());
        let readable = declared
            .map(|attributes| attributes.names::<M>(self.access, Some(&fields)))
            .transpose()?;
        let mut relationships = None;
        let mut cases = BTreeMap::new();
        let only = self.reads.and_then(|reads| reads.only.as_deref());
        for group in std::mem::take(&mut grouping.groups) {
            group.id.resolve::<M>()?;
            let field = group.field();
            let name = field.resolve::<M>()?;
            if !layers.selects(name)
                || only.is_some_and(|fields| !fields.iter().any(|item| item.name == name))
                || list.hidden_columns.contains(name)
            {
                continue;
            }
            let column = self
                .sort_columns()
                .iter()
                .find(|column| column.cell.name.name == name);
            let mut case = None;
            let column_case = column.and_then(|column| column.cell.attribute_case.as_ref());
            if let Some(readable) = &readable {
                if let Some((_, attribute)) = readable
                    .iter()
                    .find(|(attribute, _)| attribute.name == name)
                {
                    case.clone_from(attribute);
                } else if !(self.data.is_some()
                    && name.contains('.')
                    && declared.is_some_and(|attributes| attributes.from_enum))
                {
                    continue;
                }
            }
            if case
                .iter()
                .chain(column_case)
                .any(|case| case.restricts_view())
            {
                grouping.restricted.insert(group.identifier());
            }
            if !Self::can_group_by(column, &mut case).await? {
                continue;
            }
            if name.contains('.') {
                if relationships.is_none() {
                    relationships = Some(self.group_relationships()?);
                }
                if !relationships
                    .as_ref()
                    .is_some_and(|links| links.allows_group(name))
                    || self.data.is_some() && only.is_none()
                {
                    continue;
                }
            } else if SelectedField::<M>::new(field).is_err()
                || self.data.is_some()
                    && !list
                        .fields
                        .as_ref()
                        .is_some_and(|fields| fields.contains(name))
            {
                continue;
            }
            cases.insert(field.name, case);
            grouping.groups.push(group);
        }
        grouping.select(requested, self.grouping_direction)?;
        list.grouping = grouping;
        let Some(group) = list.grouping.active() else {
            return Ok(None);
        };
        let field = group.field();
        list.grouping.case = cases.remove(field.name).flatten();
        Ok(Some(if field.name.contains('.') {
            let (expression, load) = relationships
                .expect("authorized grouping")
                .group_input(context, field.name)?;
            GroupInput::Related(expression, load)
        } else {
            GroupInput::Field(SelectedField::new(field)?)
        }))
    }

    fn group_relationships(&self) -> laravel::Result<Relationships<M>> {
        match self.source {
            ListSource::Resource(resource)
            | ListSource::Query {
                resource: Some(resource),
                ..
            } => Ok(resource.allowed_relationships(self.access)),
            ListSource::Query { table, .. } => table.query_relationships(self.access),
        }
    }

    async fn can_group_by(
        column: Option<&Column<A>>,
        case: &mut Option<Arc<Attribute>>,
    ) -> laravel::Result<bool> {
        if let Some(column) = column {
            if column.cell.aggregate.is_some() || !column.cell.can_view_column().await? {
                return Ok(false);
            }
            if case.is_none() {
                case.clone_from(&column.cell.attribute_case);
            }
        }
        let Some(attribute) = case else {
            return Ok(true);
        };
        Ok(attribute
            .view_authorization_response(None::<&M>)
            .await?
            .allowed())
    }
}
