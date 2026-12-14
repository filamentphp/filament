//! Filament for Laravel Rust applications.

mod color;
mod context;
pub mod expression;
pub mod forms;
#[expect(
    clippy::too_many_lines,
    reason = "the generated icon key lookup matches every Heroicon variant"
)]
mod heroicon;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod schema;
mod subject;
mod tree;
mod vite;

pub use color::Color;
pub use context::Context;
pub use heroicon::Heroicon;
pub use page::Page;
pub use panel::Panel;
pub use schema::Schema;
pub use subject::Subject;

/// What [`field_builders!`] expands to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform};
    pub use laravel;
    pub use serde_json;
}
