use std::collections::BTreeMap;

use laravel::db::{self, Builder, Values};
use laravel::model::{Field, Model};
use laravel_database::db::BuilderInternals;

use crate::Context;
use crate::resources::attribute_value;

/// Write only changed, locked keys, retaining the tenant, parent and filtered list restrictions.
pub(crate) async fn save_record_order<M: Model>(
    context: &Context,
    query: &Builder<M>,
    models: &[M],
    column: &Field<M>,
    order: &[String],
    positions: &[i64],
) -> laravel::Result<()> {
    let key = M::META.key;
    let targets: BTreeMap<_, _> = order.iter().zip(positions).collect();
    let mut changes = Vec::new();
    for model in models {
        let id = key.get(model);
        let position = *targets[&id.to_string()];
        let current = attribute_value((column.value)(model))?;
        if current != position
            && current
                .as_str()
                .is_none_or(|text| text != position.to_string())
        {
            changes.push((id.clone(), position));
        }
    }

    // MySQL needs a materialized derived table when the scope reads the update target.
    let listed = query
        .clone()
        .unordered()
        .select_column(key.expr())
        .distinct();
    #[expect(
        clippy::disallowed_methods,
        reason = "only projects the already scoped list keys"
    )]
    let listed = Builder::<()>::new(query.on.clone(), db::sub(listed, "filament_ordered_keys"))
        .select([key.name()]);
    let writable = context
        .new_query::<M>()?
        .filter(key.expr().is_in(listed))
        .untyped();
    for chunk in changes.chunks(100) {
        let primary = key.expr();
        let mut cases = db::raw!("case {primary}");
        // Nested `raw!` expressions are parenthesized, so append each arm to one template.
        for (id, position) in chunk {
            cases.__sql(" when ");
            cases.__value(id.clone());
            cases.__sql(" then ");
            cases.__value(*position);
        }
        cases.__sql(" else ");
        cases.__value(db::col(column.name));
        cases.__sql(" end");
        let keys = chunk.iter().map(|(id, _)| id.clone());
        let updated = writable
            .clone()
            .filter(key.expr().is_in(keys))
            .update(Values::new().set(column.name, cases))
            .await?;
        if updated != chunk.len() as u64 {
            return Err(laravel::abort(409));
        }
    }
    Ok(())
}
