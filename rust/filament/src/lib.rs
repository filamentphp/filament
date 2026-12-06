//! Filament for Laravel Rust applications.

mod context;
pub mod forms;
mod page;
mod panel;
pub mod schema;
mod tree;

pub use context::Context;
pub use page::Page;
pub use panel::Panel;

/// What [`field_builders!`] expands to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::non_empty;
    pub use crate::forms::{AfterStateUpdated, Live, SubmittedStateUsing};
    pub use laravel;
    pub use serde_json;
}
