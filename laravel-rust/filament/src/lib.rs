//! Filament for Laravel Rust applications.

mod color;
mod context;
pub mod expression;
pub mod forms;
mod label;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod schema;
mod subject;
mod tree;
mod variants;
mod vite;

pub use color::Color;
pub use context::Context;
/// Derives [`Variants`](trait@Variants) for a fieldless enum.
pub use filament_laravel_macros::Variants;
pub use label::HasLabel;
pub use page::Page;
pub use panel::Panel;
pub use schema::Schema;
pub use subject::Subject;
pub use variants::{Variants, VariantsOf};

/// What [`field_builders!`] expands to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform};
    pub use laravel;
    pub use serde_json;
}
