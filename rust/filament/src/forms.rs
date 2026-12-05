//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive the form's current values as a [`FormState`] argument instead of having
//! values injected, so a select's options can depend on another field.

mod field;
mod form;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub(crate) use field::Field;
pub use form::Form;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub(crate) use state::state_from;
pub use text_input::TextInput;

type BoxFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;
