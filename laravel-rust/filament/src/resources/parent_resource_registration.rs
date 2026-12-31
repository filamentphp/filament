//! The registration that nests a resource under a parent resource.

use std::fmt;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::db::IntoExpr;
use laravel::model::{Model, Relation};
use laravel::routing::RouteModel;
use laravel::url::RouteParam;
use serde::Serialize;

use super::parent::{Parent, ParentResource, TypedRelationship};
use super::source::SourceResource;
use super::{PanelRegistration, Resource};
use crate::Attributes;
use crate::actions::{ParentRelationship, PivotAttributes};

/// A parent resource and the relationship that holds the records of a resource nested under it.
/// Start one with [`Resource::as_parent()`] and pass it to [`Resource::parent_resource()`].
#[must_use]
pub struct ParentResourceRegistration<P: Model, A, R = ()> {
    pub(super) parent: ParentResource,
    /// Resolves the parent resource registered on the panel when an action needs its record.
    registration: PanelRegistration<P, A>,
    relationship: R,
    pub(super) inverse_relationship: Option<String>,
    pub(super) page: Option<String>,
    pivot_attributes: PivotAttributes,
}

impl<P: Model, A, R> ParentResourceRegistration<P, A, R> {
    /// Sets the parent model's has-many or many-to-many relationship that holds the nested
    /// records, such as `Course::lessons`.
    pub fn relationship<T: Relation<P>>(
        self,
        relationship: T,
    ) -> ParentResourceRegistration<P, A, T> {
        ParentResourceRegistration {
            parent: self.parent,
            registration: self.registration,
            relationship,
            inverse_relationship: self.inverse_relationship,
            page: self.page,
            pivot_attributes: self.pivot_attributes,
        }
    }

    /// Replaces the attributes of each record's link to the parent that the nested API reads,
    /// such as a member's role, in each record's `meta.pivot`. A value appears only when the
    /// caller may view its attribute on the parent record. An empty list reads none.
    ///
    /// Registering the nested resource on a panel panics unless the relationship is many-to-many
    /// and its join row declares each attribute as a distinct non-key column.
    pub fn allow_pivot_attributes(
        mut self,
        attributes: impl IntoIterator<Item = impl Attributes>,
    ) -> Self {
        self.pivot_attributes = PivotAttributes::new(attributes);
        self
    }

    /// Names the nested model's relationship back to the parent, whose singular snake case names
    /// the parent's route parameter. Defaults to the parent model's name, such as `course`.
    pub fn inverse_relationship(mut self, name: impl Into<String>) -> Self {
        self.inverse_relationship = Some(name.into());
        self
    }

    /// Restores the inverse relationship inferred from the parent model's name.
    pub fn without_inverse_relationship(mut self) -> Self {
        self.inverse_relationship = None;
        self
    }

    /// Names the parent's record page that lists the nested records. Redirects and back links
    /// prefer it to the nested list page.
    pub fn page(mut self, name: impl Into<String>) -> Self {
        self.page = Some(name.into());
        self
    }

    /// Restores the page inferred from the relationship name, which redirects and back links use
    /// only when the nested list page isn't available.
    pub fn without_page(mut self) -> Self {
        self.page = None;
        self
    }
}

impl<P: Model, A, R> fmt::Debug for ParentResourceRegistration<P, A, R> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ParentResourceRegistration")
            .field("parent", &self.parent.slug)
            .field("inverse_relationship", &self.inverse_relationship)
            .field("page", &self.page)
            .finish_non_exhaustive()
    }
}

impl<M: Model + Serialize + RouteModel<Key: IntoExpr> + RouteParam, A: Authenticatable>
    Resource<M, A>
{
    /// Starts a registration that nests another resource under this one. Set its slug and parent
    /// first: the registration keeps this resource's path.
    pub fn as_parent(&self) -> ParentResourceRegistration<M, A> {
        ParentResourceRegistration {
            parent: ParentResource::new(self),
            registration: Arc::clone(&self.registration),
            relationship: (),
            inverse_relationship: None,
            page: None,
            pivot_attributes: PivotAttributes::default(),
        }
    }
}

impl<M: Model, A: Authenticatable> Resource<M, A> {
    /// Nests this resource under a parent resource registered on the same panel with the same
    /// user type. Every request names the parent record, which the caller must be allowed to
    /// view. The resource only reads the records of the parent's relationship, and its create,
    /// edit and delete actions create through and stay in that relationship.
    ///
    /// # Panics
    /// Panics unless the relationship is a has-many or many-to-many relationship on the parent's
    /// connection, such as for a has-one or polymorphic relationship.
    #[must_use]
    pub fn parent_resource<P: Model, R: Relation<P, Related = M>>(
        mut self,
        registration: ParentResourceRegistration<P, A, R>,
    ) -> Self {
        let action = ParentRelationship::new(
            registration.relationship,
            Arc::clone(&registration.registration),
        );
        let relationship = TypedRelationship::new(
            registration.relationship,
            action,
            registration.pivot_attributes.clone(),
        );
        self.parent = Some(Parent::new(registration, Some(Arc::new(relationship))));
        self
    }
}

impl<M: Model, A> Resource<M, A> {
    pub(crate) fn action_parent(&self) -> Option<&ParentRelationship<M>> {
        self.parent.as_ref()?.action()
    }
}

impl SourceResource {
    /// Nests this source-backed resource under a model resource registered on the same panel.
    /// Every request names the parent record, which the caller must be allowed to view. Read it
    /// with [`Context::parent_record()`](crate::Context::parent_record) in each of the source's
    /// read and write callbacks to limit the service request to that parent's records.
    ///
    /// # Panics
    /// Panics when the registration allows pivot attributes, which need a many-to-many
    /// relationship.
    #[must_use]
    pub fn parent_resource<P: Model, A>(
        mut self,
        registration: ParentResourceRegistration<P, A>,
    ) -> Self {
        assert!(
            registration.pivot_attributes.is_empty(),
            "pivot attributes require a many-to-many relationship"
        );
        self.parent = Some(Parent::new(registration, None));
        self
    }
}
