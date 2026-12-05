mod app;
pub mod config;
mod console;
pub mod events;
pub mod http;
pub mod listeners;
pub mod models;
pub mod routes;
#[path = "../database/seeders/mod.rs"]
pub mod seeders;
pub mod testing;

pub use app::{configure, create};

// Builds the demo against the local Filament crate until the demo uses it.
use filament as _;
