//! Opt-in form persistence. Enable the `database` feature and a Laravel database
//! driver to use native model mappings. Data-only forms need neither.

pub(crate) mod edit;
#[cfg(feature = "database")]
pub(crate) mod model;
#[cfg(feature = "database")]
mod record_order;

use std::collections::{HashMap, HashSet};
use std::sync::Arc;

use serde_json::Value;

#[cfg(feature = "agents")]
use crate::collaboration::audience::Target;
use crate::forms::CallbackFuture;
use crate::tree::Tree;
use crate::{Context, Schema, Subject};

pub use edit::EditConflict;
#[cfg(feature = "database")]
pub use model::{
    LayoutRelationship, ModelPersistence, Operation, OrderColumn, RelationshipPersistence,
};
#[cfg(feature = "database")]
pub(crate) use record_order::save_record_order;

// A committed write can still have an after-commit error. It must not enter validation
// or the failure path for a transaction that rolled back.
type Save = dyn Fn(
        Context,
        Arc<Tree>,
        HashSet<usize>,
        HashMap<usize, bool>,
    ) -> CallbackFuture<Option<laravel::Error>>
    + Send
    + Sync;

#[derive(Clone)]
pub(crate) struct PersistentForm {
    /// The subject of a form without its own `subject()`: the model's type, for creating.
    pub subject: Subject,
    pub model: std::any::TypeId,
    #[cfg(feature = "agents")]
    pub record_target: Target,
    #[cfg(feature = "database")]
    pub connection: Option<&'static str>,
    #[cfg(feature = "database")]
    pub lock: Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>,
    /// Checks the bound root record and authorizes reading it.
    pub authorize_read: Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>,
    pub check: Arc<dyn Fn() -> laravel::Result<()> + Send + Sync>,
    pub load: Arc<dyn Fn(Context, Schema) -> CallbackFuture<Value> + Send + Sync>,
    pub save: Arc<Save>,
}

/// Model persistence builders shared by built-in and application fields.
#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! __persistence_field_builders {
    ($field:ty, attribute_only) => {
        impl $field {
            /// Overrides the native attribute without changing the field's state path.
            #[must_use]
            pub fn attribute<M, T>(
                mut self,
                column: $crate::__private::laravel::model::Column<M, T>,
            ) -> Self
            where
                $crate::forms::FieldName: From<$crate::__private::laravel::model::Column<M, T>>,
            {
                $crate::forms::Field::base_mut(&mut self).attribute(column);
                self
            }
        }
    };
    ($field:ty) => {
        $crate::__persistence_field_builders!($field, attribute_only);
        impl $field {
            /// Connects the items to an owned native relationship, such as `Post::comments`,
            /// carrying record identity automatically.
            #[must_use]
            pub fn relationship<M, N, R>(mut self, relation: R) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                N: $crate::__private::laravel::model::Model,
                R: $crate::__private::laravel::model::Relation<M, Related = N>
                    + Fn(&M) -> $crate::__private::laravel::db::Builder<N>,
            {
                $crate::forms::Field::base_mut(&mut self).relationship(relation);
                self
            }

            /// Adds child checks, server values, hooks or a custom save to the relationship,
            /// before or after [`relationship()`](Self::relationship). Its model must be the
            /// relationship's related model.
            #[must_use]
            pub fn relationship_persistence<N>(
                mut self,
                persistence: $crate::persistence::ModelPersistence<N>,
            ) -> Self
            where
                N: $crate::__private::laravel::model::Model,
            {
                $crate::forms::Field::base_mut(&mut self).relationship_persistence(persistence);
                self
            }
        }
    };
}

/// No database builders for data-only installations.
#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! __persistence_field_builders {
    ($field:ty $(, $binding:ident)?) => {};
}

/// Model persistence builders shared by layout components.
#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! __persistence_component_builders {
    ($component:ty) => {
        impl $component {
            /// Connects descendants to a singular native relationship, such as `Post::details`.
            #[must_use]
            pub fn relationship<M, Q>(
                mut self,
                relation: impl $crate::persistence::LayoutRelationship<M, Q>,
            ) -> Self {
                self.component = self.component.relationship(relation);
                self
            }

            /// Configures related records. Linked records require explicit authorization
            /// on each model's persistence. Pass a tuple for multiple morph variants.
            #[must_use]
            pub fn relationship_persistence(
                mut self,
                persistence: impl Into<$crate::persistence::RelationshipPersistence>,
            ) -> Self {
                self.component = self.component.relationship_persistence(persistence);
                self
            }

            /// Chooses the type to create for a missing polymorphic record.
            #[must_use]
            pub fn relationship_related_model<E, T>(
                mut self,
                model: impl Into<$crate::props::Prop<T>>,
            ) -> Self
            where
                E: $crate::__private::laravel::model::Morph,
                T: Into<Option<$crate::__private::laravel::model::MorphType<E>>>
                    + Clone
                    + Send
                    + Sync
                    + 'static,
            {
                self.component = self.component.relationship_related_model(model);
                self
            }

            /// Only update existing polymorphic records.
            #[must_use]
            pub fn without_relationship_related_model(mut self) -> Self {
                self.component = self.component.without_relationship_related_model();
                self
            }

            /// A false condition deletes an owned record or unlinks an independent one.
            /// Does not affect reads, visibility, disabled state or validation.
            #[must_use]
            pub fn relationship_condition(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.component = self.component.relationship_condition(condition);
                self
            }
        }
    };
}

/// No database builders for data-only installations.
#[doc(hidden)]
#[cfg(not(feature = "database"))]
#[macro_export]
macro_rules! __persistence_component_builders {
    ($component:ty) => {};
}
