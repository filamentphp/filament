//! Filament for Laravel Rust applications.

pub mod actions;
mod alignment;
mod color;
mod context;
pub mod expression;
mod font_weight;
pub mod forms;
#[expect(
    clippy::too_many_lines,
    reason = "the generated icon key lookup matches every Heroicon variant"
)]
mod heroicon;
mod icon;
pub mod infolists;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod schemas;
mod subject;
mod text_size;
mod tree;
mod upload;
mod vite;

pub use alignment::Alignment;
pub use color::Color;
pub use context::Context;
pub use font_weight::FontWeight;
pub use heroicon::Heroicon;
pub use icon::{ActionsIconAlias, FilamentIcon, FormsIconAlias, PanelsIconAlias, SupportIconAlias};
pub use page::Page;
pub use panel::Panel;
pub use schemas::Schema;
pub use subject::Subject;
pub use text_size::TextSize;
pub use upload::{Upload, UploadFile, UploadRequest};

/// What [`field_builders!`] and [`entry_builders!`] expand to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform};
    pub use laravel;
    pub use serde_json;
}
