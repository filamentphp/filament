use laravel::db::{self, Builder};
use laravel::model::Model;

use super::parent_relationship::{Parent, VerifiedParent};
use super::{Action, StaleRecord};
use crate::Context;
use crate::models::TenantOwnership;
use crate::resources::Resource;

/// The verified caller and record source for a single action, independent of page registration.
pub(crate) struct ActionRecords<'a, M: Model, A> {
    pub(crate) resource: Option<&'a Resource<M, A>>,
    pub(crate) access: &'a A,
    pub(crate) context: &'a Context,
}

impl<M: Model, A: 'static> ActionRecords<'_, M, A> {
    pub(super) fn parent(
        &self,
        action: &Action,
        key: Option<&str>,
    ) -> laravel::Result<Option<Parent<M>>> {
        action.resolve_parent(self.resource, self.context, key)
    }

    pub(super) async fn authorize_create(
        &self,
        action: &Action,
        key: Option<&str>,
    ) -> laravel::Result<()> {
        if let Some(resource) = self.resource {
            resource.authorize_view_any(self.access).await?;
        }
        let bound;
        let context = if let Some(parent) = self.parent(action, key)? {
            let owner = (parent.resolve)(self.access, false).await?.owner;
            bound = self.context.for_action_parent(owner).for_record::<M>(None);
            &bound
        } else {
            self.context
        };
        if let Some(resource) = self.resource {
            resource.authorize_create(self.access).await?;
        }
        if !action.is_authorized(context).await? {
            return Err(laravel::abort(403));
        }
        self.ownership()?;
        Ok(())
    }

    pub(super) fn scoped(&self, key: &M::Key) -> laravel::Result<Builder<M>> {
        match self.resource {
            Some(resource) => resource.scoped(self.access, Some(key)),
            None => self.context.new_query(),
        }
    }

    pub(super) fn ownership(&self) -> laravel::Result<Option<TenantOwnership<M>>> {
        match self.resource {
            Some(resource) => resource.tenant_ownership(),
            None => TenantOwnership::for_model(self.context),
        }
    }

    pub(super) async fn with_record<R>(
        &self,
        key: M::Key,
        action: &Action,
        parent: Option<Parent<M>>,
        identifier: Option<&str>,
        run: impl AsyncFnOnce(M, Option<VerifiedParent>) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        if let Some(resource) = self.resource {
            return resource
                .with_bound_record(self.access, key, action, parent, identifier, run)
                .await;
        }
        if action.requires_read_identifier || identifier.is_some() {
            return Err(laravel::Error::new(409, StaleRecord));
        }
        let query = action.scoped(self.context, None, self.access, &key).await?;
        Self::transaction(query, key, false, true, async |record| {
            let owner = if let Some(parent) = parent {
                let membership = (parent.resolve)(self.access, true).await?;
                membership.check(&record).await?;
                Some(VerifiedParent(membership.owner))
            } else {
                None
            };
            run(record, owner).await
        })
        .await
    }
}

impl<M: Model, A> ActionRecords<'_, M, A> {
    pub(crate) async fn transaction<R>(
        query: Builder<M>,
        key: M::Key,
        bulk: bool,
        lock: bool,
        run: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        // Laravel exposes the effective connection on hydrated models, not builders.
        // Use this lookup only to locate the writer. Run on a fresh read inside the transaction.
        let source = query
            .clone()
            .use_write_connection()
            .find_or_fail(key.clone())
            .await?;
        let name = source.__connection().name().ok_or_else(|| {
            laravel::Error::msg("the scoped action record has no database connection")
        })?;
        let connection = db::connection(name)?;
        if bulk && connection.in_transaction() {
            return Err(laravel::Error::msg(
                "bulk actions require independent transactions",
            ));
        }
        // Laravel reserves the SQLite writer with BEGIN IMMEDIATE. Never retry the handler.
        connection
            .transaction(async |_| {
                let query = query.connection(connection.name());
                let query = if bulk || lock {
                    query.lock_for_update()
                } else {
                    query
                };
                run(query.find_or_fail(key).await?).await
            })
            .await
    }
}
