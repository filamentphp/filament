use std::any::TypeId;

use laravel::OrAbort;
use laravel::db::{self, Builder, Condition, Connection, IntoExpr, col, exists};
use laravel::model::{
    self, AnyRelation, Column, CreateBuilder, Draft, ForeignKey, IntoKeys, JoinRows, Model, Parent,
};
use laravel_database::db::{BuilderInternals, ConditionInternals, Operator, Test};
use laravel_http::db::callbacks;
use serde_json::Value;

use crate::Context;
use crate::panel::tenancy::Verified;
use crate::resources::attribute_value;
use crate::tree::PageTableReader;

// Laravel implements `IntoKeys` for each concrete model key, not for `Model::Key`.
pub(crate) struct PivotKeys<'a, N: Model>(pub(crate) &'a [N::Key]);

impl<N: Model> IntoKeys<N> for PivotKeys<'_, N> {
    fn __push_keys(self, rows: &mut JoinRows<N>) {
        for key in self.0 {
            rows.push(key.clone());
        }
    }
}

// Laravel appends the foreign-key equality after the relationship filter.
pub(crate) fn foreign_key<N: Model>(
    membership: &Builder<N>,
) -> laravel::Result<(&str, &db::Value<'static>)> {
    membership
        .filters()
        .last()
        .and_then(ConditionInternals::column_test)
        .and_then(|test| {
            if let Test::Compare(Operator::Eq, value) = test.test
                && test.qualifiers.join(".") == N::META.table
                && test.column != N::META.key.name()
                && N::META
                    .columns
                    .iter()
                    .any(|field| field.name == test.column)
            {
                return Some((test.column, value));
            }
            None
        })
        .ok_or_else(|| {
            laravel::Error::msg("expected a has_many relationship with a non-null owner key")
        })
}

pub(crate) fn connection<M: Model>(record: &M) -> laravel::Result<Connection> {
    record
        .__connection()
        .name()
        .or(M::META.connection)
        .map_or_else(db::default_connection, db::connection)
}

pub(crate) async fn after_commit<F, Fut>(
    connection: &Connection,
    callback: F,
) -> laravel::Result<()>
where
    F: FnOnce() -> Fut + Send + 'static,
    Fut: Future<Output = laravel::Result<()>> + Send + 'static,
{
    if callbacks::current().is_none() {
        return callback().await;
    }

    // `db::after_commit()` follows the innermost transaction, even on another connection.
    // A savepoint joins the same transaction as the model's write.
    connection
        .transaction(async move |transaction| transaction.after_commit(callback).await)
        .await
}

impl Context {
    /// Starts a model query, scoped only when the panel scopes `M` and has verified a tenant.
    ///
    /// # Errors
    /// Fails if the configured ownership relationship is invalid.
    pub fn new_query<M: Model>(&self) -> laravel::Result<Builder<M>> {
        #[expect(
            clippy::disallowed_methods,
            reason = "apply the verified request's ownership to the native builder here"
        )]
        let query = model::__query::<M>();
        self.scope_query(query)
    }

    /// Restricts a relationship query to the verified tenant when the panel scopes `M`.
    ///
    /// # Errors
    /// Fails if the configured ownership relationship is invalid.
    pub fn tenant_scope<M: Model>(
        &self,
    ) -> laravel::Result<impl FnOnce(Builder<M>) -> Builder<M> + use<M>> {
        let ownership = TenantOwnership::<M>::for_model(self)?;
        Ok(move |query| TenantOwnership::scope(query, ownership))
    }

    /// Queries every record the page's table lists, on every page, with its active tab,
    /// filters, searches, and resource access and tenant restrictions. The query isn't sorted.
    ///
    /// Only components outside forms and modals can read it, in content callbacks such as a
    /// stat's value, description or chart, not schema or visibility callbacks.
    ///
    /// # Errors
    /// Fails if the page has no table or several, if the table doesn't list `M` models, or if
    /// the component can't read it. Returns a `404` while the table is hidden or for an unknown
    /// tab, and a `422` for invalid filters or searches.
    pub async fn page_table_query<M: Model>(&self) -> laravel::Result<Builder<M>> {
        self.read_page_table(None).await
    }

    /// Like [`Context::page_table_query()`], for the table with the key `table` on a page with
    /// several tables.
    ///
    /// # Errors
    /// Fails as [`Context::page_table_query()`] does, or if the page has no table with the key.
    pub async fn page_table_query_for<M: Model>(&self, table: &str) -> laravel::Result<Builder<M>> {
        self.read_page_table(Some(table)).await
    }

    async fn read_page_table<M: Model>(&self, key: Option<&str>) -> laravel::Result<Builder<M>> {
        let (tables, reader) = match &self.page_table_reader {
            PageTableReader::Refused => {
                return Err(laravel::Error::msg(
                    "Only components outside forms and modals can read the page table.",
                ));
            }
            PageTableReader::None => (&[][..], None),
            PageTableReader::Page(tables, index) => (&tables.0[..], Some(*index)),
        };
        // Schema and visibility callbacks can run before the page's tables are discovered.
        if !self.can_read_page_table {
            return Err(laravel::Error::msg(
                "Read the page table in a component's settings, such as a stat's value, description or chart, not in schema or visibility callbacks.",
            ));
        }
        if self
            .rendered_key
            .as_deref()
            .is_none_or(|key| key.trim().is_empty())
        {
            return Err(laravel::Error::msg(
                "A component that reads the page table needs a key.",
            ));
        }
        let mut matching = tables
            .iter()
            .filter(|table| key.is_none_or(|key| table.key == key));
        let (Some(table), None) = (matching.next(), matching.next()) else {
            return Err(laravel::Error::msg(match key {
                None if tables.is_empty() => "The page has no table to read.".to_owned(),
                None => {
                    "The page has several tables. Pass the key of the table to read.".to_owned()
                }
                Some(key) => format!("The page has no table with the key [{key}]."),
            }));
        };
        // Each refresh of the reader would render the table again with its initial state.
        if reader.is_some_and(|index| table.containers.contains(&index)) {
            return Err(laravel::Error::msg(
                "The page table can't be read by the table or a component that contains it.",
            ));
        }
        if table.hidden {
            return Err(laravel::abort(404));
        }
        let input = self.read_page_state(&format!("pageTables.{}", table.key));
        let query = table
            .table
            .page_query(&table.context, input, (TypeId::of::<M>(), M::META.name))
            .await?;
        Ok(*query
            .downcast::<Builder<M>>()
            .expect("`page_query()` checks the table's model"))
    }

    pub(crate) fn scope_query<M: Model>(&self, query: Builder<M>) -> laravel::Result<Builder<M>> {
        let scope = self.tenant_scope()?;
        Ok(scope(query))
    }
}

/// Sets the foreign key in a model's `creating` hook to the verified tenant's owner key.
/// Leaves the draft unchanged outside tenant requests and for models the panel doesn't scope.
///
/// # Errors
/// Fails if the tenant type or foreign key doesn't match the panel's ownership relationship.
pub fn associate_with_tenant<M, T, F, K>(
    draft: &mut Draft<M>,
    foreign_key: Column<M, F>,
    owner_key: Column<T, K>,
) -> laravel::Result<()>
where
    M: Model,
    T: Model,
    F: ForeignKey<K> + IntoExpr + Clone + Send + Sync + 'static,
    K: Clone,
{
    let Some(verified) = Verified::current() else {
        return Ok(());
    };
    let Some(scope) = verified.scope::<M>() else {
        return Ok(());
    };
    let tenant = verified.model.downcast_ref::<T>().or_abort(403)?;
    let ownership = scope.ownership(&verified, None)?;
    if ownership.associate.is_none() || ownership.column != foreign_key.name() {
        return Err(laravel::Error::msg(format!(
            "[{}] is not the tenant foreign key for [{}]",
            foreign_key.name(),
            M::META.name
        )));
    }
    draft.set(foreign_key, F::__from_key(owner_key.get(tenant).clone()));
    Ok(())
}

pub(crate) struct TenantScope<M: Model> {
    pub(crate) relationship: Option<String>,
    ownership: fn(&Verified, &str) -> laravel::Result<TenantOwnership<M>>,
    pub(crate) list_column: fn(&str) -> laravel::Result<&'static str>,
    pub(crate) list_owner: fn(&Verified) -> laravel::Result<Value>,
}

impl<M: Model> TenantScope<M> {
    pub(crate) fn new<T: Model>(relationship: Option<String>) -> Self {
        Self {
            relationship,
            ownership: |verified, name| {
                let tenant = verified.model.downcast_ref::<T>().or_abort(403)?;
                TenantOwnership::resolve(tenant, name)
            },
            list_column: TenantOwnership::<M>::list_column::<T>,
            list_owner: |verified| {
                let tenant = verified.model.downcast_ref::<T>().or_abort(403)?;
                let key = T::META
                    .columns
                    .iter()
                    .find(|field| field.name == T::META.key.name())
                    .or_abort(403)?;
                attribute_value((key.value)(tenant))
            },
        }
    }

    pub(crate) fn ownership(
        &self,
        verified: &Verified,
        relationship: Option<&str>,
    ) -> laravel::Result<TenantOwnership<M>> {
        let name = relationship
            .or(self.relationship.as_deref())
            .unwrap_or_else(|| verified.relationship());
        (self.ownership)(verified, name)
    }
}

type Associate<M> = Box<dyn FnOnce(CreateBuilder<M>) -> CreateBuilder<M> + Send + Sync>;

pub(crate) struct TenantOwnership<M: Model> {
    condition: Condition,
    pub(crate) column: &'static str,
    associate: Option<Associate<M>>,
}

impl<M: Model> TenantOwnership<M> {
    pub(crate) fn scope(query: Builder<M>, ownership: Option<Self>) -> Builder<M> {
        match ownership {
            Some(ownership) => query.filter(ownership.condition),
            None => query,
        }
    }

    pub(crate) fn for_model(context: &Context) -> laravel::Result<Option<Self>> {
        // Account pages remain outside tenancy, even when their model is registered.
        let Some(verified) = context.request().extension::<Verified>() else {
            return Ok(None);
        };
        verified
            .scope::<M>()
            .map(|scope| scope.ownership(verified, None))
            .transpose()
    }

    pub(crate) fn resolve<T: Model>(tenant: &T, name: &str) -> laravel::Result<Self> {
        let key = T::META.key.expr().eq(T::META.key.get(tenant).clone());
        if TypeId::of::<M>() == TypeId::of::<T>() {
            return Ok(Self {
                condition: key,
                column: M::META.key.name(),
                associate: None,
            });
        }
        let (column, relation) = Self::relationship::<T>(name)?;
        let set = relation.parent_setter().expect("belongs_to relationship");
        let tenant = tenant.clone();
        #[expect(
            clippy::disallowed_methods,
            reason = "match the specified tenant's own primary key, independent of the request"
        )]
        let target = model::__query::<T>().filter(key);
        Ok(Self {
            condition: relation.exists(target),
            column,
            associate: Some(Box::new(move |create| set(create, Parent::Model(tenant)))),
        })
    }

    fn relationship<T: Model>(
        name: &str,
    ) -> laravel::Result<(&'static str, &'static dyn AnyRelation<M, T>)> {
        let invalid = || {
            laravel::Error::msg(format!(
                "[{name}] must be a belongs_to relationship from [{}] to [{}]",
                M::META.name,
                T::META.name
            ))
        };
        let field = M::META
            .columns
            .iter()
            .find(|column| column.relations.contains(&name))
            .ok_or_else(invalid)?;
        // `__inverse` returns the first relationship when several share a foreign key.
        let relation = M::__inverse(TypeId::of::<T>(), field.name)
            .and_then(|relation| relation.downcast_ref::<&dyn AnyRelation<M, T>>())
            .filter(|relation| {
                relation.name().rsplit("::").next() == Some(name)
                    && relation.parent_setter().is_some()
            })
            .ok_or_else(invalid)?;
        Ok((field.name, *relation))
    }

    #[expect(
        clippy::disallowed_methods,
        reason = "compile the ownership predicate without reading any records"
    )]
    fn list_column<T: Model>(name: &str) -> laravel::Result<&'static str> {
        if TypeId::of::<M>() == TypeId::of::<T>() {
            return Ok(M::META.key.name());
        }
        let (column, relation) = Self::relationship::<T>(name)?;
        // `AnyRelation` doesn't expose the owner key. Require the same predicate as
        // a direct join to the primary key rather than guessing from the foreign key.
        let query = model::__query::<M>();
        let tenant = model::__query::<T>();
        let actual = query
            .clone()
            .filter(relation.exists(tenant.clone()))
            .to_sql()?;
        let foreign = col(format!("{}.{}", M::META.table, column));
        let primary = col(format!("{}.{}", T::META.table, T::META.key.name()));
        let expected = query
            .filter(exists(tenant.filter(primary.eq(foreign))))
            .to_sql()?;
        if actual.text() != expected.text() {
            return Err(laravel::Error::msg(
                "automatic list updates require a direct tenant relationship to its primary key; use an explicit subject key instead",
            ));
        }
        Ok(column)
    }

    pub(crate) fn associate(
        &mut self,
        create: CreateBuilder<M>,
    ) -> laravel::Result<CreateBuilder<M>> {
        Ok(self.associate.take().or_abort(404)?(create))
    }

    pub(crate) fn new_query(&self) -> Builder<M> {
        #[expect(
            clippy::disallowed_methods,
            reason = "this query uses the ownership already resolved for a specific tenant"
        )]
        let query = model::__query::<M>();
        query.filter(self.condition.clone())
    }

    pub(crate) async fn check(&self, record: &M, lock: bool) -> laravel::Result<()> {
        let mut query = self.new_query();
        if lock {
            query = query.lock_for_update();
        }
        query
            .find(M::META.key.get(record).clone())
            .await?
            .or_abort(404)?;
        Ok(())
    }
}
