use std::future::Future;

use laravel::auth::Access;
use laravel::db::Builder;
use laravel::model::{Model, Relation};
use serde_json::Value;

use super::CheckboxList;
use crate::Context;
use crate::forms::{Association, SelectOptionLabel};
use crate::props::{Prop, default_label};
use crate::resources::AttributeName;

impl CheckboxList {
    /// Lists the records of a belongs-to-many relationship, such as `User::roles`, labelled by
    /// their `title` column, and links the records the user checks. It lists up to 100
    /// related records at once and disables itself when more match.
    #[must_use]
    pub fn relationship<M: Model, N: Model, R>(
        self,
        relation: R,
        title: impl Into<Prop<AttributeName<String>>>,
    ) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.bind_relationship(relation, Some(title.into()))
    }

    /// Uses the related key for ordering. Requires `get_option_label_from_record_using()`.
    #[must_use]
    pub fn relationship_without_title<M: Model, N: Model, R>(self, relation: R) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.bind_relationship(relation, None)
    }

    fn bind_relationship<M: Model, N: Model, R>(
        mut self,
        relation: R,
        title: Option<Prop<AttributeName<String>>>,
    ) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.relationship.bind(relation, title);
        self.options = Prop::fixed(Vec::new());
        self
    }

    /// Decides whether the related record may be listed, checked or unchecked.
    #[must_use]
    pub fn authorize_option_using<N: Model, F, Fut, A>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<A>> + Send + 'static,
        A: Into<Access>,
    {
        self.relationship.authorize(authorize);
        self
    }

    /// Removes the `authorize_option_using()` restriction.
    #[must_use]
    pub fn without_authorize_option_using(mut self) -> Self {
        self.relationship.without_authorize();
        self
    }

    /// Builds the label from a related record instead of the title column.
    #[must_use]
    pub fn get_option_label_from_record_using<N: Model, F, Fut, L>(mut self, label: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.relationship.label(label);
        self
    }

    /// Restores the relationship's title column as the label.
    #[must_use]
    pub fn without_get_option_label_from_record_using(mut self) -> Self {
        self.relationship.without_label();
        self
    }

    /// Shows text or an [`HtmlString`](crate::HtmlString) from a related record below its
    /// label. Blank text shows none.
    #[must_use]
    pub fn get_option_description_from_record_using<N: Model, F, Fut, L>(
        mut self,
        description: F,
    ) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.relationship.description(description);
        self
    }

    /// Removes the descriptions from records.
    #[must_use]
    pub fn without_get_option_description_from_record_using(mut self) -> Self {
        self.relationship.without_description();
        self
    }

    /// Changes the scoped query for the options, the checked records and persistence. The
    /// closure receives the `Context`, so it can read other fields, and the query.
    #[must_use]
    pub fn relationship_modify_query_using<N: Model, F, Fut>(mut self, modify: F) -> Self
    where
        F: Fn(Context, Builder<N>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        // A checkbox list has no search, so the shared callback's search is always `None`.
        self.relationship
            .modify(move |context, query: Builder<N>, _| modify(context, query));
        self
    }

    /// Sets extra pivot columns on new and retained links.
    #[must_use]
    pub fn pivot_data(mut self, data: impl Into<Prop<Value>>) -> Self {
        self.relationship.pivot(data.into());
        self
    }

    /// The association a custom field can assign to its `FieldBase`.
    #[must_use]
    pub fn association(&self) -> Option<Association> {
        self.relationship
            .checkbox_list_association(&self.field.name, &self.disabling)
    }

    pub(super) fn configure_relationship(&mut self) {
        let Some(association) = self.association() else {
            return;
        };
        if !self.field.has_explicit_label
            && let Some(name) = self.relationship.name()
        {
            self.field.label = default_label(name).into();
        }
        self.field.association = Some(association);
    }
}
