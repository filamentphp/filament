use std::collections::BTreeMap;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::{self, col, expr};
use laravel::model::{CreateBuilder, Model, UpdateBuilder};
use laravel_database::db::BuilderInternals;
use laravel_database::model::{self, Assignments};
use serde_json::Value;

use super::ImportRow;
use super::relationship::Associate;
use crate::actions::Membership;
use crate::models::TenantOwnership;
use crate::persistence::ModelPersistence;
use crate::persistence::model::{ColumnBinding, LinkValues};
use crate::resources::Resource;

/// Saves the row. A nested resource's new row joins the verified parent through its relationship,
/// whatever parent its columns name. The returned membership checks the saved row afterwards.
#[expect(
    clippy::too_many_lines,
    reason = "the row's owners, parent and associations are bound in one save"
)]
pub(super) async fn save<M: Model, A: Authenticatable>(
    row: &ImportRow<M>,
    resource: Option<&Resource<M, A>>,
    user: &A,
    bindings: &BTreeMap<String, Option<ColumnBinding>>,
    associations: BTreeMap<&str, Associate<M>>,
) -> laravel::Result<(M, Option<Membership<M>>)> {
    let mut membership = match resource.and_then(Resource::action_parent) {
        Some(relationship) => {
            let parent = relationship.bind(&row.context, None)?;
            Some((parent.resolve)(user, false).await?)
        }
        None => None,
    };
    let parent_key = membership
        .as_ref()
        .filter(|_| row.record.is_none())
        .and_then(|member| member.foreign.as_ref());
    let is_parent_key = |name: &str| parent_key.is_some_and(|(column, _)| column == name);
    let mut owners = [
        TenantOwnership::<M>::for_model(&row.context)?,
        resource
            .map(Resource::tenant_ownership)
            .transpose()?
            .flatten(),
    ];
    let mut mapping = ModelPersistence::<M>::new();
    let mut changes = BTreeMap::new();
    #[expect(
        clippy::disallowed_methods,
        reason = "the native tenant setters are applied before insertion"
    )]
    let mut create = CreateBuilder::new();
    for (field, associate) in associations {
        let column = M::META
            .columns
            .iter()
            .find(|column| column.field == field)
            .or_abort(422)?;
        if is_parent_key(column.name) {
            continue;
        }
        if column.name == M::META.key.name()
            || owners
                .iter()
                .flatten()
                .any(|owner| owner.column == column.name)
            || row.attributes.contains_key(field)
        {
            return Err(laravel::abort(403));
        }
        create = associate(create);
    }
    for (field, value) in &row.attributes {
        let column = M::META
            .columns
            .iter()
            .find(|column| column.field == field)
            .or_abort(422)?;
        if is_parent_key(column.name) {
            continue;
        }
        if column.name == M::META.key.name() {
            let stored = row.record.as_ref().or_abort(403)?;
            if super::text(value) != M::META.key.get(stored).to_string() {
                return Err(laravel::abort(403));
            }
            continue;
        }
        if owners
            .iter()
            .flatten()
            .any(|owner| owner.column == column.name)
        {
            return Err(laravel::abort(403));
        }
        if let Some(binding) = bindings.get(field).and_then(Option::as_ref) {
            if binding.name() != column.name {
                return Err(laravel::abort(422));
            }
            mapping.bind_attribute(field, binding, value)?;
        } else {
            changes.insert(column.name, value.clone());
        }
    }
    if let Some((name, value)) = parent_key {
        let column = M::META
            .columns
            .iter()
            .find(|column| column.name == name)
            .or_abort(422)?;
        changes.insert(column.name, value.clone());
    }
    let mut create = mapping.fill_attributes(create, &row.attributes)?;
    let saved = if let Some(stored) = &row.record {
        update(row, stored.clone(), create, &changes).await?
    } else {
        for owner in owners.iter_mut().flatten() {
            create = owner.associate(create)?;
        }
        let inserted = if changes.is_empty() {
            create.await?
        } else {
            // Laravel fills named equalities on a native first-or-create. The impossible
            // key predicate forces a create and never treats a duplicate as a match.
            let mut condition = M::META.key.expr().ne(M::META.key.expr());
            for (name, value) in changes {
                condition &= col(name).eq(expression(&value));
            }
            let mut assignments = Assignments::default();
            drop(create.fill(LinkValues(&mut assignments)));
            #[expect(
                clippy::disallowed_methods,
                reason = "the impossible lookup only inserts, with native tenant setters and a scoped re-read"
            )]
            model::__first_or_create::<M>(condition, LinkValues(&mut assignments)).await?
        };
        if let Some(attach) = membership.as_mut().and_then(|member| member.attach.take()) {
            // An imported row has no values for the link to its parent.
            attach(M::META.key.get(&inserted).clone(), serde_json::Map::new()).await?;
        }
        row.query()
            .find(M::META.key.get(&inserted).clone())
            .await?
            .or_abort(403)?
    };
    for owner in owners.into_iter().flatten() {
        owner.check(&saved, true).await?;
    }
    Ok((saved, membership))
}

async fn update<M: Model>(
    row: &ImportRow<M>,
    mut stored: M,
    create: CreateBuilder<M>,
    changes: &BTreeMap<&str, Value>,
) -> laravel::Result<M> {
    let mut assignments = Assignments::default();
    drop(create.fill(LinkValues(&mut assignments)));
    if !changes.is_empty() {
        // Named fields lack a typed setter. Hydrate their replacements through Laravel's decoder.
        let columns = M::META
            .columns
            .iter()
            .map(|field| {
                changes
                    .get(field.name)
                    .map_or_else(|| col(field.name), expression)
                    .alias(field.name)
            })
            .collect::<Vec<_>>();
        let key = M::META.key.get(&stored).clone();
        let decoded = row
            .query()
            .filter(M::META.key.expr().eq(key))
            .untyped()
            .select(columns)
            .lock_for_update()
            .first::<M>()
            .await?
            .or_abort(404)?;
        // Copy only the named columns, so typed values and relationship setters are
        // applied together with the decoded assignments in one model write.
        let except = M::META
            .columns
            .iter()
            .filter(|column| !changes.contains_key(column.name))
            .map(|column| column.name)
            .collect::<Vec<_>>();
        decoded.__replicate(&mut assignments, &except);
    }
    #[expect(
        clippy::disallowed_methods,
        reason = "the record was refreshed and locked through both scopes"
    )]
    let update = UpdateBuilder::new(&mut stored);
    update.fill(LinkValues(&mut assignments)).await?;
    Ok(stored)
}

pub(crate) fn expression(value: &Value) -> db::Expr {
    match value {
        Value::Null => expr(None::<String>),
        Value::String(value) => expr(value.clone()),
        Value::Bool(value) => expr(*value),
        Value::Number(value) if value.is_i64() => expr(value.as_i64()),
        Value::Number(value) if value.is_u64() => expr(value.as_u64()),
        Value::Number(value) => expr(value.as_f64()),
        other => expr(other.to_string()),
    }
}
