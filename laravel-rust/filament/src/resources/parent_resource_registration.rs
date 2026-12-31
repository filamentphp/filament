use std::fmt;
use std::marker::PhantomData;

use laravel::auth::Authenticatable;
use laravel::model::{Model, Relation};

use super::Resource;
use crate::actions::ParentRelationship;

/// A parent resource awaiting a typed relationship to its children.
pub struct ParentResource<'a, P: Model, A>(&'a Resource<P, A>);

impl<P: Model, A> fmt::Debug for ParentResource<'_, P, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_tuple("ParentResource")
            .field(&self.0.slug)
            .finish()
    }
}

impl<P: Model, A: Authenticatable> ParentResource<'_, P, A> {
    /// Selects the native relationship used to create and check children.
    ///
    /// # Panics
    /// Panics for singular or polymorphic relationships or different model connections.
    #[must_use]
    pub fn relationship<M: Model>(
        self,
        relation: impl Relation<P, Related = M>,
    ) -> ParentResourceRegistration<M, A> {
        ParentResourceRegistration {
            relationship: ParentRelationship::new(relation, self.0),
            inverse_relationship: None,
            page: None,
            access: PhantomData,
        }
    }
}

/// A child resource's relationship to a parent with the same caller type.
pub struct ParentResourceRegistration<M: Model, A> {
    relationship: ParentRelationship<M>,
    inverse_relationship: Option<String>,
    page: Option<String>,
    access: PhantomData<fn(&A)>,
}

impl<M: Model, A> fmt::Debug for ParentResourceRegistration<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ParentResourceRegistration")
            .field("inverse_relationship", &self.inverse_relationship)
            .field("page", &self.page)
            .finish_non_exhaustive()
    }
}

impl<M: Model, A> ParentResourceRegistration<M, A> {
    /// Names the inverse relationship on the child.
    #[must_use]
    pub fn inverse_relationship(mut self, name: impl Into<String>) -> Self {
        self.inverse_relationship = Some(name.into());
        self
    }

    /// Restores the inferred inverse relationship.
    #[must_use]
    pub fn without_inverse_relationship(mut self) -> Self {
        self.inverse_relationship = None;
        self
    }

    /// Names the parent page that displays the relationship.
    #[must_use]
    pub fn page(mut self, name: impl Into<String>) -> Self {
        self.page = Some(name.into());
        self
    }

    /// Restores the default parent page name.
    #[must_use]
    pub fn without_page(mut self) -> Self {
        self.page = None;
        self
    }
}

impl<M: Model, A> Resource<M, A> {
    /// Starts a parent registration. Select a relationship with `relationship()`.
    #[must_use]
    pub fn as_parent(&self) -> ParentResource<'_, M, A> {
        ParentResource(self)
    }

    /// Scopes shared record actions to this parent relationship.
    #[must_use]
    pub fn parent_resource(mut self, parent: ParentResourceRegistration<M, A>) -> Self {
        self.parent = Some(parent);
        self
    }

    /// Removes this resource's parent registration.
    #[must_use]
    pub fn without_parent_resource(mut self) -> Self {
        self.parent = None;
        self
    }

    pub(crate) fn action_parent(&self) -> Option<&ParentRelationship<M>> {
        self.parent.as_ref().map(|parent| &parent.relationship)
    }
}
