//! Opt-in form persistence. Enable the `database` feature and a Laravel database
//! driver to use native model mappings. Data-only forms need neither.

#[cfg(feature = "database")]
pub(crate) mod model;

use std::collections::{HashMap, HashSet};
use std::sync::Arc;

use serde_json::Value;

use crate::forms::CallbackFuture;
use crate::tree::Tree;
use crate::{Context, Schema, Subject};

#[cfg(feature = "database")]
pub use model::{ModelPersistence, Operation, OrderColumn, Relationship};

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
    ($field:ty) => {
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

            /// Connects the items to an owned native relationship, carrying record identity automatically.
            #[must_use]
            pub fn relationship<M, N>(
                mut self,
                relationship: impl Into<$crate::persistence::Relationship<M, N>>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                N: $crate::__private::laravel::model::Model,
            {
                $crate::forms::Field::base_mut(&mut self).relationship(relationship);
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
    ($field:ty) => {};
}

/// Model persistence builders shared by layout components.
#[doc(hidden)]
#[cfg(feature = "database")]
#[macro_export]
macro_rules! __persistence_component_builders {
    ($component:ty) => {
        impl $component {
            /// Connects descendants to an owned singular native relationship.
            #[must_use]
            pub fn relationship<M, N>(
                mut self,
                relationship: impl Into<$crate::persistence::Relationship<M, N>>,
            ) -> Self
            where
                M: $crate::__private::laravel::model::Model,
                N: $crate::__private::laravel::model::Model,
            {
                self.component = self.component.relationship(relationship);
                self
            }

            /// Whether submitted singular data creates or updates the owned record.
            /// Defaults to `true`; `false` recursively deletes an existing record with
            /// authorization. Does not affect reads, visibility, disabled state or validation.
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
