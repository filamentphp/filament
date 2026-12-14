//! Filament for Laravel Rust applications.

mod alignment;
mod color;
mod context;
pub mod expression;
pub mod forms;
pub mod infolists;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod schemas;
mod subject;
mod tree;
mod vite;

pub use alignment::Alignment;
pub use color::Color;
pub use context::Context;
pub use page::Page;
pub use panel::Panel;
pub use schemas::Schema;
pub use subject::Subject;

/// What [`field_builders!`] and [`entry_builders!`] expand to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform};
    pub use laravel;
    pub use serde_json;
}
