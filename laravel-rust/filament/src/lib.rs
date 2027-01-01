//! Filament for Laravel Rust applications.

#![deny(clippy::disallowed_methods, clippy::disallowed_macros)]

pub mod actions;
#[cfg(feature = "agents")]
pub mod agents;
mod alignment;
mod attribute;
#[cfg(feature = "database")]
pub mod collaboration;
mod color;
mod context;
#[cfg(feature = "database")]
mod database_notifications;
mod error_notifications;
pub mod expression;
mod font_family;
mod font_weight;
pub mod forms;
mod grid_direction;
mod has_label;
#[expect(
    clippy::too_many_lines,
    reason = "the generated icon key lookup matches every Heroicon variant"
)]
mod heroicon;
#[cfg(feature = "database")]
pub mod history;
mod html_string;
mod icon_position;
mod icon_size;
pub mod infolists;
#[cfg(feature = "database")]
mod inspection;
mod localization;
#[cfg(feature = "database")]
mod models;
pub mod navigation;
pub mod notifications;
mod page;
mod panel;
pub mod persistence;
pub mod props;
pub mod query_builder;
pub mod realtime;
pub mod resources;
pub mod schemas;
mod size;
mod slide_over_position;
#[cfg(feature = "database")]
mod sub_navigation_position;
mod subject;
pub mod support;
pub mod tables;
pub mod testing;
mod text_size;
mod theme_mode;
mod tree;
mod upload;
mod user_menu_position;
mod vertical_alignment;
mod visibility;
mod vite;
mod width;

pub use alignment::Alignment;
pub use attribute::{Attribute, AttributeType, Attributes};
pub use color::Color;
pub use context::Context;
pub use font_family::FontFamily;
pub use font_weight::FontWeight;
pub use grid_direction::GridDirection;
pub use has_label::HasLabel;
pub use heroicon::Heroicon;
#[cfg(feature = "database")]
pub use history::{Actor, History};
pub use html_string::HtmlString;
pub use icon_position::IconPosition;
pub use icon_size::IconSize;
#[cfg(feature = "database")]
pub use inspection::{Inspect, Inspection, InspectionChange};
pub use localization::register_translations;
#[cfg(feature = "database")]
pub use models::associate_with_tenant;
pub use page::{Breadcrumb, Page, PageHeading};
#[cfg(feature = "database")]
pub use panel::tenancy::HasTenants;
/// Built-in panel pages and page settings.
#[cfg(feature = "database")]
pub mod pages {
    pub use crate::panel::tenancy::pages as tenancy;
    pub use crate::sub_navigation_position::SubNavigationPosition;
}
pub use panel::{MenuItems, Panel, Plugin, auth};
pub use realtime::Realtime;
pub use schemas::Schema;
pub use size::Size;
pub use slide_over_position::SlideOverPosition;
pub use subject::Subject;
pub use text_size::TextSize;
pub use theme_mode::ThemeMode;
pub use upload::{Upload, UploadFile, UploadRequest};
pub use user_menu_position::UserMenuPosition;
pub use vertical_alignment::VerticalAlignment;
pub use visibility::Visibility;
pub use width::Width;

/// What [`field_builders!`] and [`entry_builders!`] expand to, which isn't part of the API.
#[doc(hidden)]
pub mod __private {
    pub use crate::forms::{AfterStateUpdated, FieldTransform, RuleShortcut};
    #[cfg(feature = "database")]
    pub use crate::forms::{DatabaseRuleSettings, ModifyQuery, ModifyRule};
    pub use laravel;
    pub use serde;
    pub use serde_json;
}
