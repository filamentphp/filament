//! Filament for Laravel Rust applications.

pub mod actions;
mod alignment;
mod color;
mod context;
pub mod expression;
mod font_family;
mod font_weight;
pub mod forms;
mod grid_direction;
#[expect(
    clippy::too_many_lines,
    reason = "the generated icon key lookup matches every Heroicon variant"
)]
mod heroicon;
mod html_string;
mod icon_position;
mod icon_size;
pub mod infolists;
pub mod navigation;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod realtime;
#[cfg(feature = "database")]
pub mod resources;
pub mod schemas;
mod size;
mod slide_over_position;
mod subject;
mod text_size;
mod tree;
mod upload;
mod vertical_alignment;
mod vite;
mod width;

pub use alignment::Alignment;
pub use color::Color;
pub use context::Context;
pub use font_family::FontFamily;
pub use font_weight::FontWeight;
pub use grid_direction::GridDirection;
pub use heroicon::Heroicon;
pub use html_string::HtmlString;
pub use icon_position::IconPosition;
pub use icon_size::IconSize;
pub use page::Page;
pub use panel::{Panel, auth};
pub use realtime::Realtime;
pub use schemas::Schema;
pub use size::Size;
pub use slide_over_position::SlideOverPosition;
pub use subject::Subject;
pub use text_size::TextSize;
pub use upload::{Upload, UploadFile, UploadRequest};
pub use vertical_alignment::VerticalAlignment;
pub use width::Width;

/// What [`field_builders!`] and [`entry_builders!`] expand to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform, RuleShortcut};
    #[cfg(feature = "database")]
    pub use crate::forms::{DatabaseRuleSettings, ModifyRule};
    pub use laravel;
    pub use serde;
    pub use serde_json;
}
