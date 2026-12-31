use std::any::Any;
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::sync::Arc;

use laravel::db::{self, Builder, Condition, Expr, FromRow, IntoExpr, Row, col};
use laravel::model::{AnyRelation, Model};
use laravel_database::db::BuilderInternals;
use serde_json::{Map, Value};

use super::Table;
use crate::Context;
use crate::actions::ActionHost;
use crate::actions::pivot_attributes::{column_value, declares_pivot_column, links as pivot_links};
use crate::forms::BoxFuture;
use crate::props::Prop;
use crate::resources::Rule;

type ReadPivot = dyn for<'a> Fn(&'a (dyn Any + Send + Sync), &'a [u64]) -> BoxFuture<'a, Vec<Map<String, Value>>>
    + Send
    + Sync;

pub(super) struct Relationship {
    membership: Condition,
    links: Option<Builder>,
    pivot: Option<Arc<TablePivot>>,
}

/// The pivot columns a relationship table's owner allows, read from each row's link.
pub(crate) struct TablePivot {
    /// The attribute names of the visible pivot columns.
    pub(crate) names: BTreeSet<&'static str>,
    value: Box<dyn Fn(&str) -> Expr + Send + Sync>,
    read: Box<ReadPivot>,
}

impl TablePivot {
    /// The value of the pivot column `name` for the outer query's row, for sorting and searching.
    pub(crate) fn value(&self, name: &str) -> Expr {
        (self.value)(name)
    }

    /// The pivot values of `models`, a `Vec` of the related model, one map per row.
    pub(crate) async fn read(
        &self,
        models: &(dyn Any + Send + Sync),
        link_keys: &[u64],
    ) -> laravel::Result<Vec<Map<String, Value>>> {
        (self.read)(models, link_keys).await
    }
}

fn pivot<M: Model, N: Model>(
    owner: &M,
    native: &'static dyn AnyRelation<M, N>,
    names: BTreeSet<&'static str>,
    duplicates: bool,
    has_id: bool,
) -> TablePivot {
    let table = native.join_table().expect("a many-to-many relationship");
    let links = pivot_links(native, owner);
    let related = format!("{}.{}", table.table, table.related_column);
    let link = format!("{}.id", table.table);
    let correlated = links.clone();
    let (outer, row_link) = (related.clone(), link.clone());
    let value = move |name: &str| {
        let query = correlated
            .clone()
            .select([col(format!("{}.{name}", table.table))])
            .filter(col(outer.clone()).eq(N::META.key.expr()));
        // A row that stands for one link reads that link. Otherwise the first link shows.
        let query = if duplicates {
            query.filter(col(row_link.clone()).eq(col("filament_links.link_key")))
        } else if has_id {
            query.order_by(col(row_link.clone()).asc())
        } else {
            query
        };
        query.limit(1).into_expr()
    };
    let columns: Vec<_> = names.iter().copied().collect();
    let read: Box<ReadPivot> = Box::new(move |models, link_keys| {
        let models = models.downcast_ref::<Vec<N>>().expect("related models");
        let keys: Vec<N::Key> = models
            .iter()
            .map(|model| N::META.key.get(model).clone())
            .collect();
        let mut selected = vec![
            col(related.clone()).alias("filament_related_key"),
            col(link.clone()).alias("filament_link_key"),
        ];
        if !duplicates && !has_id {
            selected.pop();
        }
        selected.extend(columns.iter().map(|name| {
            col(format!("{}.{name}", table.table)).alias(format!("filament_pivot_{name}"))
        }));
        let query = links.clone().select(selected);
        let query = if duplicates {
            query.filter(col(link.clone()).is_in(link_keys.iter().copied()))
        } else if has_id {
            query
                .filter(col(related.clone()).is_in(keys.clone()))
                .order_by(col(link.clone()).desc())
        } else {
            query.filter(col(related.clone()).is_in(keys.clone()))
        };
        let columns = columns.clone();
        let link_keys = link_keys.to_vec();
        Box::pin(async move {
            let rows = query.get::<PivotRow<N>>().await?;
            let values = |row: &PivotRow<N>| {
                columns
                    .iter()
                    .map(|name| {
                        let value = row.values.get(&format!("filament_pivot_{name}")).cloned();
                        (format!("pivot.{name}"), value.unwrap_or_default())
                    })
                    .collect::<Map<_, _>>()
            };
            if duplicates {
                let by_link: HashMap<_, _> = rows
                    .iter()
                    .filter_map(|row| Some((row.link?, values(row))))
                    .collect();
                return Ok(link_keys
                    .iter()
                    .map(|key| by_link.get(key).cloned().unwrap_or_default())
                    .collect());
            }
            // Later rows replace earlier ones, so the lowest link key wins.
            let by_record: HashMap<_, _> = rows
                .iter()
                .map(|row| (row.related.clone(), values(row)))
                .collect();
            Ok(keys
                .iter()
                .map(|key| by_record.get(key).cloned().unwrap_or_default())
                .collect())
        })
    });
    TablePivot {
        names,
        value: Box::new(value),
        read,
    }
}

struct PivotRow<N: Model> {
    related: N::Key,
    link: Option<u64>,
    values: Map<String, Value>,
}

impl<N: Model> FromRow for PivotRow<N> {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        Ok(Self {
            related: row.try_get("filament_related_key")?,
            link: row
                .try_get::<Option<u64>>("filament_link_key")
                .ok()
                .flatten(),
            values: row
                .column_names()
                .into_iter()
                .filter(|name| name.starts_with("filament_pivot_"))
                .map(|name| (name.to_owned(), column_value(row, name)))
                .collect(),
        })
    }

    fn __read_from(&mut self, _: &Arc<str>) {}
}

impl<A> Table<A> {
    /// Adds a condition to the table without replacing its underlying scope.
    #[must_use]
    pub fn filter(mut self, condition: impl Into<Rule<A, Condition>>) -> Self {
        self.defaults = self.defaults.filter(condition);
        self
    }

    /// Uses each many-to-many link's numeric `id` as its row key, disabling bulk actions and reordering.
    #[must_use]
    pub fn allow_duplicates(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.allow_duplicates = condition.into();
        self
    }

    pub(crate) async fn for_relationship<M: Model, N: Model>(
        mut self,
        context: &Context,
        owner: &M,
        native: &'static dyn AnyRelation<M, N>,
        title: String,
        read_only: bool,
        host: ActionHost,
    ) -> laravel::Result<Self> {
        let connection = N::META
            .connection
            .map_or_else(|| db::manager().default_connection_name(), str::to_owned);
        if owner.__connection().name() != Some(&connection) {
            return Err(laravel::Error::msg(
                "relationship tables require the parent connection",
            ));
        }
        #[expect(
            clippy::disallowed_methods,
            reason = "membership and links only restrict the outer query, already scoped by the related resource or standalone model"
        )]
        let membership = native.query(owner).unordered();
        let key = N::META.key;
        // Decide once, before registering methods and resolving toolbar actions for this request.
        let links = if let Some(join) = native.join_table()
            && self.allow_duplicates.resolve(context).await?
        {
            Some(
                membership
                    .untyped()
                    .select([
                        key.expr().alias("related_key"),
                        db::col(format!("{}.id", join.table)).alias("link_key"),
                    ])
                    .distinct(),
            )
        } else {
            None
        };
        if read_only || links.is_some() {
            self = self.without_reordering();
        }
        // Access to a pivot value depends only on the owner, so it's the same for every row.
        let mut names = BTreeSet::new();
        let owner_context = context.for_action_parent(Arc::new(owner.clone()));
        for column in &mut self.columns {
            let Some(attribute) = column
                .cell
                .attribute_case
                .as_deref()
                .filter(|case| case.pivot)
            else {
                continue;
            };
            let Some(table) = native.join_table() else {
                return Err(laravel::Error::msg(
                    "a pivot column needs a many-to-many relationship",
                ));
            };
            let name = attribute.name();
            if !declares_pivot_column(table, name) {
                return Err(laravel::Error::msg(format!(
                    "declare pivot column [{name}] on the relationship's join row"
                )));
            }
            column.cell.pivot_visible =
                attribute.owner_view_access(&owner_context).await?.allowed();
            if column.cell.pivot_visible {
                names.insert(
                    column
                        .cell
                        .name
                        .name
                        .strip_prefix("pivot.")
                        .expect("pivot column name"),
                );
            }
        }
        let pivot = match native.join_table() {
            Some(table) if !names.is_empty() => {
                // Links have a key to order by only when the join row declares `id`.
                let has_id = links.is_some() || declares_pivot_column(table, "id");
                let duplicates = links.is_some();
                Some(Arc::new(pivot(owner, native, names, duplicates, has_id)))
            }
            _ => None,
        };
        self.relationship = Some(Box::new(Relationship {
            membership: key.expr().is_in(membership.select_column(key)),
            links,
            pivot,
        }));
        self.owner_key = Some(M::META.key.get(owner).to_string());
        // A header action must not inherit the page record, even for a self-relationship.
        self.component = self.component.without_subject();
        self.query.as_mut().expect("relationship query").action_host =
            Box::new(move |_| host.clone());
        self.records = None;
        self.read_only = read_only;
        if read_only {
            for column in &mut self.columns {
                if let Some(edit) = &mut column.cell.editable {
                    edit.disabled = true.into();
                }
            }
        }
        self.plural_model_label.get_or_insert_with(|| title.clone());
        if self.header.heading.is_none() {
            self = self.heading(title);
        }
        Ok(self)
    }

    pub(super) fn relationship_links(&self) -> Option<&Builder> {
        self.relationship.as_ref()?.links.as_ref()
    }

    pub(crate) fn relationship_pivot(&self) -> Option<&Arc<TablePivot>> {
        self.relationship.as_ref()?.pivot.as_ref()
    }

    /// Removes the pivot columns from `requested`, since the table reads them from each row's
    /// link, and returns those the owner allows. A denied one is never read, sorted or searched.
    pub(crate) fn take_pivot_columns<V>(
        &self,
        requested: &mut BTreeMap<&'static str, V>,
    ) -> Vec<&'static str> {
        let pivot = self.relationship_pivot();
        let mut allowed = Vec::new();
        for column in self.columns.iter().filter(|column| column.cell.is_pivot()) {
            let name = column.cell.name.name;
            requested.remove(name);
            if pivot.is_some_and(|pivot| {
                name.strip_prefix("pivot.")
                    .is_some_and(|name| pivot.names.contains(name))
            }) {
                allowed.push(name);
            }
        }
        allowed
    }

    pub(crate) fn relationship_query<M: Model>(
        &self,
        scope: Builder<M>,
    ) -> (Builder<M>, Option<Builder>) {
        let Some(relationship) = &self.relationship else {
            return (scope, None);
        };
        (
            scope.filter(relationship.membership.clone()),
            relationship.links.clone(),
        )
    }
}
