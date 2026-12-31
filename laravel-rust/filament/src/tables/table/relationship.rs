use laravel::db::{self, Builder, Condition};
use laravel::model::{AnyRelation, Model};
use laravel_database::db::BuilderInternals;

use super::Table;
use crate::Context;
use crate::actions::ActionHost;
use crate::props::Prop;
use crate::resources::Rule;

pub(super) struct Relationship {
    membership: Condition,
    links: Option<Builder>,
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
        self.relationship = Some(Box::new(Relationship {
            membership: key.expr().is_in(membership.select_column(key)),
            links,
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
